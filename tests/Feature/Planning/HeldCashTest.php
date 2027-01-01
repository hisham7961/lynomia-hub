<?php

namespace Tests\Feature\Planning;

use App\Models\CashHold;
use App\Models\User;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Cash;
use App\Support\Metrics\Planning\CashAhead;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;

/** نقدٌ محجوزٌ لا يُعدّ متاحاً: لا في الدفاتر ولا في النقد القادم */
class HeldCashTest extends PlanningCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->chart();
        $this->entry('2025-01-01', [[1, '1000', '0'], [8, '0', '1000']]);
    }

    private function keeper(array $banks = ['v' => 1, 'e' => 1, 'fieldsec' => 1]): User
    {
        return $this->planner(matrix: ['banks' => $banks] + self::fullMatrix());
    }

    private function form(array $x = []): array
    {
        return $x + ['company' => (string) $this->co->id, 'amount' => '400', 'reason' => 'guarantee', 'note' => 'ضمان مناقصة، بنك الخليج', 'from' => '2026-09-01', 'until' => '2026-10-07'];
    }

    public function test_المحجوز_لا_يعد_متاحا_ورصيد_الدفتر_كما_هو(): void
    {
        $u = $this->keeper();
        $was = CashAhead::for($u, $this->co->id)->run();
        $this->assertSame('1000.000', $was['weeks'][0]['recorded']);
        $this->assertNotContains('held', array_column($was['basis'], 'key'));

        $this->actingAs($u)->post(route('companybooks.hold'), $this->form())->assertSessionHasNoErrors();
        $c = Cash::at(Books::for($u, $this->co->id), '2026-09-09');
        $this->assertSame(['1000.000', '400.000', '600.000'], [$c['total'], $c['held'], $c['available']]);

        // الأسابيع: 1 حتى 16 سبتمبر … 4 حتى 7 أكتوبر، ويعود يومَ 8 أوّلَ الخامس
        $r = CashAhead::for($u, $this->co->id)->run();
        $this->assertSame('1000.000', $r['opening']);
        $this->assertSame(['600.000', '600.000', '600.000', '600.000', '1000.000'], array_slice(array_column($r['weeks'], 'recorded'), 0, 5));
        $this->assertSame(['-400.000', '400.000'], [$r['weeks'][0]['parts']['held'], $r['weeks'][4]['parts']['held']]);
        $this->assertStringContainsString('محجوزٌ لا يُصرف', implode(' ', $r['notes']));
        $this->get(route('companybooks.index', ['company' => $this->co->id]))->assertOk()->assertSee('والمتاح')->assertSee('ضمان مناقصة');
        $this->get(route('companyoutlook.index', ['company' => $this->co->id]))->assertOk()->assertSee('نقد محجوز');
    }

    public function test_حجز_قادم_لا_ينقص_المتاح_اليوم(): void
    {
        $u = $this->keeper();
        $this->actingAs($u)->post(route('companybooks.hold'), $this->form(['from' => '2026-09-20', 'until' => '']))->assertSessionHasNoErrors();
        $this->assertNull(Cash::at(Books::for($u, $this->co->id), '2026-09-09')['held']);
        $r = CashAhead::for($u, $this->co->id)->run();
        $this->assertSame(['1000.000', '600.000', '600.000'], array_slice(array_column($r['weeks'], 'recorded'), 0, 3));
        $this->assertSame('600.000', $r['recorded']['end'], 'حجزٌ بلا نهايةٍ لا يعود');
    }

    public function test_ينتهي_بيد_من_يحرر_البنوك_ويبقى_مكتوبا(): void
    {
        $u = $this->keeper();
        $this->actingAs($u)->post(route('companybooks.hold'), $this->form())->assertSessionHasNoErrors();
        $this->post(route('companybooks.hold'), $this->form())->assertSessionHasErrors('amount');
        $h = CashHold::query()->sole();
        $this->post(route('companybooks.hold'), ['company' => $this->co->id, 'end' => $h->id])->assertSessionHasNoErrors();
        $this->assertNotNull($h->fresh()->ended_at);
        $this->assertNull(Cash::at(Books::for($u, $this->co->id), '2026-09-09')['held']);
        $this->post(route('companybooks.hold'), ['company' => $this->co->id, 'end' => $h->id])->assertSessionHasErrors('amount');
        $this->assertSame(1, CashHold::query()->count());
    }

    public function test_من_لا_يحرر_البنوك_يقرأ_ولا_يكتب_ومن_حُجب_عنه_الرصيد_لا_يرى(): void
    {
        $this->actingAs($this->keeper())->post(route('companybooks.hold'), $this->form())->assertSessionHasNoErrors();
        $h = CashHold::query()->sole();

        $reader = $this->planner();
        $this->actingAs($reader)->get(route('companybooks.index', ['company' => $this->co->id]))->assertOk()->assertSee('ضمان مناقصة')->assertDontSee('احجز المبلغ');
        $this->post(route('companybooks.hold'), $this->form(['amount' => '5']))->assertForbidden();
        $this->post(route('companybooks.hold'), ['company' => $this->co->id, 'end' => $h->id])->assertForbidden();

        $blind = $this->planner(matrix: ['banks' => ['v' => 1, 'e' => 1]] + self::fullMatrix());
        $this->actingAs($blind)->get(route('companybooks.index', ['company' => $this->co->id]))->assertOk()->assertDontSee('ضمان مناقصة');
        $this->post(route('companybooks.hold'), $this->form(['amount' => '5']))->assertForbidden();
        $this->assertSame(1, CashHold::query()->count());
    }

    public function test_شركة_أخرى_لا_تُحجز_ولا_يُنهى_حجزها(): void
    {
        $other = $this->company('شركة باء');
        CompanyFeatures::set($this->owner, MirrorScope::AREAS['books']['feature'], $other->id, true, 'تجربة');
        $h = CashHold::create(['company_id' => $other->id, 'amount' => '9', 'currency' => 'KWD', 'reason' => 'tax', 'note' => 'س', 'from_day' => '2026-09-01']);
        $this->actingAs($this->keeper())->post(route('companybooks.hold'), $this->form(['company' => $other->id]))->assertNotFound();
        $this->post(route('companybooks.hold'), ['company' => $other->id, 'end' => $h->id])->assertNotFound();
        $this->post(route('companybooks.hold'), ['company' => $this->co->id, 'end' => $h->id])->assertNotFound();
        $this->assertNull($h->fresh()->ended_at);
        $this->assertNull(Cash::at(Books::for($this->owner, $this->co->id), '2026-09-09')['held']);
    }

    public function test_مدخلات_غير_صالحة_تُقال_ولا_تُكتب(): void
    {
        $this->actingAs($this->keeper());
        foreach ([['amount' => '0'], ['amount' => '1.0005'], ['amount' => ['1']], ['reason' => 'x'], ['note' => ''], ['until' => '2026-08-01'], ['from' => 'x']] as $bad) {
            $this->post(route('companybooks.hold'), $this->form($bad))->assertSessionHasErrors();
            $this->get(route('companybooks.index', ['company' => $this->co->id]))->assertOk();
        }
        $this->assertSame(0, CashHold::query()->count());
    }

    /** ما كان محجوزاً في يومٍ مضى يبقى كذلك بعد أن يُنهى الحجز */
    public function test_انهاء_الحجز_لا_يبدل_ما_مضى(): void
    {
        $h = CashHold::create(['company_id' => $this->co->id, 'amount' => '400', 'currency' => 'KWD', 'reason' => 'tax', 'note' => 'س', 'from_day' => '2026-08-01']);
        $h->forceFill(['created_at' => '2026-08-01 09:00:00', 'ended_at' => now()])->save();
        $at = fn (string $day) => Cash::at(Books::for($this->owner, $this->co->id), $day);
        $was = $at('2026-08-15');
        $this->assertSame(['400.000', '600.000', now()->toDateString()], [$was['held'], $was['available'], $was['holds'][0]['ended']]);
        $this->actingAs($this->owner)->get(route('companybooks.index', ['company' => $this->co->id]))->assertOk()->assertSee('أُنهي في');
        $this->assertStringNotContainsString('محجوزٌ لا يُصرف', implode(' ', CashAhead::for($this->owner, $this->co->id)->run()['notes']));
    }

    public function test_حجز_انتهى_مع_اخر_يوم_مستورد_لا_يُقال_انه_باق(): void
    {
        CashHold::create(['company_id' => $this->co->id, 'amount' => '400', 'currency' => 'KWD', 'reason' => 'tax', 'note' => 'س', 'from_day' => '2026-08-01', 'until_day' => '2026-09-09']);
        $r = CashAhead::for($this->owner, $this->co->id)->run();
        $this->assertSame('1000.000', $r['weeks'][0]['recorded']);
        $this->assertStringNotContainsString('محجوزٌ لا يُصرف', implode(' ', $r['notes']));
    }

    public function test_من_له_البنوك_في_شركة_بمنحة_يحجز_فيها_وحدها(): void
    {
        $far = (string) \App\Models\Company::create(['name_ar' => 'أخرى'])->id;
        $u = $this->keeper(['v' => 1, 'fieldsec' => 1]);
        $this->actingAs($u)->post(route('companybooks.hold'), $this->form())->assertForbidden();
        \App\Models\UserCompanyPermission::create(['user_id' => $u->id, 'company_id' => $this->co->id, 'module' => 'banks', 'ops' => ['e'], 'starts_at' => now(), 'reason' => 'أمين نقدها', 'granted_by' => $this->owner->id]);
        $this->app->forgetInstance(\App\Support\Access\CompanyAuthority::class);
        $this->post(route('companybooks.hold'), $this->form())->assertSessionHasNoErrors()->assertRedirect();
        $this->get(route('companybooks.index', ['company' => $this->co->id]))->assertOk()->assertSee('احجز المبلغ');
        $this->assertFalse(\App\Support\Metrics\Books\HeldCash::mayWrite($u->fresh(), $far));
        $this->assertSame(1, CashHold::query()->count());
    }
}
