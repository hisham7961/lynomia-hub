<?php

namespace Tests\Feature\Group;

use App\Models\EntityTax;
use App\Models\EntityTaxRecord;
use App\Models\LegalEntityGrant;
use App\Models\User;
use App\Support\Law\EntityScope;
use App\Support\Law\Tax\Claim;
use App\Support\Law\Tax\TaxDesk;
use App\Support\Law\Tax\TaxPage;
use App\Support\Law\Tax\TaxStanding;
use App\Support\Platform\CompanyFeatures;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** E-069: ما كُتب عن الضرائب بجانب الدفاتر. ولا تُحسب ضريبةٌ ولا تُذكر نسبة */
class EntityTaxTest extends TestCase
{
    use ConsolidationFixture;

    private User $u;

    private EntityTax $tax;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBooks();
        foreach ([$this->head, $this->sub] as $c) foreach ([EntityScope::FEATURE, TaxDesk::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, (string) $c->id, true, 'تجربة');
        $this->account(8, '2300', 'ضريبةٌ مستحقّة', 'liability_current', $this->by);
        $this->u = $this->member();
        $this->tax = TaxDesk::open($this->u, $this->entity['sub'], ['name' => 'ضريبةُ الدخل', 'authority' => 'إدارةُ الضريبة', 'currency' => 'KWD', 'accounts' => [$this->by->id . ':8']], array_keys(TaxPage::accounts($this->u, $this->entity['sub'])));
    }

    /** @param array<string, mixed> $with */
    private function said(string $kind, ?string $amount, string $on, string $from = '2026-01-01', string $to = '2026-03-31', array $with = []): void
    {
        TaxDesk::record($this->u, $this->entity['sub'], (string) $this->tax->id, $with + ['kind' => $kind, 'from' => $from, 'to' => $to, 'on' => $on, 'amount' => $amount, 'source' => 'إيصال'], [(string) $this->sub->id]);
    }

    /** @return array<string, mixed> */
    private function page(string $month = '2026-06'): array
    {
        return TaxPage::of($this->u, $this->entity['sub'], $month)['rows'][0];
    }

    private static function plain(?BigDecimal $v): ?string
    {
        return $v === null ? null : (string) $v->toScale(3);
    }

    public function test_what_is_left_is_known_only_when_what_is_due_was_written(): void
    {
        $this->said('paid', '40', '2026-04-20');
        [$p] = $this->page()['periods'];
        $this->assertSame([null, '40.000', null], [self::plain($p['due']), self::plain($p['paid']), self::plain($p['left'])]);
        $this->assertSame('note', $p['says'][0][0]);
        $l = $this->page()['ledger'];
        $this->assertSame([null, null], [$l['records'], $l['gap']]);
        $this->assertStringContainsString('2026-01-01', $l['why'][0]);

        $this->said('due', '100', '2026-07-14');
        $this->assertContains(['bad', 'فات موعدُه في 2026-07-14'], $this->page()['periods'][0]['says']);   // اليومُ ١٥ يوليو
        $this->said('filed', '90', '2026-04-15');
        $this->assertContains(['bad', 'مبلغُ الإقرار غيرُ المستحقّ'], $this->page()['periods'][0]['says']);
        $this->said('paid', '60', '2026-07-10');
        $this->assertContains(['ok', 'سُدِّد'], $this->page()['periods'][0]['says']);
        $this->said('paid', '0.001', '2026-07-10');
        $this->assertContains(['bad', 'دُفع أكثرُ من المستحقّ'], $this->page()['periods'][0]['says']);
    }

    public function test_the_books_stand_beside_the_records_with_their_sign_and_difference(): void
    {
        $this->entry('2026-03-31', [[5, '130', '0'], [8, '0', '130']], [], $this->by);   // خُصّص
        $this->entry('2026-04-20', [[8, '40', '0'], [1, '0', '40']], [], $this->by);     // دُفع
        $this->entry('2026-07-01', [[8, '9', '0'], [1, '0', '9']], [], $this->by);       // بعد آخر الشهر
        $this->said('provisioned', '130', '2026-03-31');
        $this->said('paid', '40', '2026-04-20');
        $l = $this->page()['ledger'];
        $this->assertSame(['90.000', '90.000', '0.000', []], [self::plain($l['ledger']), self::plain($l['records']), self::plain($l['gap']), $l['why']]);
        // المستحقُّ يحلّ محلَّ المخصَّص، والدفترُ لم يلحق
        $this->said('due', '100', '2026-07-31');
        $l = $this->page()['ledger'];
        $this->assertSame(['60.000', '30.000'], [self::plain($l['records']), self::plain($l['gap'])]);
        // وآخرُ مارس قبل الدفع، وآخرُ فبراير قبل نهاية الفترة
        $this->assertSame(['130.000', '100.000'], [self::plain($this->page('2026-03')['ledger']['ledger']), self::plain($this->page('2026-03')['ledger']['records'])]);
        $this->assertSame(['0.000', '0.000'], [self::plain($this->page('2026-02')['ledger']['ledger']), self::plain($this->page('2026-02')['ledger']['records'])]);
        $this->actingAs($this->u)->get('/entity-taxes?entity=' . $this->entity['sub']->id . '&month=2026-06')->assertOk()->assertSee('الفرقُ بين الدفاتر')->assertSee('30.000');
    }

    public function test_the_year_turns_between_two_periods(): void
    {
        $this->travelTo('2027-02-10 09:00');
        $this->said('due', '70', '2027-04-30', '2026-01-01', '2026-12-31');
        $this->said('due', '11', '2027-04-30', '2027-01-01', '2027-01-31');
        $at = fn (string $d) => self::plain(TaxStanding::expected(array_map(Claim::of(...), EntityTaxRecord::query()->orderBy('id')->get()->all()), $d)['amount']);
        $this->assertSame(['0.000', '70.000', '70.000', '81.000'], [$at('2026-12-30'), $at('2026-12-31'), $at('2027-01-30'), $at('2027-01-31')]);
    }

    /** الوصلةُ للقواعد: أقوالٌ لا صفَّ وراءها تُحكم كما يُحكم ما كُتب */
    public function test_the_standing_takes_claims_from_anywhere(): void
    {
        [$p] = TaxStanding::of([new Claim(Claim::DUE, '2026-01-01', '2026-03-31', '2026-08-01', BigDecimal::of('5'), 'قاعدةٌ معتمدة')], '2026-07-15');
        $this->assertSame('5.000', self::plain($p['left']));
        $this->expectException(\InvalidArgumentException::class);
        new Claim(Claim::DUE, '2026-01-01', '2026-03-31', '2026-08-01', null, 'بلا مبلغ');
    }

    public function test_two_periods_do_not_overlap_and_one_is_not_said_twice(): void
    {
        $this->said('due', '100', '2026-07-31');
        $try = function (callable $do): array {
            try {
                $do();
            } catch (ValidationException $e) {
                return array_keys($e->errors());
            }

            return [];
        };
        $this->assertSame(['kind'], $try(fn () => $this->said('due', '101', '2026-07-31')));
        $this->assertSame(['from'], $try(fn () => $this->said('paid', '5', '2026-04-01', '2026-03-01', '2026-03-31')));
        $this->assertSame(['on'], $try(fn () => $this->said('paid', '5', '2026-07-16')));
        $this->assertSame(['amount'], $try(fn () => $this->said('paid', '0', '2026-07-01')));
        $this->assertSame(['amount'], $try(fn () => $this->said('provisioned', '', '2026-07-01')));
        $this->assertSame(['accounts'], $try(fn () => TaxDesk::accounts($this->u, $this->entity['sub'], (string) $this->tax->id, ['accounts' => [$this->by->id . ':1']], array_keys(TaxPage::accounts($this->u, $this->entity['sub'])))));   // البنك
        $r = EntityTaxRecord::query()->firstOrFail();
        TaxDesk::withdraw($this->u, $this->entity['sub'], (string) $this->tax->id, (string) $r->id, 'رقمٌ خطأ');
        $this->assertSame([], $try(fn () => $this->said('due', '101', '2026-07-31')));
        $this->expectException(\LogicException::class);
        $r->fresh()->update(['amount' => '1']);
    }

    public function test_who_does_not_reach_the_entity_or_see_tax_reads_nothing(): void
    {
        $this->said('due', '654321', '2026-07-31');
        $at = '/entity-taxes?entity=' . $this->entity['sub']->id;
        $see = fn (User $u) => $this->actingAs($u)->get($at);
        $see($this->u)->assertOk()->assertSee('654,321.000');
        $other = $this->member([$this->head]);
        $see($other)->assertNotFound();
        $this->actingAs($other)->get('/entity-taxes')->assertOk()->assertDontSee('654,321')->assertDontSee('المصنع');
        $this->actingAs($other)->post('/entity-taxes/' . $this->entity['sub']->id, ['do' => 'open'])->assertNotFound();
        $see($this->member(null, ['fin' => []]))->assertForbidden();
        $see($this->member(null, [], ['field_rules' => ['fin' => ['tax' => 'hide']]]))->assertForbidden();
        $see($this->member(null, ['companies' => ['v' => 1]]))->assertForbidden();
        // منحةٌ على الملفّ لا تفتح الضرائب
        $g = $this->member([$this->head]);
        LegalEntityGrant::query()->create(['legal_entity_id' => $this->entity['sub']->id, 'user_id' => $g->id, 'areas' => ['private', 'write'], 'purpose' => 'مراجعة', 'granted_by' => $this->owner->id, 'starts_on' => '2026-01-01']);
        $see($g)->assertNotFound();
        // يقرأ ولا يكتب
        $this->actingAs($this->member(null, ['companies' => ['v' => 1, 'lawView' => 1]]))->post('/entity-taxes/' . $this->entity['sub']->id, ['do' => 'close', 'tax' => $this->tax->id])->assertForbidden();
        // يرى الضريبةَ ولا يقرأ الدفاتر
        $see($this->member(null, ['entries' => [], 'accounts2' => []]))->assertOk()->assertSee('654,321.000')->assertDontSee('الفرقُ بين الدفاتر');
        CompanyFeatures::set($this->owner, TaxDesk::FEATURE, (string) $this->sub->id, false, 'تجربة');
        $see($this->u)->assertNotFound();
        $see($this->owner)->assertNotFound();
    }

    public function test_before_its_migration_the_door_is_shut_and_nothing_points_to_it(): void
    {
        $offered = fn () => \App\Support\Platform\InformationArchitecture::make()->guard('entity_taxes', $this->owner->fresh());
        $this->assertTrue($offered());
        foreach (['entity_tax_records', 'entity_taxes'] as $t) \Illuminate\Support\Facades\Schema::drop($t);
        \App\Support\Platform\SchemaCache::flush();
        $this->assertFalse($offered());
        $this->actingAs($this->owner)->get('/entity-taxes')->assertNotFound();
    }
}
