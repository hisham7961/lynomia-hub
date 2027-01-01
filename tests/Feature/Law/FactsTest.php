<?php

namespace Tests\Feature\Law;

use App\Models\ComplianceItem;
use App\Models\Document;
use App\Models\LegalEntity;
use App\Models\LegalEntityFact;
use App\Models\User;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\Facts\Ownership;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** الحقيقةُ المؤرَّخة: ما كان في يومٍ يُقرأ كما كان، والتصحيحُ صفٌّ جديد */
class FactsTest extends TestCase
{
    use LawFixture;

    private LegalEntity $e;

    private User $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        $this->e = $this->entity();
        $this->linked($this->e, $this->co);
        $this->u = $this->person(self::WRITE, null, ['matrix' => ['files' => ['v' => 1], 'compliance' => ['v' => 1]]]);
    }

    /** @param array<string, string> $value */
    private function write(string $key, array $value, string $from, array $said = [], ?string $follows = null, bool $correction = false, ?string $why = null): LegalEntityFact
    {
        return FactBook::record($this->u, $this->e, $key, $value, ['from' => $from] + $said, $follows, $correction, $why);
    }

    /** @return list<string> */
    private function said(string $day, string $key, string $field): array
    {
        return FactBook::on($this->e, $day, true)->where('fact_key', $key)->map(fn (LegalEntityFact $f) => $f->said()[$field] ?? '')->values()->all();
    }

    private function refused(string $field, callable $do): void
    {
        try {
            $do();
        } catch (ValidationException $x) {
            $this->assertArrayHasKey($field, $x->errors(), json_encode($x->errors(), JSON_UNESCAPED_UNICODE));

            return;
        }
        $this->fail('قُبل ما كان يُردّ: ' . $field);
    }

    public function test_a_past_day_reads_as_it_was(): void
    {
        $a = $this->write('registered_address', ['address' => 'المرقاب'], '2020-01-01');
        // حالٌ واحدةٌ في اليوم: الجديدةُ تُنهي ما قبلها بلا تسمية
        $this->write('registered_address', ['address' => 'الشرق'], '2024-06-01');
        $this->assertSame([['المرقاب'], ['الشرق'], []], [$this->said('2024-05-31', 'registered_address', 'address'), $this->said('2024-06-01', 'registered_address', 'address'), $this->said('2019-12-31', 'registered_address', 'address')]);
        $this->assertSame('2024-05-31', $a->fresh()->to());
        // وما يُكتب قبل حالٍ مسجَّلة ينتهي ليلةَ بدأت
        $this->write('registered_address', ['address' => 'حولّي'], '2018-01-01');
        $this->assertSame([['حولّي'], ['المرقاب']], [$this->said('2019-12-31', 'registered_address', 'address'), $this->said('2020-01-01', 'registered_address', 'address')]);
        $page = fn (string $day) => $this->actingAs($this->u)->get(route('law.entity', [$this->e->id, 'on' => $day]))->assertOk();
        $page('2024-05-31')->assertSee('المرقاب')->assertDontSee('الشرق');
        $page('2024-06-01')->assertSee('الشرق')->assertDontSee('المرقاب');
    }

    public function test_a_correction_is_a_new_row_and_the_wrong_one_is_read_on_no_day(): void
    {
        $a = $this->write('registered_address', ['address' => 'المرقاب'], '2020-01-01');
        $this->write('registered_address', ['address' => 'الشرق'], '2024-06-01');
        $this->refused('reason', fn () => $this->write('registered_address', ['address' => 'القبلة'], '2020-01-01', [], (string) $a->id, true));
        $b = $this->write('registered_address', ['address' => 'القبلة'], '2020-01-01', [], (string) $a->id, true, 'العنوانُ في العقد غيرُه');
        $this->assertSame([['القبلة'], ['الشرق']], [$this->said('2022-01-01', 'registered_address', 'address'), $this->said('2025-01-01', 'registered_address', 'address')]);
        $this->assertSame(['2024-05-31', $a->fresh()->superseded_by_id !== null], [$b->fresh()->to(), true]);
        $this->assertNotNull($a->fresh()->withdrawn_at);
        $this->assertSame(3, $this->e->facts()->count(), 'الصفُّ القديمُ باقٍ');
        // ولا يمتدّ التصحيحُ فوق ما بعده
        $this->refused('to', fn () => $this->write('registered_address', ['address' => 'x'], '2020-01-01', ['to' => '2024-07-01'], (string) $b->id, true, 'سببٌ آخر'));
        $this->refused('fact', fn () => $this->write('registered_address', ['address' => 'x'], '2020-01-01', [], (string) $a->id, true, 'مرّةً أخرى'));
    }

    public function test_an_ending_written_by_mistake_is_reopened_by_a_correction(): void
    {
        $d = $this->write('director', ['name' => 'هند'], '2024-01-01');
        FactBook::end($this->u, $this->e, (string) $d->id, '2026-12-31', 'قيل إنها غادرت');
        $this->assertSame([[], ['هند']], [$this->said('2027-01-01', 'director', 'name'), $this->said('2026-12-31', 'director', 'name')]);
        $this->write('director', ['name' => 'هند'], '2024-01-01', [], (string) $d->id, true, 'لم تغادر');
        $this->assertSame(['هند'], $this->said('2027-01-01', 'director', 'name'));
        $this->refused('last_day', fn () => FactBook::end($this->u, $this->e, (string) $this->e->facts()->whereNull('withdrawn_at')->sole()->id, '2023-01-01'));
    }

    public function test_a_withdrawn_row_gives_its_days_back_to_what_it_replaced(): void
    {
        $a = $this->write('registered_address', ['address' => 'المرقاب'], '2020-01-01');
        $b = $this->write('registered_address', ['address' => 'الشرق'], '2024-06-01');
        $this->refused('reason', fn () => FactBook::withdraw($this->u, $this->e, (string) $b->id, ' '));
        FactBook::withdraw($this->u, $this->e, (string) $b->id, 'لم ينتقل');
        $this->assertSame(['المرقاب'], $this->said('2026-01-01', 'registered_address', 'address'));
        $this->assertNull($a->fresh()->to());
        // ما انتهى في يومه لسببٍ آخر لا يمتدّ
        $c = $this->write('director', ['name' => 'هند'], '2020-01-01', ['to' => '2021-12-31']);
        $d = $this->write('director', ['name' => 'مريم'], '2023-01-01', [], (string) $c->id);
        FactBook::withdraw($this->u, $this->e, (string) $d->id, 'لم تُعيَّن');
        $this->assertSame('2021-12-31', $c->fresh()->to());
        $this->assertSame([], $this->said('2023-06-01', 'director', 'name'));
    }

    public function test_the_shares_of_a_class_never_pass_a_hundred_on_any_day(): void
    {
        $a = $this->write('shareholder', ['name' => 'سالم', 'percentage' => '60'], '2020-01-01');
        $this->write('shareholder', ['name' => 'هند', 'percentage' => '٣٣٫٣٣'], '2020-01-01');
        $this->refused('value.percentage', fn () => $this->write('shareholder', ['name' => 'مريم', 'percentage' => '6.68'], '2020-01-01'));
        // ولا في يومٍ لاحقٍ يبدأ فيه غيرُها، ولو صحّت يوم بدأت
        $this->refused('value.percentage', fn () => $this->write('shareholder', ['name' => 'مريم', 'percentage' => '50'], '2019-01-01'));
        $this->write('shareholder', ['name' => 'مريم', 'percentage' => '50'], '2019-01-01', ['to' => '2019-12-31']);
        $own = Ownership::of(FactBook::on($this->e, '2027-01-01', true)->where('fact_key', 'shareholder'));
        $this->assertSame(['incomplete', '93.33', '6.67'], [$own['state'], $own['classes'][0]['total'], $own['classes'][0]['left']]);
        // حصّةٌ تتغيّر من يومٍ: القديمةُ تنتهي ليلتَها فلا تُجمعان
        $this->write('shareholder', ['name' => 'سالم', 'percentage' => '66.67'], '2026-01-01', [], (string) $a->id);
        $this->assertSame('complete', Ownership::of(FactBook::on($this->e, '2027-01-01', true)->where('fact_key', 'shareholder'))['state']);
        // فئةٌ أخرى تُجمع وحدَها
        $this->write('shareholder', ['name' => 'صندوق', 'percentage' => '100', 'share_class' => 'ممتازة'], '2026-01-01');
        // وتغييرٌ لم يعد يطابق ما في الملفّ يُردّ
        $this->refused('fact', fn () => $this->write('shareholder', ['name' => 'سالم', 'percentage' => '10'], '2026-05-01', [], (string) $a->id));
    }

    public function test_what_is_written_is_read_exactly_and_kept_encrypted(): void
    {
        $f = $this->write('share_capital', ['amount' => '100000.500', 'currency' => 'د.ك', 'paid_up' => '100000.5', 'nominal' => '0.100'], '2020-01-01');
        $this->assertSame(['amount' => '100000.5', 'currency' => 'KWD', 'paid_up' => '100000.5', 'nominal' => '0.1'], $f->fresh()->said());
        $this->assertStringNotContainsString('100000', (string) DB::table('legal_entity_facts')->where('id', $f->id)->value('value'));
        foreach ([['amount' => '1e5', 'currency' => 'KWD'], ['amount' => '100', 'currency' => 'ريال'], ['amount' => '100'], ['amount' => '100', 'currency' => 'KWD', 'x' => '1'], ['amount' => '100', 'currency' => 'KWD', 'paid_up' => '101'], ['amount' => '-5', 'currency' => 'KWD']] as $bad) {
            $this->refused(array_key_first($this->why($bad)), fn () => $this->write('share_capital', $bad, '2021-01-01'));
        }
        $this->refused('value.percentage', fn () => $this->write('shareholder', ['name' => 'x', 'percentage' => '0'], '2021-01-01'));
        $this->refused('value.last_four', fn () => $this->write('bank_account', ['bank' => 'x', 'last_four' => '12345'], '2021-01-01'));
        $this->refused('from', fn () => $this->write('branch', ['label' => 'x', 'country' => 'KW'], '2021-02-30'));
        // الحقيقةُ لا تُعدَّل في مكانها
        $this->expectException(\LogicException::class);
        $f->update(['value' => '{}']);
    }

    /** @param array<string, string> $bad @return array<string, mixed> */
    private function why(array $bad): array
    {
        try {
            \App\Support\Law\Facts\FactShape::read('share_capital', $bad);
        } catch (ValidationException $x) {
            return $x->errors();
        }

        return ['لم يُردّ' => $bad];
    }

    public function test_who_wrote_it_does_not_verify_it_and_its_source_must_be_open_to_the_verifier(): void
    {
        $doc = Document::create(['name' => 'عقد التأسيس', 'company_id' => $this->co->id]);
        $f = $this->write('shareholder', ['name' => 'سالم', 'percentage' => '100'], '2020-01-01', ['source' => 'files:' . $doc->id]);
        $bare = $this->write('director', ['name' => 'هند'], '2020-01-01');
        $second = $this->person(self::WRITE, null, ['matrix' => ['files' => ['v' => 1]]]);
        $this->refused('fact', fn () => FactBook::verify($this->u, $this->e, (string) $f->id));
        $this->refused('fact', fn () => FactBook::verify($second, $this->e, (string) $bare->id));                        // بلا مصدر
        $this->refused('fact', fn () => FactBook::verify($this->person(self::WRITE), $this->e, (string) $f->id));         // لا يفتح الوثائق
        FactBook::verify($second, $this->e, (string) $f->id);
        $this->assertSame(['verified', (string) $second->id], [$f->fresh()->provenance, $f->fresh()->verified_by]);
        // والمصدرُ من سجلّات شركاته وحدَها، وممّا يقرؤه كاتبُه
        $foreign = Document::create(['name' => 'ورقةُ غيرها', 'company_id' => $this->off->id]);
        $this->refused('source', fn () => $this->write('branch', ['label' => 'x', 'country' => 'KW'], '2020-01-01', ['source' => 'files:' . $foreign->id]));
        $this->refused('source', fn () => $this->write('branch', ['label' => 'x', 'country' => 'KW'], '2020-01-01', ['source' => 'users:' . $this->u->id]));
        // ومن لا يفتح المصدرَ يُقال له إن مصدراً حُجب، ولا يُسمّى
        $this->actingAs($this->person(self::WRITE))->get(route('law.entity', $this->e->id))->assertOk()->assertSee('سالم')->assertDontSee('عقد التأسيس');
        $this->actingAs($this->u)->get(route('law.entity', $this->e->id))->assertOk()->assertSee('عقد التأسيس');
    }

    public function test_he_has_none_is_a_dated_statement_that_does_not_stand_beside_its_opposite(): void
    {
        $none = $this->write('has_none', ['what' => 'branch'], '2022-01-01');
        // أوّلُ فرعٍ ينهي القولَ ليلةَ بدأ
        $b = $this->write('branch', ['label' => 'السالمية', 'country' => 'KW'], '2025-03-01');
        $this->assertSame('2025-02-28', $none->fresh()->to());
        $this->refused('value.what', fn () => $this->write('has_none', ['what' => 'branch'], '2026-01-01'));
        $this->refused('from', fn () => $this->write('branch', ['label' => 'المهبولة', 'country' => 'KW'], '2021-01-01'));
        // وسحبُ الفرع يعيد القولَ كما كان
        FactBook::withdraw($this->u, $this->e, (string) $b->id, 'لم يُفتح');
        $this->assertNull($none->fresh()->to());
        // والرخصةُ تُسأل من سجل الامتثال
        ComplianceItem::create(['title' => 'رخصة', 'kind' => 'ترخيص تجاري', 'company_id' => $this->co->id, 'due' => '2027-12-01']);
        $this->refused('value.what', fn () => $this->write('has_none', ['what' => 'licence'], '2027-01-01'));
    }

    public function test_company_facts_live_in_the_same_register_and_do_not_mix_with_the_entity(): void
    {
        $post = fn (array $in) => $this->actingAs($this->u)->post(route('law.fact.save', ['of' => 'company', 'id' => $this->co->id]), $in + ['do' => 'new']);
        $post(['key' => 'market', 'value' => ['country' => 'SA', 'stage' => 'planned'], 'from' => '2026-01-01'])->assertRedirect(route('law.company', $this->co->id) . '#market');
        $post(['key' => 'positioning', 'value' => ['aspect' => 'statement', 'text' => 'أسرعُ توصيلٍ في الكويت'], 'from' => '2024-01-01'])->assertSessionHasNoErrors();
        $post(['key' => 'positioning', 'value' => ['aspect' => 'price', 'text' => 'متوسّط'], 'from' => '2025-01-01'])->assertSessionHasNoErrors();
        $post(['key' => 'positioning', 'value' => ['aspect' => 'statement', 'text' => 'الأوسعُ تشكيلة'], 'from' => '2026-06-01'])->assertSessionHasNoErrors();
        $post(['key' => 'shareholder', 'value' => ['name' => 'x', 'percentage' => '1'], 'from' => '2026-06-01'])->assertNotFound();
        $page = fn (string $day) => $this->actingAs($this->u)->get(route('law.company', [$this->co->id, 'on' => $day]))->assertOk();
        // جانبان من التموضع قائمان معاً، والجملةُ نفسُها تتبدّل من يومها
        $page('2025-12-31')->assertSee('أسرعُ توصيلٍ في الكويت')->assertSee('متوسّط')->assertDontSee('الأوسعُ تشكيلة')->assertDontSee('السعودية');
        $page('')->assertSee('الأوسعُ تشكيلة')->assertSee('متوسّط')->assertDontSee('أسرعُ توصيلٍ في الكويت')->assertSee('السعودية');
        $this->assertSame(0, $this->e->facts()->count());
        $this->assertSame(0, FactBook::about($this->sister)->count());
        // حدودُ الشركة من الخاصّ
        $post(['key' => 'limit', 'value' => ['kind' => 'budget', 'text' => 'لا نقترض', 'amount' => '5000', 'currency' => 'KWD'], 'from' => '2026-01-01'])->assertSessionHasNoErrors();
        $this->actingAs($this->person())->get(route('law.company', $this->co->id))->assertOk()->assertSee('الأوسعُ تشكيلة')->assertDontSee('لا نقترض')->assertDontSee('حدّ');
        $this->expectException(\LogicException::class);
        LegalEntityFact::query()->create(['legal_entity_id' => $this->e->id, 'company_id' => $this->co->id, 'fact_key' => 'branch', 'value' => '{}', 'provenance' => 'asserted', 'effective_from' => '2026-01-01']);
    }

    public function test_a_proposal_is_neither_counted_nor_said(): void
    {
        $p = $this->fact($this->e, 'shareholder', ['name' => 'مقترحٌ من الذكاء', 'percentage' => '100'], '2020-01-01', null, 'proposed');
        $this->assertSame([], $this->said('2027-03-10', 'shareholder', 'name'));
        $this->actingAs($this->u)->get(route('law.entity', $this->e->id))->assertOk()->assertDontSee('مقترحٌ من الذكاء')->assertSee('اقترحه الذكاءُ من وثيقة');
        $this->refused('fact', fn () => FactBook::verify($this->u, $this->e, (string) $p->id));
        // يكتبها شخصٌ باسمه، فتُطوى
        $f = $this->write('shareholder', ['name' => 'سالم', 'percentage' => '100'], '2020-01-01', [], (string) $p->id);
        $this->assertSame([(string) $f->id, 'asserted', null], [$p->fresh()->superseded_by_id, $f->provenance, $p->fresh()->withdrawn_at]);
        $this->assertSame(['سالم'], $this->said('2027-03-10', 'shareholder', 'name'));
    }

    public function test_an_owner_that_is_an_entity_here_is_named_only_to_who_reaches_it(): void
    {
        $parent = $this->entity(['name_ar' => 'القابضة الأم', 'registration_no' => '7']);
        $this->refused('value.holder_entity_id', fn () => $this->write('shareholder', ['name' => 'القابضة', 'percentage' => '100', 'holder_entity_id' => (string) $parent->id], '2020-01-01'));
        $this->refused('value.holder_entity_id', fn () => $this->write('shareholder', ['name' => 'نفسه', 'percentage' => '100', 'holder_entity_id' => (string) $this->e->id], '2020-01-01'));
        FactBook::record($this->owner, $this->e, 'shareholder', ['name' => 'القابضة', 'percentage' => '100', 'holder_entity_id' => (string) $parent->id], ['from' => '2020-01-01']);
        $this->actingAs($this->u)->get(route('law.entity', $this->e->id))->assertOk()->assertDontSee('القابضة الأم')->assertDontSee((string) $parent->id);
        $this->actingAs($this->owner)->get(route('law.entity', $this->e->id))->assertOk()->assertSee('القابضة الأم');
    }

    public function test_every_form_opens_and_writes(): void
    {
        $value = ['shareholder' => ['name' => 'أ', 'percentage' => '1'], 'share_capital' => ['amount' => '5', 'currency' => 'KWD'], 'beneficial_owner' => ['name' => 'أ', 'control' => 'voting'], 'related_party' => ['name' => 'أ'], 'director' => ['name' => 'أ', 'term_ends_on' => '2030-01-01'],
            'adviser' => ['name' => 'أ', 'email' => 'a@b.co'], 'office' => ['role' => 'chair', 'name' => 'أ'], 'life_stage' => ['stage' => 'formed', 'number' => '9'], 'successor' => ['side' => 'to', 'how' => 'merger', 'name' => 'أ'], 'registered_address' => ['address' => 'أ', 'country' => 'KW'], 'branch' => ['label' => 'أ', 'country' => 'KW'], 'employee_count' => ['count' => '0012'], 'licensed_activity' => ['label' => 'أ', 'code' => '1'], 'actual_activity' => ['label' => 'أ'],
            'bank_account' => ['bank' => 'أ', 'currency' => 'USD', 'last_four' => '0012', 'state' => 'active'], 'fiscal_year' => ['month' => '4', 'day' => '1'], 'has_none' => ['what' => 'licence'], 'has_none_private' => ['what' => 'related_party', 'where' => 'قطر']];
        $this->assertSame(\App\Support\Law\Facts\FactKey::of('entity'), array_keys($value));
        $doc = 'files:' . \App\Models\Document::create(['name' => 'وثيقة', 'company_id' => $this->co->id])->id;
        foreach ($value as $k => $v) {
            $this->actingAs($this->u)->get(route('law.fact', ['of' => 'entity', 'id' => $this->e->id, 'key' => $k]))->assertOk();
            $this->actingAs($this->u)->post(route('law.fact.save', ['of' => 'entity', 'id' => $this->e->id]), ['do' => 'new', 'key' => $k, 'value' => $v, 'from' => '2026-01-01', 'note' => 'من السجل', 'source' => \App\Support\Law\Facts\FactKey::KEYS[$k]['must'] ?? false ? $doc : ''])->assertSessionHasNoErrors()->assertRedirect();
            $f = $this->e->facts()->where('fact_key', $k)->sole();
            foreach (['change', 'correct', 'end', 'withdraw', 'verify'] as $do) $this->actingAs($this->u)->get(route('law.fact', ['of' => 'entity', 'id' => $this->e->id, 'fact' => $f->id, 'do' => $do]))->assertOk();
        }
        $page = $this->actingAs($this->u)->get(route('law.entity', $this->e->id))->assertOk();
        foreach (['تبدأ 1 أبريل', '5 د.ك', 'ليس له رخصة سارية', '0012', 'من السجل'] as $x) $page->assertSee($x);
        // وتصحيحٌ من الشاشة يملأ ما كان مكتوباً
        $d = $this->e->facts()->where('fact_key', 'director')->sole();
        $this->actingAs($this->u)->get(route('law.fact', ['of' => 'entity', 'id' => $this->e->id, 'fact' => $d->id, 'do' => 'correct']))->assertOk()->assertSee('value="2030-01-01"', false)->assertSee('value="2026-01-01"', false);
        $this->actingAs($this->u)->post(route('law.fact.save', ['of' => 'entity', 'id' => $this->e->id]), ['do' => 'correct', 'key' => 'director', 'fact' => $d->id, 'value' => ['name' => 'أ', 'term_ends_on' => '2031-01-01'], 'from' => '2026-01-01', 'reason' => 'الولايةُ خمسُ سنوات'])->assertSessionHasNoErrors();
        $this->actingAs($this->u)->get(route('law.entity', [$this->e->id, 'tab' => 'log']))->assertOk()->assertSee('صُحِّحت')->assertSee('الولايةُ خمسُ سنوات');
        // صفٌّ صُحِّح لا يُفتح للكتابة
        $this->actingAs($this->u)->get(route('law.fact', ['of' => 'entity', 'id' => $this->e->id, 'fact' => $d->id]))->assertNotFound();
    }
}
