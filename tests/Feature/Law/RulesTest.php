<?php

namespace Tests\Feature\Law;

use App\Models\LawPack;
use App\Models\LawQualified;
use App\Models\LawRule;
use App\Models\LawRuleVersion;
use App\Models\LawSource;
use App\Models\LegalEntity;
use App\Models\LegalEntityGrant;
use App\Support\Law\Rules\QualifiedDesk;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Rules\RuleScope;
use App\Support\Law\Rules\Verdicts;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** القواعدُ من المسودة إلى الحكم: من يكتب ومن يوقّع ومن يعتمد، ومتى يُقال «لا نعرف» */
class RulesTest extends TestCase
{
    use RefreshDatabase, RuleFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRules();
    }

    private function kw(): LegalEntity
    {
        $this->linked($e = $this->entity(), $this->co);

        return $e;
    }

    /** @return array<string, mixed> */
    private function says(LegalEntity $e, ?\App\Models\User $u = null, array $asked = [], ?string $day = null): array
    {
        return Verdicts::of($u ?? $this->writer, $e, $day ?? today()->toDateString(), $asked);
    }

    public function test_it_ships_without_law(): void
    {
        LawRuleVersion::query()->toBase()->delete();
        foreach ([LawRule::class, LawSource::class, LawPack::class] as $m) $m::query()->toBase()->delete();
        $this->assertSame(0, LawPack::count() + LawRule::count());
        $e = $this->kw();
        $this->assertSame('none', $this->says($e)['why']);
        $this->actingAs($this->writer)->get(route('law.rules.entity', $e->id))->assertOk()->assertSee('لا نعرف ما يلزم هنا')->assertDontSee('ملتزم');
        $this->get(route('law.rules.packs'))->assertOk()->assertSee('لا يأتي النظامُ بقانون');
    }

    public function test_a_rule_speaks_only_after_two_people_and_a_covered_country(): void
    {
        $e = $this->kw();
        $this->fact($e, 'employee_count', ['count' => '9']);
        $v = $this->ready();
        $this->qualified();
        $this->assertSame('none', $this->says($e)['why']);
        $this->passed($v);
        // القاعدةُ معتمدة، وبيانُ التغطية لم يُعتمد
        $this->assertSame('none', $this->says($e)['why']);
        $this->coverage();
        $of = $this->says($e);
        $this->assertNull($of['why']);
        $this->assertCount(1, $of['verdicts']);
        $x = $of['verdicts'][0];
        $this->assertSame('yes', $x['answer']);
        $this->assertSame($v->id, $x['version']->id);
        $this->assertSame('نصٌّ تجريبيّ', $x['cites'][0]['source']?->title);
        $this->assertTrue($x['unverified']);
        $this->actingAs($this->writer)->get(route('law.rules.entity', $e->id))->assertOk()->assertSeeInOrder(['قاعدةٌ تجريبية', 'تنطبق', 'بُني على ما لم يُتحقَّق منه', 'بند 1', 'KW-2', 'ليس رأياً قانونياً']);
    }

    public function test_what_the_file_does_not_say_is_unknown_not_no(): void
    {
        $e = $this->kw();
        $this->passed($this->ready());
        $this->coverage();
        $x = $this->says($e)['verdicts'][0];
        $this->assertSame('unknown', $x['answer']);
        $this->assertSame(['عدد الموظفين' => 'ليس مكتوباً في الملف'], $x['missing']);
        $this->assertSame([], $x['says']);
        $this->fact($e, 'has_none', ['what' => 'employee_count']);
        $this->assertSame('no', $this->says($e)['verdicts'][0]['answer']);
    }

    public function test_withdrawn_and_expired_rules_take_their_verdict_with_them(): void
    {
        $e = $this->kw();
        $this->fact($e, 'employee_count', ['count' => '9']);
        $this->coverage();
        $v = $this->passed($this->ready());
        $short = $this->passed($this->ready(['to' => '2027-03-12']));
        $this->assertCount(2, $this->says($e)['verdicts']);
        $this->assertTrue(Verdicts::stands($v->id, '2027-03-10'));
        RuleDesk::withdraw($this->second, $v, 'نُقض مصدرُها');
        $this->assertCount(1, $this->says($e)['verdicts']);
        $this->assertFalse(Verdicts::stands($v->id, '2027-03-10'));
        $this->travelTo(now()->addDays(3));
        $this->assertSame([], $this->says($e)['verdicts']);
        $this->assertFalse(Verdicts::stands($short->id, '2027-03-13'));
        $this->actingAs($this->writer)->get(route('law.rules.entity', $e->id))->assertSee('لا يعني هذا أن لا شيءَ يلزم');
    }

    public function test_only_a_qualified_person_signs_and_only_what_was_shown(): void
    {
        $v = $this->ready();
        $seen = RuleDesk::seen($v);
        $this->assertStringContainsString('مؤهَّلٌ مسجَّل', $this->refusal(fn () => RuleDesk::sign($this->adviser, $v, $seen))['version'][0]);
        $this->qualified($this->adviser, 'SA');
        $this->refusal(fn () => RuleDesk::sign($this->adviser, $v, $seen));
        $this->qualified();
        // تغيّر المصدرُ بعد أن فُتحت الصفحة
        RuleDesk::source($this->writer, $this->pack, ['kind' => 'other', 'title' => 'نصٌّ آخر'], $this->text->id);
        $this->assertStringContainsString('تغيّرت', $this->refusal(fn () => RuleDesk::sign($this->adviser, $v, $seen))['version'][0]);
        $this->unasked(fn () => RuleDesk::sign($this->adviser, $v, RuleDesk::seen($v->fresh())));
        // وبعد التوقيع لا يتغيّر مصدرُها
        $this->refusal(fn () => RuleDesk::source($this->writer, $this->pack, ['kind' => 'other', 'title' => 'ثالث'], $this->text->id));
        // وإن عُدّلت سقط التوقيع
        $this->written($v->fresh(), ['title' => 'غيرُها']);
        $this->assertSame(['draft', null], [$v->fresh()->state, $v->fresh()->signed_by]);
    }

    public function test_no_one_approves_what_they_wrote_or_signed_even_the_owner(): void
    {
        $this->qualified();
        $v = $this->ready();
        $this->unasked(fn () => RuleDesk::sign($this->adviser, $v->fresh(), RuleDesk::seen($v->fresh())));
        $this->assertNull(RuleDesk::unapprovable($this->second, $v->fresh()));
        $this->assertNull(RuleDesk::unapprovable($this->owner, $v->fresh()));
        $this->assertNotNull(RuleDesk::unapprovable($this->adviser, $v->fresh()));
        $this->assertNotNull(RuleDesk::unapprovable($this->writer, $v->fresh()));
        // كتب المالكُ حرفاً فيها
        $this->unasked(fn () => RuleDesk::write($this->owner, $v->fresh(), ['title' => 'عدّلها المالك'] + ['statement' => 'س', 'expression' => $v->expression, 'inputs' => [], 'outcome' => ['what' => 'ف'], 'cites' => $v->cites, 'from' => '2027-01-01', 'to' => '']));
        $this->unasked(fn () => RuleDesk::sign($this->adviser, $v->fresh(), RuleDesk::seen($v->fresh())));
        $this->assertStringContainsString('غيرُك', (string) RuleDesk::unapprovable($this->owner, $v->fresh()));
        // حسابُ المؤهَّل كلمتُه بيد من يعتمد
        $this->adviser->forceFill(['password_set_by' => $this->second->id])->saveQuietly();
        $this->assertNotNull(RuleDesk::unapprovable($this->second, $v->fresh()));
        $this->refusal(fn () => RuleDesk::approve($this->second, $v->fresh(), RuleDesk::seen($v->fresh())));
    }

    public function test_a_revoked_qualification_stops_the_approval_and_flags_what_was_approved(): void
    {
        $old = $this->passed($this->ready());
        $v = $this->ready();
        $this->unasked(fn () => RuleDesk::sign($this->adviser, $v->fresh(), RuleDesk::seen($v->fresh())));
        $seen = RuleDesk::seen($v->fresh());
        QualifiedDesk::revoke($this->second, (string) LawQualified::orderBy('id')->firstOrFail()->id, 'انتهى ترخيصُه');
        $this->assertStringContainsString('تأهيل', $this->refusal(fn () => RuleDesk::approve($this->second, $v->fresh(), $seen))['version'][0]);
        $this->assertSame('active', $old->fresh()->state);
        $this->assertStringContainsString('تأهيل', (string) $old->fresh()->review_why);
        $this->refusal(fn () => RuleDesk::keep($this->adviser, $old->fresh(), 'قابلتُها من جديد', RuleDesk::seen($old->fresh())));
        $this->qualified($other = $this->person());
        $this->unasked(fn () => RuleDesk::keep($other, $old->fresh(), 'قابلتُها من جديد', RuleDesk::seen($old->fresh())));
        $this->assertNull($old->fresh()->review_at);
    }

    public function test_a_new_version_ends_the_one_before_it_the_night_before(): void
    {
        $e = $this->kw();
        $this->fact($e, 'employee_count', ['count' => '9']);
        $this->coverage();
        $one = $this->passed($this->ready());
        $two = RuleDesk::next($this->writer, $one->rule);
        $this->refusal(fn () => RuleDesk::next($this->writer, $one->rule));
        $this->assertNull($two->in_force_from);
        $two = $this->passed($this->written($two, ['title' => 'الثانية', 'from' => '2027-04-01', 'expression' => $one->expression]));
        $this->assertSame(['active', '2027-03-31'], [$one->fresh()->state, $one->fresh()->until()]);
        $this->assertSame([$one->id], array_map(fn ($x) => $x['version']->id, $this->says($e)['verdicts']));
        $this->travelTo('2027-04-01 10:00');
        $this->assertSame([$two->id], array_map(fn ($x) => $x['version']->id, $this->says($e)['verdicts']));
        $this->assertSame([$one->id], array_map(fn ($x) => $x['version']->id, $this->says($e, day: '2027-03-31')['verdicts']));
        // ومن بداية الأولى نفسِها تحلّ محلَّها كلَّها
        $three = $this->passed($this->written(RuleDesk::next($this->writer, $one->rule), ['title' => 'الثالثة', 'from' => '2026-01-01', 'expression' => $one->expression]));
        $this->assertSame(['superseded', 'superseded', 'active'], [$one->fresh()->state, $two->fresh()->state, $three->fresh()->state]);
        // ونسخةٌ تنتهي وسطَها تترك فجوة، فتُردّ
        $four = $this->written(RuleDesk::next($this->writer, $one->rule), ['title' => 'الرابعة', 'from' => '2027-05-01', 'to' => '2027-05-31', 'expression' => $one->expression]);
        $this->unasked(fn () => RuleDesk::sign($this->adviser, $four->fresh(), RuleDesk::seen($four->fresh())));
        $this->assertStringContainsString('2027-05-31', (string) RuleDesk::unapprovable($this->second, $four->fresh()));
    }

    public function test_a_draft_needs_its_source_and_examples_that_pass(): void
    {
        $this->qualified();
        $v = $this->written(RuleDesk::start($this->writer, $this->pack, 'duty'), ['cites' => []]);
        $this->assertSame(['مصدرٌ ومادّتُه', 'مثالٌ تنطبق فيه ومثالٌ لا تنطبق'], RuleDesk::lacks($v));
        $v = $this->ready(yes: '6', no: '7');
        $this->assertContains('أمثلةٌ تجيب كما يُنتظر', RuleDesk::lacks($v));
        $this->refusal(fn () => RuleDesk::sign($this->adviser, $v, RuleDesk::seen($v)));
        // مصدرُ دولةٍ أخرى لا يُستند إليه
        $sa = RuleDesk::source($this->writer, RuleDesk::pack($this->writer, 'SA'), ['kind' => 'other', 'title' => 'نصٌّ هناك']);
        $this->assertArrayHasKey('cites', $this->refusal(fn () => $this->written($v, ['cites' => [['source' => $sa->id, 'article' => '1', 'quote' => null]]])));
        $this->expectException(\LogicException::class);
        $this->passed($this->ready())->update(['statement' => 'غيرُ ما وُقّع']);
    }

    public function test_a_row_changed_behind_the_desk_is_not_counted(): void
    {
        $e = $this->kw();
        $this->fact($e, 'employee_count', ['count' => '9']);
        $this->coverage();
        $v = $this->passed($this->ready());
        LawRuleVersion::whereKey($v->id)->toBase()->update(['statement' => 'كُتب من القاعدة مباشرة']);
        $this->assertSame([], $this->says($e)['verdicts']);
    }

    public function test_private_facts_and_hidden_fields_give_no_verdict_to_who_cannot_read_them(): void
    {
        $e = $this->kw();
        $this->fact($e, 'share_capital', ['amount' => '734812', 'currency' => 'KWD']);
        $this->coverage();
        $this->passed($this->ready(['expression' => ['test' => ['input' => 'capital.issued', 'of' => 'one', 'op' => '>', 'values' => ['100'], 'unit' => 'KWD']]], yes: '101', no: '99'));
        $this->assertSame('yes', $this->says($e)['verdicts'][0]['answer']);
        $x = $this->says($e, $this->adviser)['verdicts'][0];
        $this->assertSame(['hidden', [], [], false], [$x['answer'], $x['reasons'], $x['missing'], $x['unverified']]);
        $this->actingAs($this->adviser)->get(route('law.rules.entity', $e->id))->assertOk()->assertSee('بما لا يظهر لحسابك')->assertDontSee('بُني على ما لم يُتحقَّق منه')->assertDontSee('734812')->assertDontSee('734,812');
        $blind = $this->person(self::WRITE, null, ['field_rules' => ['companies' => ['country' => 'hide']]]);
        $this->assertContains('country', \App\Support\Law\EntityScope::hidden($blind));
        $this->assertSame('hidden', $this->says($e, $blind)['why']);
        $this->actingAs($blind)->get(route('law.rules.entity', $e->id))->assertOk()->assertDontSee('في الكويت');
    }

    public function test_an_answer_typed_now_is_used_and_not_kept(): void
    {
        $e = $this->kw();
        $this->coverage();
        $v = $this->passed($this->ready(['expression' => ['test' => ['input' => 'asked.1', 'of' => 'one', 'op' => '>', 'values' => ['100'], 'unit' => 'KWD']], 'inputs' => ['asked.1' => ['label' => 'مبيعاتٌ تجريبية', 'type' => 'amount', 'unit' => 'KWD']]], yes: '101', no: '99'));
        $this->assertSame('unknown', $this->says($e)['verdicts'][0]['answer']);
        $this->actingAs($this->writer)->post(route('law.rules.ask', $e->id), ['asked' => ["{$v->id}:asked.1" => '48213']])->assertOk()->assertSee('48213')->assertSee('كُتبت الآن');
        $this->assertSame('yes', $this->says($e, asked: ["{$v->id}:asked.1" => '48213'])['verdicts'][0]['answer']);
        $this->assertSame('unknown', $this->says($e, asked: ["{$v->id}:asked.1" => 'كثير'])['verdicts'][0]['answer']);
        $this->get(route('law.rules.entity', $e->id))->assertDontSee('48213');
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table((new \App\Models\AuditEntry)->getTable())->where('name', 'like', '%48213%')->count());
    }

    public function test_the_doors_refuse_another_company_a_missing_right_and_a_closed_feature(): void
    {
        $e = $this->kw();
        $v = $this->ready();
        $pages = [route('law.rules.packs'), route('law.rules.people'), route('law.rules.pack', $this->pack->id), route('law.rules.version', $v->id), route('law.rules.edit', $v->id)];
        $elsewhere = $this->person(self::WRITE + ['lawRules' => 1], [(string) $this->sister->id]);
        $plain = $this->person(['v' => 1, 'e' => 1]);
        foreach ([$elsewhere, $plain] as $u) {
            foreach ($pages as $p) $this->actingAs($u)->get($p)->assertForbidden();
            $this->post(route('law.rules.act'), ['do' => 'pack', 'country' => 'SA'])->assertForbidden();
        }
        $this->actingAs($elsewhere)->get(route('law.rules.entity', $e->id))->assertNotFound();
        $this->post(route('law.rules.ask', $e->id))->assertNotFound();
        // يصله من شركةٍ لم تُفعَّل لها القواعد، وللكيان شركةٌ أخرى مفعَّلة لا يراها
        $this->linked($e, $this->sister);
        $this->get(route('law.entity', $e->id))->assertOk()->assertDontSee(route('law.rules.entity', $e->id));
        $this->get(route('law.rules.entity', $e->id))->assertForbidden();
        $this->actingAs($this->person())->get(route('law.rules.edit', $v->id))->assertForbidden();
        // ومن مُنح الكيانَ باسمه يقرأ حكمَه، لا صفحاتِ القواعد
        LegalEntityGrant::create(['legal_entity_id' => $e->id, 'user_id' => $plain->id, 'purpose' => 'مراجعة', 'starts_on' => today()]);
        $this->actingAs($plain->fresh())->get(route('law.rules.entity', $e->id))->assertOk();
        $this->get(route('law.rules.packs'))->assertForbidden();
        CompanyFeatures::set($this->owner, RuleScope::FEATURE, (string) $this->co->id, false, 'أُطفئت');
        foreach ([...$pages, route('law.rules.entity', $e->id)] as $p) $this->actingAs($this->owner)->get($p)->assertNotFound();
        $this->post(route('law.rules.act'), ['do' => 'pack', 'country' => 'SA'])->assertNotFound();
        $this->assertSame(1, LawPack::count());
    }

    public function test_the_whole_way_through_the_pages(): void
    {
        $this->actingAs($this->owner)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])->post(route('law.rules.act'), ['do' => 'qualify', 'user' => $this->adviser->id, 'country' => 'KW', 'title' => 'محامٍ', 'body' => 'جهة', 'licence_no' => '7'])->assertSessionHasNoErrors()->assertRedirect(route('law.rules.people'));
        $this->get(route('law.rules.people'))->assertOk()->assertSee($this->adviser->name);
        $this->actingAs($this->writer)->post(route('law.rules.act'), ['do' => 'rule', 'pack' => $this->pack->id, 'kind' => 'threshold']);
        $v = LawRuleVersion::whereHas('rule', fn ($q) => $q->where('kind', 'threshold'))->orderBy('id')->firstOrFail();
        $this->get(route('law.rules.edit', $v->id))->assertOk()->assertSee('ما الذي يُنظر فيه؟');
        $this->post(route('law.rules.act'), ['do' => 'write', 'version' => $v->id, 'title' => 'حدٌّ تجريبيّ', 'statement' => 'جملة', 'from' => '2027-01-01', 'outcome' => ['what' => 'سجلٌّ تجريبيّ', 'amount' => '١٠٠', 'currency' => 'KWD'],
            'when' => [['group' => 1, 'input' => 'employees', 'op' => '>=', 'value' => '7']], 'cites' => [['source' => $this->text->id, 'article' => 'بند 2']]])->assertSessionHasNoErrors()->assertRedirect(route('law.rules.version', $v->id));
        foreach ([['تنطبق', '8', 'yes'], ['لا', '2', 'no']] as [$n, $x, $a]) $this->post(route('law.rules.act'), ['do' => 'case', 'version' => $v->id, 'name' => $n, 'given' => ['employees' => $x], 'expect' => $a])->assertSessionHasNoErrors();
        $this->get(route('law.rules.version', $v->id))->assertOk()->assertSee('«عدد الموظفين» لا يقلّ عن 7')->assertSee('يوقّعها مؤهَّلٌ مسجَّل');
        // التوقيعُ يسأل «من أنت»
        $sign = ['do' => 'sign', 'version' => $v->id, 'seen' => RuleDesk::seen($v->fresh())];
        $this->flushSession();
        $this->actingAs($this->adviser)->post(route('law.rules.act'), $sign);
        $this->assertSame('draft', $v->fresh()->state);
        $this->confirmed($this->adviser)->post(route('law.rules.act'), $sign)->assertSessionHasNoErrors();
        $this->assertSame('signed', $v->fresh()->state);
        $go = ['do' => 'approve', 'version' => $v->id, 'seen' => RuleDesk::seen($v->fresh())];
        $this->flushSession();
        $this->actingAs($this->second)->post(route('law.rules.act'), $go);
        $this->assertSame('signed', $v->fresh()->state);
        $this->get(route('law.rules.version', $v->id))->assertOk()->assertSee('اعتمدها');
        $this->confirmed($this->second)->post(route('law.rules.act'), $go)->assertSessionHasNoErrors();
        $this->assertSame('active', $v->fresh()->state);
        $this->get(route('law.rules.pack', $this->pack->id))->assertOk()->assertSee('حدٌّ تجريبيّ');
        $this->get(route('law.rules.packs'))->assertOk()->assertSee('قاعدة واحدة');
    }
}
