<?php

namespace Tests\Feature\Fabric;

use App\Models\Connect\ConnectSource;
use App\Models\Fabric\FabricEntityLink;
use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Identity\Things;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ReadsAPage;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** شاشةُ مراجعة المصادر: ما يُعرض هو ما يُقرَّر، ولمن، وما يراه من لا يقرّر */
class TheReviewScreenTest extends TestCase
{
    use FabricWorld, MoneyOnItsWay, ReadsAPage, RefreshDatabase, ThingsOfTheWorld;

    private const DECIDES = ['fin' => ['v' => 1, 'e' => 1, 'fieldsec' => 1], 'banks' => ['v' => 1, 'fieldsec' => 1]];

    private ConnectSource $gate;

    private ConnectSource $bank;

    private OdooCompany $books;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-05-25 09:00:00');
        $this->openTheFabric();
        $this->shop->update(['name' => 'متجر الواحة']);
        $this->gate = $this->sourceOf($this->ours, 'gate', ['kind' => 'payment_account', 'name' => 'بوابة الدفع']);
        $this->bank = $this->sourceOf($this->ours, 'bank', ['kind' => 'bank_account', 'name' => 'البنك']);
        $this->books = $this->booksOf($this->ours);
        $this->allWasRead();
        $this->actingAs($this->owner);
    }

    /** طلبٌ يذكره أمرٌ في أودو بمبلغٍ آخر: سؤالٌ لا ربط */
    private function anOrderAskedAbout(string $key = '2411', string $total = '47.753', string $inOdoo = '45.750'): void
    {
        $this->ordered($this->shop, $key, $total, '2026-05-20', ['number' => "#{$key}"]);
        $this->booked($this->books, $key, $inOdoo, ['order_day' => '2026-05-20']);
        $this->look($this->ours, 'order');
    }

    private function aPayoutThatIsShort(): int
    {
        $this->paidOut($this->gate, 'po-1', '294', '2026-05-14', [], ['reference' => 'PAY2026', 'expected_on' => '2026-05-14']);
        $this->moves($this->bank, 'm-1', '2026-05-14', '290.500', ['reference' => 'PAY2026', 'about' => 'تحويل من نور المخترعة']);
        $this->reconciled('2026-05-14', '2026-05-14');

        return (int) $this->caseOf('payout_bank', 'po-1')->id;
    }

    /** المتجرُ وأودو على شيئين، والسؤالُ كما هو */
    private function assertNotLinked(): void
    {
        $this->assertSame(1, max(array_count_values($this->hanging($this->ours, 'order'))));
        $this->assertCount(1, $this->questions($this->ours));
    }

    /** @param array<string, mixed> $x */
    private function page(array $x = []): string
    {
        return route('sourcereview.index', $x + ['company' => (string) $this->ours->id]);
    }

    public function test_a_question_is_answered_from_the_page_and_taken_back_from_it(): void
    {
        $this->anOrderAskedAbout();
        $html = $this->get($this->page())->assertOk()->getContent();
        $words = self::words($html);
        foreach (['أهما الطلب نفسه؟', 'متجر الواحة', 'طلب #2411', '47.753 د.ك', '45.750 د.ك', 'المبلغان مختلفان', 'لا يُربط اثنان بالظن'] as $said) $this->assertStringContainsString($said, $words, $said);
        $this->assertStringNotContainsString('KWD', $words, 'العملةُ باسمها');
        $form = self::forms($html, route('sourcereview.answer'))[0];
        $this->assertSame((string) $this->ours->id, $form['company']);

        $this->post(route('sourcereview.answer'), $form + ['is' => 'yes', 'why' => ' '])->assertSessionHas('err');
        $this->assertNotLinked();
        $this->from($this->page())->post(route('sourcereview.answer'), $form + ['is' => 'yes', 'why' => 'خصمٌ في أودو'])->assertRedirect($this->page())->assertSessionHas('ok');
        $this->assertSame(2, max(array_count_values($this->hanging($this->ours, 'order'))));
        // السببُ مع القرار، والأثرُ يدلّ عليه
        $change = DB::table('fabric_entity_changes')->where('company_id', $this->ours->id)->orderByDesc('id')->first();
        $audit = DB::table('audits')->where('record_id', (string) $this->ours->id)->where('user_id', $this->owner->id)->where('action', Things::AUDIT[$change->act])->sole();
        $this->assertSame(['خصمٌ في أودو', (int) $change->id], [$change->why, json_decode((string) $audit->after, true)['change']]);
        $this->assertStringNotContainsString('أهما الطلب نفسه؟', self::words($this->get($this->page(['tab' => 'questions']))->getContent()));

        $html = $this->get($this->page(['tab' => 'decided']))->assertOk()->getContent();
        foreach (['رُبطا', 'خصمٌ في أودو', $this->owner->name] as $said) $this->assertStringContainsString($said, self::words($html));
        $this->post(route('sourcereview.undo'), self::forms($html, route('sourcereview.undo'))[0] + ['why' => 'أخطأنا'])->assertSessionHas('ok');
        $this->assertCount(1, $this->questions($this->ours));
        $this->assertStringContainsString('رُجع عنه', self::words($this->get($this->page(['tab' => 'decided']))->getContent()));
    }

    /** ما تغيّر بين العرض والإرسال يردّ القرار، ولو كان المرسِلُ هو المالك */
    public function test_an_answer_to_what_changed_since_the_page_was_opened_is_refused(): void
    {
        $this->anOrderAskedAbout();
        $form = self::forms($this->get($this->page())->getContent(), route('sourcereview.answer'))[0];
        $this->ordered($this->shop, '2411', '99', '2026-05-20', ['number' => '#2411'], '2026-05-21T08:00:00Z');
        $this->from($this->page())->post(route('sourcereview.answer'), $form + ['is' => 'yes', 'why' => 'هما واحد'])->assertRedirect($this->page())->assertSessionHas('err');
        $this->assertNotLinked();

        $id = $this->aPayoutThatIsShort();
        $form = self::forms($this->get(route('sourcereview.case', $id))->assertOk()->getContent(), route('sourcereview.accept', $id))[0];
        $this->moves($this->bank, 'm-1', '2026-05-14', '100', ['reference' => 'PAY2026'], '2026-05-24T08:00:00Z');
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->post(route('sourcereview.accept', $id), $form + ['why' => 'رسم'])->assertSessionHas('err');
        $this->assertSame('open', DB::table('reconciliation_cases')->where('id', $id)->value('state'));
        // وبلا بصمة ما عُرض لا قرارَ أصلاً
        $this->post(route('sourcereview.accept', $id), ['why' => 'رسم'])->assertSessionHasErrors('seen');
    }

    public function test_questions_of_one_kind_and_evidence_are_answered_at_once_and_a_question_against_which_something_speaks_is_not_among_them(): void
    {
        foreach (['عسل سدر طبيعي', 'زيت زيتون بكر'] as $at => $name) {
            $this->offers($this->shop, "p{$at}", ['name' => $name]);
            $this->offers($this->other, "q{$at}", ['name' => $name]);
        }
        $this->offers($this->shop, 'p9', ['name' => 'قهوة عربية محمصة', 'sku' => 'A-1']);
        $this->offers($this->other, 'q9', ['name' => 'قهوة عربية محمصة', 'sku' => 'B-2']);
        $this->look($this->ours, 'product');
        $html = $this->get($this->page())->assertOk()->getContent();
        preg_match_all('/name="many\[(\d+)\]" value="([0-9a-f]{32})"/', $html, $its);
        $this->assertCount(2, $its[1], 'ما يعارضه شيءٌ يُجاب وحدَه');
        $this->post(route('sourcereview.answers'), ['company' => (string) $this->ours->id, 'is' => 'yes', 'why' => 'الأسماءُ أسماؤنا', 'many' => array_combine($its[1], $its[2])])->assertSessionHas('ok', 'رُبط 2 منها');
        $this->assertCount(1, $this->questions($this->ours));
        $this->post(route('sourcereview.answers'), ['company' => (string) $this->ours->id, 'is' => 'yes', 'why' => 'سبب'])->assertSessionHasErrors('many');
    }

    public function test_what_was_linked_is_found_and_split_from_the_page(): void
    {
        $this->ordered($this->shop, '2500', '10', '2026-05-20');
        $this->booked($this->books, '2500', '10', ['order_day' => '2026-05-20']);
        $this->look($this->ours, 'order');
        $html = $this->get($this->page(['tab' => 'linked', 'kind' => 'order', 'q' => '2500']))->assertOk()->getContent();
        $form = self::forms($html, route('sourcereview.split'))[0];
        preg_match_all('/name="links\[\]" value="(\d+)"/', $html, $links);
        $this->assertCount(2, $links[1]);
        $this->post(route('sourcereview.split'), $form + ['why' => 'ليس هو'])->assertSessionHasErrors('links');
        $this->post(route('sourcereview.split'), $form + ['why' => 'ليس هو', 'links' => [$links[1][1]]])->assertSessionHas('ok');
        $this->look($this->ours, 'order');
        $this->assertSame(1, max(array_count_values($this->hanging($this->ours, 'order'))), 'لا تعيد القاعدةُ ما فصله شخص');
        $this->assertStringContainsString('لا شيء مربوطاً يحمل «9999»', self::words($this->get($this->page(['tab' => 'linked', 'kind' => 'order', 'q' => '9999']))->getContent()));
    }

    public function test_a_difference_is_accepted_and_opened_again_from_its_page(): void
    {
        $id = $this->aPayoutThatIsShort();
        $list = self::words($this->get($this->page(['tab' => 'cases']))->assertOk()->getContent());
        foreach (['تحويل PAY2026', '294.000 د.ك', '290.500 د.ك', 'ما قيّده البنك أقل بـ3.500 د.ك'] as $said) $this->assertStringContainsString($said, $list, $said);
        $at = route('sourcereview.case', $id);
        $form = self::forms($this->get($at)->assertOk()->getContent(), route('sourcereview.accept', $id))[0];
        $this->from($at)->post(route('sourcereview.accept', $id), $form + ['why' => ''])->assertRedirect($at)->assertSessionHas('err');
        $this->from($at)->post(route('sourcereview.accept', $id), $form + ['why' => 'أبقى البنك رسمه'])->assertRedirect($at)->assertSessionHas('ok');
        $html = $this->get($at)->assertOk()->getContent();
        $this->assertStringContainsString("قبِل {$this->owner->name} الفرق كما هو: أبقى البنك رسمه", self::words($html));
        $this->assertSame([], self::forms($html, route('sourcereview.accept', $id)));
        $this->assertStringContainsString("قبله {$this->owner->name}", self::words($this->get($this->page(['tab' => 'cases', 'show' => 'closed']))->getContent()));
        $this->post(route('sourcereview.reopen', $id), self::forms($html, route('sourcereview.reopen', $id))[0] + ['why' => 'راجعنا الكشف'])->assertSessionHas('ok');
        $this->assertSame('reopened', DB::table('reconciliation_cases')->where('id', $id)->value('state'));
        // ما قالته المصادرُ كما هو
        $this->assertSame(['294.000000', '290.500000'], [$this->fact($this->gate, 'payouts', 'po-1')->amount, $this->fact($this->bank, 'movements', 'm-1')->amount]);
    }

    /** شركةٌ أخرى، ودورٌ بلا الماليّة، وقدرةٌ مطفأة: لا صفحةَ ولا قرار */
    public function test_the_pages_and_the_decisions_are_only_for_who_reads_the_company(): void
    {
        $this->anOrderAskedAbout();
        $id = $this->aPayoutThatIsShort();
        $answer = self::forms($this->get($this->page(['tab' => 'questions']))->getContent(), route('sourcereview.answer'))[0] + ['is' => 'yes', 'why' => 'سبب'];
        $accept = self::forms($this->get(route('sourcereview.case', $id))->getContent(), route('sourcereview.accept', $id))[0] + ['why' => 'سبب'];
        $record = route('sourcereview.record', ['dataset' => 'orders', 'source' => $this->shop->id, 'key' => '2411']);
        $this->get($record)->assertOk();
        $tries = function (int $page, int $other) use ($answer, $accept, $id, $record): void {
            $this->get($this->page())->assertStatus($page);
            $this->get(route('sourcereview.case', $id))->assertStatus($other);
            $this->get($record)->assertStatus($other);
            $this->post(route('sourcereview.answer'), $answer)->assertStatus($other);
            $this->post(route('sourcereview.answers'), ['many' => [$answer['question'] => $answer['seen']]] + $answer)->assertStatus($other);
            $this->post(route('sourcereview.accept', $id), $accept)->assertStatus($other);
        };
        $this->actingAs($this->reader(companies: [$this->theirs], role: ['matrix' => self::DECIDES]));
        $tries(404, 404);
        $this->get(route('sourcereview.index'))->assertOk()->assertDontSee((string) $this->ours->id)->assertDontSee('شركتنا المخترعة');
        $this->actingAs($this->reader(['tasks', 'banks'], [$this->ours]));
        $tries(403, 403);
        $this->actingAs($this->reader(companies: [$this->ours], role: ['matrix' => self::DECIDES, 'field_rules' => ['fin' => ['total' => 'hide']]]));
        $tries(403, 403);
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'إيقاف');
        foreach ([$this->owner, $this->reader(companies: [$this->ours], role: ['matrix' => self::DECIDES])] as $u) {
            $this->actingAs($u);
            $tries(404, 404);
        }
        $this->assertSame([FabricEntityLink::PROPOSED, 'open'], [$this->questions($this->ours)->first()->state, DB::table('reconciliation_cases')->where('id', $id)->value('state')]);
    }

    /** من يقرأ ولا يعدّل المالية: يرى الطرفين بلا نموذج، ولا يُقبل منه ما يرسله */
    public function test_who_only_reads_has_no_form_and_may_not_send_one(): void
    {
        $this->anOrderAskedAbout();
        $id = $this->aPayoutThatIsShort();
        $answer = self::forms($this->get($this->page(['tab' => 'questions']))->getContent(), route('sourcereview.answer'))[0];
        $seen = self::forms($this->get(route('sourcereview.case', $id))->getContent(), route('sourcereview.accept', $id))[0]['seen'];
        $this->actingAs($this->reader(['fin', 'banks'], [$this->ours]));
        $html = $this->get($this->page(['tab' => 'questions']))->assertOk()->assertSee('يجيب هنا من يعدّل المستندات المالية بلا موافقة غيره')->getContent();
        $this->assertStringContainsString('طلب #2411', self::words($html));
        $this->assertSame([], self::forms($html, route('sourcereview.answer')));
        $this->assertSame([], self::forms($this->get(route('sourcereview.case', $id))->assertOk()->getContent(), route('sourcereview.accept', $id)));
        $this->post(route('sourcereview.answer'), $answer + ['is' => 'yes', 'why' => 'سبب'])->assertForbidden();
        $this->post(route('sourcereview.accept', $id), ['seen' => $seen, 'why' => 'سبب'])->assertForbidden();
        $this->assertNotLinked();
    }

    /** حالاتُ البنك وبيانُه: لمن يرى البنك، وبيانُه لمن يرى رقمَ الحساب */
    public function test_bank_cases_and_bank_words_are_only_for_who_may_read_them(): void
    {
        $id = $this->aPayoutThatIsShort();
        $movement = route('sourcereview.record', ['dataset' => 'movements', 'source' => $this->bank->id, 'key' => 'm-1']);
        $this->assertStringContainsString('نور المخترعة', self::words($this->get(route('sourcereview.case', $id))->getContent()));

        $this->actingAs($this->reader(companies: [$this->ours], role: ['matrix' => self::DECIDES, 'field_rules' => ['banks' => ['iban' => 'hide']]]));
        foreach ([route('sourcereview.case', $id), $movement] as $at) {
            $html = $this->get($at)->assertOk()->getContent();
            $this->assertStringNotContainsString('نور', $html);
            $this->assertStringContainsString('لا يظهر لدورك', $html);
        }
        $this->actingAs($this->reader(['fin'], [$this->ours]));
        $this->get(route('sourcereview.case', $id))->assertNotFound();
        $this->get($movement)->assertNotFound();
        $html = $this->get($this->page(['tab' => 'cases']))->assertOk()->getContent();
        foreach (['PAY2026', '290.500', 'ما قيّده البنك'] as $never) $this->assertMaskedValueAbsent($html, $never);
    }

    /** سجلٌّ بكلِّ ما قاله مصدرُه، وبيعُه كاملاً، وما يُسأل عنه */
    public function test_a_record_tells_how_it_stood_and_that_a_question_about_it_is_open(): void
    {
        $this->anOrderAskedAbout();
        $this->ordered($this->shop, '2411', '45.750', '2026-05-20', ['number' => '#2411', 'payment_state' => 'partly_refunded'], '2026-05-22T08:00:00Z');
        $at = route('sourcereview.record', ['dataset' => 'orders', 'source' => $this->shop->id, 'key' => '2411']);
        $words = self::words($this->get($at)->assertOk()->getContent());
        foreach (['#2411', 'سؤال واحد عن ربطه بغيره بلا جواب', 'بيع واحد', '47.753 د.ك', '45.750 د.ك', 'القائمة الآن'] as $said) $this->assertStringContainsString($said, $words, $said);
        $this->get($this->page(['tab' => 'questions', 'kind' => 'order']))->assertOk()->assertSee('أهما الطلب نفسه؟');
        foreach ([['dataset' => 'orders', 'source' => $this->shop->id, 'key' => 'nothing'], ['dataset' => 'users', 'source' => $this->shop->id, 'key' => '2411'], ['dataset' => 'orders', 'source' => 'x', 'key' => '2411'], ['dataset' => 'orders', 'source' => $this->strange->id, 'key' => '2411'], []] as $no) {
            $this->get(route('sourcereview.record', $no))->assertNotFound();
        }
    }

    /** ما في الرابط ممّا ليس من الصفحة لا يُسقطها */
    public function test_words_in_the_address_that_mean_nothing_do_not_break_the_page(): void
    {
        $this->aPayoutThatIsShort();
        foreach ([['tab' => 'x'], ['tab' => ['a']], ['tab' => 'cases', 'kind' => 'x', 'show' => 'x'], ['tab' => 'cases', 'page' => '999'], ['tab' => 'linked', 'kind' => 'x', 'q' => str_repeat('ق', 500)], ['tab' => 'decided', 'page' => '-1']] as $x) $this->get($this->page($x))->assertOk();
        foreach (['x', '00000000-0000-0000-0000-000000000000'] as $company) $this->get(route('sourcereview.index', ['company' => $company]))->assertNotFound();
        $this->get('/source-review/cases/999999')->assertNotFound();
        // وبلا شركةٍ في الرابط: حيث ينتظر شيء
        $this->get(route('sourcereview.index'))->assertOk()->assertSee('ما لا يتفق')->assertSee('تحويل PAY2026');
    }

    public function test_it_is_in_the_menu_of_who_may_open_it_alone(): void
    {
        $may = fn (?User $u): bool => \App\Support\Platform\InformationArchitecture::make()->guard('source_review', $u);
        $this->assertSame([true, true, false, false], array_map($may, [$this->owner, $this->reader(['fin'], [$this->ours]), $this->reader(['tasks'], [$this->ours]), null]));
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'إيقاف');
        $this->assertFalse($may($this->reader(['fin'], [$this->ours])));
        $this->assertTrue($may($this->reader(['fin'], [$this->theirs])));
    }
}
