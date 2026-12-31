<?php

namespace Tests\Feature\Law;

use App\Models\LegalLetter;
use App\Models\User;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Brain\Brain;
use App\Support\Documents\Privilege;
use App\Support\Insights\CalendarFeed;
use App\Support\Insights\RelationshipProjection;
use App\Support\Law\EntityScope;
use App\Support\Law\LawDates;
use App\Support\Law\LetterPage;
use App\Support\Platform\CompanyFeatures;
use Tests\TestCase;

/**
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Legal/CorrespondenceThreadTest.php
 *
 * المراسلةُ مع الجهات: ما يُقال عن الجهة له يومٌ وما يثبته، والردُّ كتابٌ من الاتجاه الآخر، والموعدُ من الكتاب نفسِه
 */
class LettersTest extends TestCase
{
    use LawFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
    }

    /** @param array<string, mixed> $a */
    private function letter(array $a = []): LegalLetter
    {
        return LegalLetter::query()->create($a + ['title' => 'إشعارُ غرامةِ الرخصة', 'company_id' => $this->co->id, 'direction' => 'واردة', 'authority' => 'بلدية الكويت', 'kind' => 'إشعار غرامة', 'ref_no' => 'ب/118', 'letter_on' => '2027-03-01', 'handed_on' => '2027-03-03']);
    }

    /** @param array<string, mixed> $a */
    private function ours(array $a = []): LegalLetter
    {
        return $this->letter($a + ['title' => 'اعتراضُنا على الغرامة', 'direction' => 'صادرة', 'ref_no' => 'و/7', 'letter_on' => '2027-03-05', 'handed_on' => '2027-03-06', 'proof' => 'إيصال 5521 من شبّاك البلدية']);
    }

    /** @param array<string, int> $ops @param list<string>|null $only @param array<string, mixed> $role */
    private function clerkOf(array $ops = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1], ?array $only = null, array $role = []): User
    {
        return $this->person(self::READ, $only, $role + ['matrix' => ['letters' => $ops + ['export' => 1], 'cases' => ['v' => 1], 'files' => ['v' => 1]]]);
    }

    /** @param array<string, string> $modes */
    private function masked(array $modes): User
    {
        return $this->clerkOf(role: ['field_rules' => ['letters' => $modes]]);
    }

    public function test_what_is_said_of_the_authority_has_its_day_and_its_proof(): void
    {
        $this->actingAs($this->clerkOf());
        $in = ['title' => 'طلبُ مستندات', 'companyId' => $this->co->id, 'direction' => 'واردة', 'authority' => 'وزارة التجارة', 'refNo' => 'ت/9', 'letterOn' => '2027-03-02', 'handedOn' => '2027-03-04', 'replyBy' => '2027-03-20'];
        $out = ['direction' => 'صادرة', 'handedOn' => '', 'replyBy' => ''] + $in;
        $no = function (array $a, string $field, ?string $why = null) {
            $n = LegalLetter::count();
            $this->post(route('m.store', 'letters'), $a)->assertSessionHasErrors($why === null ? $field : [$field => $why]);
            $this->assertSame($n, LegalLetter::count());
        };
        $no(['direction' => 'بين بين'] + $in, 'direction');
        $no(['companyId' => ''] + $in, 'companyId');
        $no(['authority' => ''] + $in, 'authority');
        $no(['handedOn' => ''] + $in, 'handedOn', 'اكتب يومَ وصولها.');
        $no(['handedOn' => '2027-03-11'] + $in, 'handedOn', 'هذا اليومُ لم يأتِ بعد.');
        $no(['handedOn' => '2027-03-01'] + $in, 'handedOn', 'هذا اليومُ قبل تاريخ الكتاب نفسِه.');
        $no(['replyBy' => '2027-03-01'] + $in, 'replyBy');
        $no(['refNo' => ''] + $in, 'proof', 'اكتب رقمَ الكتاب أو من سلّمه، أو اختره من الملفات.');
        $no(['status' => 'مسودة'] + $in, 'status');
        $no(['status' => 'مرسلة'] + $in, 'status');
        $no(['status' => 'مستلمة'] + $out, 'status');
        $no(['status' => 'مرسلة'] + $out, 'handedOn', 'اكتب يومَ إرسالها.');
        $no(['status' => 'مرسلة', 'handedOn' => '2027-03-05'] + $out, 'proof', 'اكتب ما يثبت إرسالها: رقمَ الإيصال أو القيد لدى الجهة.');
        $no(['status' => 'مسودة', 'handedOn' => '2027-03-05', 'proof' => 'إيصال 1'] + $out, 'handedOn');
        // وما تُرك فارغاً من الحال يُكتب من اتجاهها
        $this->post(route('m.store', 'letters'), $in)->assertSessionHasNoErrors();
        $this->post(route('m.store', 'letters'), ['title' => 'مسودةُ ردّ'] + $out)->assertSessionHasNoErrors();
        $this->post(route('m.store', 'letters'), ['title' => 'ردٌّ أُرسل', 'handedOn' => '2027-03-05', 'proof' => 'إيصال 1'] + $out)->assertSessionHasNoErrors();
        $this->post(route('m.store', 'letters'), ['title' => 'سلّمها مندوب', 'refNo' => '', 'proof' => 'سلّمها مندوبُ الوزارة لموظف الاستقبال'] + $in)->assertSessionHasNoErrors();
        $this->assertSame(['ردٌّ أُرسل' => 'مرسلة', 'سلّمها مندوب' => 'مستلمة', 'طلبُ مستندات' => 'مستلمة', 'مسودةُ ردّ' => 'مسودة'], LegalLetter::orderBy('title')->pluck('status', 'title')->sortKeys()->all());
        // والمغلقةُ لا تُسقط ما أُثبت
        $sent = LegalLetter::where('title', 'ردٌّ أُرسل')->firstOrFail();
        $this->assertArrayHasKey('proof', $this->refusal(fn () => $sent->update(['status' => 'مغلقة', 'proof' => null])));
        $sent->fresh()->update(['status' => 'مغلقة']);
        $this->assertSame('مغلقة', $sent->fresh()->status);
    }

    public function test_an_answer_comes_from_the_other_side_of_the_same_company_and_never_answers_itself(): void
    {
        $theirs = $this->letter();
        $ours = $this->ours(['answers_id' => $theirs->id]);
        $again = $this->letter(['title' => 'ردُّ البلدية', 'letter_on' => '2027-03-08', 'handed_on' => '2027-03-09', 'answers_id' => $ours->id]);
        $sister = $this->letter(['title' => 'كتابٌ للأخت', 'company_id' => $this->sister->id]);
        $draft = $this->ours(['title' => 'مسودة', 'handed_on' => null, 'proof' => null, 'letter_on' => null]);
        $no = fn (callable $do, string $field = 'answersId') => $this->assertArrayHasKey($field, $this->refusal($do));
        $no(fn () => $this->ours(['answers_id' => $sister->id]));
        $no(fn () => $this->ours(['answers_id' => $ours->id]));
        $no(fn () => $this->letter(['answers_id' => $theirs->id]));
        $no(fn () => $this->letter(['answers_id' => $draft->id]));
        $no(fn () => $this->ours(['answers_id' => 'لا وجودَ له']));
        // والدائرة: لا يردّ الأولُ على آخر ما ردَّ عليه
        $no(fn () => $theirs->fresh()->update(['answers_id' => $ours->id]));
        $loop = $this->ours(['title' => 'ردٌّ ثانٍ', 'letter_on' => '2027-03-09', 'handed_on' => '2027-03-10', 'answers_id' => $again->id]);
        $this->assertSame('لا يكون الكتابُ ردّاً على ما هو ردٌّ عليه.', $this->refusal(fn () => $theirs->fresh()->update(['answers_id' => $loop->id]))['answersId'][0]);

        // وما رُدَّ عليه لا يُنقل ولا يُقلب ولا يعود مسودةً ولا يُحذف
        $no(fn () => $theirs->fresh()->update(['company_id' => $this->sister->id]), 'companyId');
        $no(fn () => $theirs->fresh()->update(['direction' => 'صادرة', 'proof' => 'إيصال 4', 'status' => 'مرسلة']), 'direction');
        $no(fn () => $ours->fresh()->update(['handed_on' => null, 'status' => 'مسودة']), 'handedOn');
        $no(fn () => $theirs->fresh()->delete(), 'title');
        // وما لم يُردَّ عليه يُنقل، ولا إلى شركةٍ مطفأة
        $no(fn () => $sister->fresh()->update(['company_id' => $this->off->id]), 'companyId');
        $sister->fresh()->update(['company_id' => $this->co->id]);
        $sister->fresh()->delete();
        $this->assertSoftDeleted($sister);
    }

    public function test_what_it_points_at_is_of_its_own_company_and_never_a_privileged_paper(): void
    {
        $case = $this->lawsuit(['company_id' => $this->sister->id]);
        $paper = $this->signed(['company_id' => $this->sister->id]);
        $this->assertArrayHasKey('caseId', $this->refusal(fn () => $this->letter(['case_id' => $case->id])));
        $this->assertArrayHasKey('documentId', $this->refusal(fn () => $this->letter(['document_id' => $paper->id])));
        $ours = $this->signed(['name' => 'مذكرةُ المحامي']);
        $l = $this->letter(['document_id' => $ours->id, 'case_id' => $this->lawsuit()->id, 'ref_no' => null]);
        // تُفصل عنها قبل أن تُوسم، ومن بعدها لا يذكرها كتاب
        $this->actingAs($by = $this->counsel());
        $this->assertStringContainsString('المراسلات الرسمية', $this->refusal(fn () => Privilege::mark($by, $ours, 'مذكرةُ المكتب'))['reason'][0]);
        $l->update(['document_id' => null, 'ref_no' => 'ب/118']);
        Privilege::mark($by, $ours, 'مذكرةُ المكتب');
        $this->assertStringContainsString('سريةٌ مهنياً', $this->refusal(fn () => $l->fresh()->update(['document_id' => $ours->id]))['documentId'][0]);
        $this->actingAs($this->clerkOf());
        $this->assertSame(['اختر ورقةً من ملفات الشركة نفسِها.'], $this->refusal(fn () => $l->fresh()->update(['document_id' => $ours->id]))['documentId']);
    }

    public function test_who_waits_for_whom_is_said_until_an_answer_leaves_or_comes(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $l = $this->letter(['reply_by' => '2027-03-14', 'asks' => 'سدادُ الغرامة أو الاعتراض']);
        $u = $this->clerkOf();
        $this->actingAs($u);
        $page = $this->get(route('m.show', ['letters', $l->id]))->assertOk()->assertSee('تنتظر ردَّنا')->assertSee('2027-03-14')->assertSee('اكتب ردَّنا');
        // ولا تُعرض عليها محطّةٌ لا تصحّ لاتجاهها
        $stations = fn (LegalLetter $x) => preg_match_all('/<button[^>]*data-v="([^"]+)"/u', $this->get(route('m.show', ['letters', $x->id]))->getContent(), $m) ? $m[1] : [];
        $this->assertSame(['مستلمة', 'مغلقة'], $stations($l));
        $form = html_entity_decode((string) preg_replace('/.*href="([^"]+direction[^"]+)".*/s', '$1', $page->getContent()));
        $this->get($form)->assertOk()->assertSee('ردٌّ على: إشعارُ غرامةِ الرخصة')->assertSee('بلدية الكويت');
        $this->get(route('law.entity', $e->id))->assertOk()->assertSee('إشعارُ غرامةِ الرخصة')->assertSee('ردُّنا عليها')->assertSee('واردة، إشعار غرامة، بلدية الكويت');
        $this->get(route('m.show', ['companies', $this->co->id]))->assertOk()->assertSee('ردُّنا عليها');

        // المسودةُ ليست ردّاً
        $draft = $this->ours(['answers_id' => $l->id, 'handed_on' => null, 'proof' => null, 'letter_on' => null, 'title' => 'اعتراضُنا على الغرامة']);
        $this->get(route('m.show', ['letters', $l->id]))->assertSee('تنتظر ردَّنا')->assertSee('ردٌّ لم يُرسل بعد')->assertSee('اعتراضُنا على الغرامة')->assertDontSee('اكتب ردَّنا');
        $this->assertSame(['مسودة', 'مرسلة', 'مغلقة'], $stations($draft));
        $this->travelTo('2027-03-17 09:00');
        $this->get(route('m.show', ['letters', $l->id]))->assertSee('فات الموعدُ ولم يُسجَّل ردٌّ أُرسل');
        // أُرسل بعد الموعد: لا انتظارَ بعده، ويُقال إنه تأخّر
        $draft->update(['status' => 'مرسلة', 'handed_on' => '2027-03-17', 'proof' => 'إيصال 5521']);
        $this->get(route('m.show', ['letters', $l->id]))->assertDontSee('تنتظر ردَّنا')->assertDontSee('فات الموعد')->assertSee('رددنا عليها')->assertSee('بعد الموعد بـ3 أيّام');
        $this->assertSame([], LawDates::ofLetter($u, $l->fresh(), true));
        $this->get(route('law.entity', $e->id))->assertDontSee('ردُّنا عليها')->assertSee('رُدَّ عليها');

        // وعلى الجهة موعدُها فيما أرسلناه
        $draft->update(['reply_by' => '2027-03-20']);
        $this->get(route('m.show', ['letters', $draft->id]))->assertSee('ننتظر ردَّ الجهة')->assertSee('سجّل ردَّ الجهة')->assertSee('هي ردٌّ على:')->assertSee('إشعارُ غرامةِ الرخصة');
        $this->get(route('law.entity', $e->id))->assertSee('ردُّ الجهة علينا');
        $this->letter(['title' => 'قبولُ الاعتراض', 'kind' => 'موافقة', 'letter_on' => null, 'handed_on' => '2027-03-17', 'answers_id' => $draft->id]);
        $this->get(route('m.show', ['letters', $draft->id]))->assertDontSee('ننتظر ردَّ الجهة')->assertSee('ردّت الجهةُ عليها')->assertSee('قبولُ الاعتراض');
        // والمغلقةُ لا تنتظر، ولا تُعرض في المفتوح
        foreach (LegalLetter::orderBy('id')->get() as $x) $x->update(['status' => 'مغلقة']);
        $this->get(route('law.entity', $e->id))->assertSee('لا مراسلةَ مفتوحة.')->assertSee('وأُغلقت 3 مراسلات')->assertDontSee('إشعارُ غرامةِ الرخصة');
    }

    public function test_no_date_written_is_said_and_is_not_taken_for_none_asked(): void
    {
        $l = $this->letter();
        $this->actingAs($this->clerkOf())->get(route('m.show', ['letters', $l->id]))->assertOk()->assertSee('لم يُكتب لها موعدُ ردّ')->assertSee('عدّلها');
        $this->actingAs($this->clerkOf(['v' => 1]))->get(route('m.show', ['letters', $l->id]))->assertOk()->assertSee('لم يُكتب لها موعدُ ردّ')->assertDontSee('عدّلها')->assertDontSee('اكتب ردَّنا');
        $l->update(['status' => 'مغلقة']);
        $this->actingAs($this->clerkOf())->get(route('m.show', ['letters', $l->id]))->assertOk()->assertDontSee('لم يُكتب لها موعدُ ردّ');
    }

    public function test_a_masked_field_is_not_told_by_what_is_said_around_it(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $l = $this->letter(['reply_by' => '2027-03-08', 'letter_on' => '2027-03-01', 'handed_on' => '2027-03-02']);
        $reply = $this->ours(['answers_id' => $l->id]);
        $other = $this->letter(['title' => 'استدعاءُ المدير', 'kind' => 'استدعاء', 'reply_by' => '2027-03-12']);
        // بلا «ردٌّ على» لا يُقال من ينتظر من، ولا إن رُدَّ
        $this->actingAs($u = $this->masked(['answersId' => 'hide']));
        $this->assertNull(LetterPage::of($u, $l));
        $this->assertSame([], array_filter(hub_related('letters', $l->id), fn (array $r) => $r['module'] === 'letters'));
        $this->assertStringNotContainsString('اعتراضُنا على الغرامة', (string) json_encode(RelationshipProjection::expand('letters', $l->id, 1), JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('إشعارُ غرامةِ الرخصة', (string) json_encode(RelationshipProjection::expand('letters', $reply->id, 1), JSON_UNESCAPED_UNICODE));
        $this->get(route('m.show', ['letters', $l->id]))->assertOk()->assertDontSee('رددنا عليها')->assertDontSee('تنتظر ردَّنا')->assertDontSee('اعتراضُنا على الغرامة');
        $this->get(route('law.entity', $e->id))->assertOk()->assertDontSee('رُدَّ عليها')->assertDontSee('ردُّنا عليها')->assertSee('استدعاءُ المدير');
        $this->actingAs($this->masked(['direction' => 'hide']))->get(route('m.show', ['letters', $other->id]))->assertOk()->assertDontSee('تنتظر ردَّنا');
        // وبلا الموعد لا يُقال إنه فات ولا كم تأخّر، ولا إنه لم يُكتب
        $this->actingAs($this->masked(['replyBy' => 'hide']));
        $reply->update(['handed_on' => '2027-03-10']);
        $this->get(route('m.show', ['letters', $l->id]))->assertOk()->assertSee('رددنا عليها')->assertDontSee('بعد الموعد');
        $this->get(route('m.show', ['letters', $other->id]))->assertOk()->assertSee('تنتظر ردَّنا')->assertDontSee('2027-03-12')->assertDontSee('لم يُكتب لها موعدُ ردّ');
        $this->get(route('law.entity', $e->id))->assertOk()->assertDontSee('2027-03-12');
        // والموضوعُ والجهةُ محجوبان حيث يُذكران
        $this->actingAs($u = $this->masked(['title' => 'hide', 'authority' => 'hide', 'handedOn' => 'hide']));
        $said = json_encode([LetterPage::of($u, $l), LetterPage::of($u, $other), LetterPage::of($u, $reply)], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString(LawDates::UNTITLED, $said);
        foreach (['اعتراضُنا على الغرامة', 'استدعاءُ المدير', 'إشعارُ غرامةِ الرخصة', 'بلدية', '2027-03-10'] as $told) $this->assertStringNotContainsString($told, $said);
        $this->assertSame(0, LetterPage::of($u, $l)['late'], 'التأخّرُ يقول يومَ الردّ');
        // (واسمُ السجلّ في رأس صفحته يكتبه Hub لكلِّ وحدة)
        $this->get(route('m.show', ['letters', $other->id]))->assertOk()->assertDontSee(rawurlencode('بلدية الكويت'))->assertDontSee('بلدية الكويت')->assertDontSee(rawurlencode('ردٌّ على: استدعاءُ المدير'));
        $this->get(route('law.entity', $e->id))->assertOk()->assertDontSee('استدعاءُ المدير')->assertDontSee('بلدية الكويت')->assertSee(LawDates::UNTITLED);
    }

    public function test_it_is_read_in_its_company_and_with_its_right_and_where_the_feature_is_on(): void
    {
        $l = $this->letter(['reply_by' => '2027-03-20']);
        $e = $this->entity();
        $this->linked($e, $this->co);
        $all = function (User $u, bool $there) use ($l) {
            $this->actingAs($u);
            $said = [$this->get(route('m.index', 'letters'))->getContent(), $this->get(route('m.export', 'letters'))->streamedContent(), $this->get(route('search', ['q' => 'غرامة']))->getContent(),
                json_encode(CalendarFeed::range($u, now(), now()->addMonth(), true), JSON_UNESCAPED_UNICODE), (string) json_encode(hub_ref_options_scoped('letters'), JSON_UNESCAPED_UNICODE)];
            foreach ($said as $i => $x) $there ? $this->assertStringContainsString('إشعارُ غرامةِ الرخصة', $x, "الباب {$i}") : $this->assertStringNotContainsString('إشعارُ غرامةِ الرخصة', $x, "الباب {$i}");
            $this->get(route('m.show', ['letters', $l->id]))->assertStatus($there ? 200 : 404);
        };
        $all($this->clerkOf(), true);
        $all($this->clerkOf(only: [$this->sister->id]), false);
        // بلا إذن الوحدة: لا سجلَّ ولا ذكرَ له في ملفِّ الكيان
        $none = $this->person();
        $this->actingAs($none)->get(route('m.show', ['letters', $l->id]))->assertForbidden();
        $this->get(route('law.entity', $e->id))->assertOk()->assertDontSee('إشعارُ غرامةِ الرخصة')->assertDontSee('المراسلات الرسمية')->assertSee('المراسلات');
        // ومطفأةٌ: لا وحدةَ ولا سجلّ، ولو للمالك
        foreach ([$this->co, $this->sister] as $c) CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $c->id, false, 'تجربة');
        foreach ([$this->clerkOf(), $this->owner] as $u) {
            $this->actingAs($u)->get(route('m.index', 'letters'))->assertNotFound();
            $this->get(route('m.show', ['letters', $l->id]))->assertNotFound();
            $this->assertArrayNotHasKey('letters', AskTools::catalog($u));
        }
        $this->hubSetting('brain.scope', 'all');
        $this->assertArrayNotHasKey('letters', Brain::sources());
    }
}
