<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\Company;
use App\Models\FinDocument;
use App\Models\KeyResult;
use App\Support\Finance\Currency;
use App\Support\Finance\FinPayment;
use App\Support\Finance\MonthToDate;
use App\Support\Insights\Compliance;
use App\Support\Workforce\PayrollMonth;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** أرقامُ الأعمال: عيوبٌ كانت تطبع رقماً خاطئاً على شاشة قرار (دمج Premier، الدفعة 05) */
class BusinessFiguresTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Currency::flush();
        $this->seedCore();
    }

    protected function tearDown(): void
    {
        Currency::flush();
        parent::tearDown();
    }

    /* ── شهرُ المسيّر ── */

    public static function months(): array
    {
        return [
            'آب داخل «حساب»'        => ['حساب أيلول 2026', '2026-09-01'],
            'آب داخل «احتساب»'      => ['احتساب رواتب تشرين الثاني 2025', '2025-11-01'],
            'mar داخل كلمة'         => ['summary October 2026', '2026-10-01'],
            'may داخل كلمة'         => ['Mayada 2026', null],
            'باب ليس آب'            => ['باب الرواتب 2026', null],
            'اب وحدها'              => ['رواتب اب 2026', '2026-08-01'],
            'سابقةٌ ملتصقة'         => ['رواتب لأغسطس 2026', '2026-08-01'],
            'ملتصقٌ بالسنة'         => ['أغسطس2026', '2026-08-01'],
            'إبريل بهمزةٍ تحت الألف' => ['إبريل 2026', '2026-04-01'],
        ];
    }

    #[DataProvider('months')]
    public function test_a_month_name_is_read_as_a_word_and_not_inside_another(string $raw, ?string $key): void
    {
        $this->assertSame($key, PayrollMonth::key($raw));
    }

    /** مفتاحٌ خُزّن بالقراءة الخاطئة كان يحجز آب عن مسيّره الصحيح */
    public function test_the_payroll_command_puts_a_wrongly_read_month_right(): void
    {
        $co = Company::create(['name_ar' => 'شركة']);
        $id = (string) Str::uuid();
        DB::table('payroll_runs')->insert(['id' => $id, 'name' => 'أيلول', 'month' => 'حساب أيلول 2026',
            'month_key' => '2026-08-01', 'company_id' => $co->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('hub:payroll-months')->assertSuccessful();

        $row = DB::table('payroll_runs')->where('id', $id)->first();
        $this->assertSame('2026-09-01', substr((string) $row->month_key, 0, 10));
        $this->assertSame('حساب أيلول 2026', $row->month);
    }

    /* ── النتيجةُ الرئيسية بلا بداية ── */

    public static function keyResults(): array
    {
        return [
            'نازلٌ بلا بداية'            => [null, 5, 20, null, null],
            'صفرُ حوادث وعندنا خمس'       => [null, 0, 5, null, null],
            'فوق الهدف بلا بداية وأُغلقت' => [null, 100, 120, 'مكتملة', 100],
            'بدايةٌ مسجَّلة صفراً'         => [0, 100, 120, null, 100],
            'نازلٌ ببداية'               => [40, 5, 20, null, 57],
            'صاعدٌ بلا بداية'             => [null, 100, 40, null, 40],
            'بلغ الهدفَ تماماً'           => [null, 0, 0, null, 100],
        ];
    }

    #[DataProvider('keyResults')]
    public function test_a_key_result_without_a_start_is_not_called_done(?int $start, int $target, int $now, ?string $status, ?int $pct): void
    {
        $kr = new KeyResult(['start_value' => $start, 'target_value' => $target, 'current_value' => $now, 'status' => $status]);

        $this->assertSame($pct, $kr->pct());
    }

    /* ── الامتثال ── */

    public function test_every_company_is_asked_for_its_licences_and_not_the_first_fifty(): void
    {
        $this->actingAs($this->owner);
        for ($i = 1; $i <= 60; $i++) Company::create(['name_ar' => sprintf('شركة %02d', $i), 'status' => 'نشطة']);

        $names = array_column(Compliance::missing(), 'company');

        $this->assertCount(60, $names);
        $this->assertSame('شركة 01', $names[0]);
        $this->assertContains('شركة 60', $names);
    }

    public function test_the_radar_leaves_out_nothing_that_is_due(): void
    {
        $this->actingAs($this->owner);
        $rows = [];
        for ($i = 0; $i < 130; $i++) {
            $rows[] = ['id' => (string) Str::uuid(), 'title' => "بند {$i}", 'due' => now()->subDays(3)->toDateString(),
                'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('compliance_items')->insert($rows);

        $this->assertCount(130, Compliance::radar());
    }

    /* ── ما علينا ليس لنا ── */

    public function test_what_we_owe_a_supplier_is_never_told_as_owed_to_us(): void
    {
        $this->actingAs($this->owner);
        $this->doc(['doc_no' => 'SUP-77', 'kind' => 'فاتورة مشتريات', 'partner' => 'مورّد القرطاسية', 'total' => 900,
            'state' => 'متأخرة', 'due' => now()->subDays(20)->toDateString()]);
        $this->doc(['doc_no' => 'SAL-11', 'total' => 100, 'state' => 'مرسلة', 'due' => now()->addDays(20)->toDateString()]);

        $this->assertStringContainsString('0/1 مستحق متأخر', hub_health(true)['المالية']['note']);

        foreach (['ceo' => ['unpaidTop', 'no'], 'reports.finance' => ['unpaid', 'doc_no']] as $route => [$list, $no]) {
            $shown = $this->get(route($route))->assertOk()->viewData($list)->pluck($no)->all();
            $this->assertSame(['SAL-11'], $shown, $route);
        }
    }

    /* ── العملة ── */

    public function test_one_dinar_under_two_names_is_one_currency(): void
    {
        $this->assertTrue(Currency::same('د.ك', 'KWD'));
        $this->assertFalse(Currency::same('ريال', 'SAR'), '«ريال» لا يقول أيَّ ريالٍ هو');
        $this->assertSame(1.0, Currency::rate('KWD', 'د.ك'));

        $sum = hub_money_sum([['amount' => 10, 'currency' => 'KWD'], ['amount' => 5, 'currency' => 'د.ك'], ['amount' => 1, 'currency' => null]]);
        $this->assertSame([16.0, 'د.ك', false, []], [$sum['total'], $sum['cur'], $sum['mixed'], $sum['missing']]);
        $this->assertFalse(hub_cur_label(['KWD', 'د.ك'])['mixed']);

        // سعرٌ سُجّل بكتابةٍ يُصرَف به الأخرى
        $this->rate('دولار', 'KWD', 0.3);
        $this->assertSame(0.3, Currency::rate('دولار', 'د.ك'));
    }

    public function test_a_payment_in_dinars_goes_to_a_dinar_account_however_it_is_written(): void
    {
        $this->actingAs($this->owner);
        $bank = BankAccount::create(['name' => 'الحساب', 'currency' => 'د.ك', 'balance' => 0]);
        $doc = $this->doc(['total' => 10, 'currency' => 'KWD', 'state' => 'مرسلة']);

        FinPayment::pay($this->owner, $doc, ['amount' => 10, 'bankId' => $bank->id]);

        $this->assertSame(10.0, (float) $bank->fresh()->balance);
        $this->assertSame('KWD', $doc->fresh()->currency, 'المخزَّنُ لا يُعاد كتابته');
    }

    public function test_the_ceo_and_the_report_tell_the_same_month_in_the_same_currency(): void
    {
        $this->actingAs($this->owner);
        $this->rate('دولار', 'د.ك', 0.3, now()->subYear()->toDateString());
        // دخلٌ كلُّه دولار ومصروفٌ كلُّه دينار: 1000 × 0.3 − 100 = 200، والخامُ كان 900
        $this->doc(['total' => 1000, 'currency' => 'دولار', 'date' => now()->toDateString()]);
        $this->doc(['kind' => 'مصروف', 'total' => 100, 'currency' => 'د.ك', 'date' => now()->toDateString()]);

        $ceo = $this->get(route('ceo'))->assertOk()->assertSee('محوَّل:');
        $this->assertSame(200.0, $ceo->viewData('kpi')['netM']);

        $cards = $this->get(route('reports.finance'))->assertOk()->viewData('cards');
        $this->assertSame([300.0, 100.0], [$cards['inc'], $cards['exp']]);
    }

    public function test_without_a_rate_the_ceo_figures_say_that_they_are_mixed(): void
    {
        $this->actingAs($this->owner);
        $this->doc(['total' => 1000, 'currency' => 'دولار', 'date' => now()->toDateString()]);
        $this->doc(['total' => 100, 'currency' => 'د.ك', 'date' => now()->toDateString()]);

        $this->get(route('ceo'))->assertOk()->assertSee('قد تختلط العملات')
            ->assertViewHas('kpi', fn ($k) => $k['netM'] === 1100.0);
    }

    /* ── شهرٌ لم يكتمل ── */

    public function test_the_days_of_this_month_are_set_beside_the_same_days_of_the_last(): void
    {
        $this->assertSame(['2026-02-01', '2026-02-28 23:59:59'], MonthToDate::range(1, Carbon::parse('2026-03-31')));
        $this->assertSame(['2025-12-01', '2025-12-05 23:59:59'], MonthToDate::range(1, Carbon::parse('2026-01-05')));

        $this->travelTo('2026-05-10 09:00:00');
        $this->actingAs($this->owner);
        $this->doc(['total' => 100, 'date' => '2026-04-10']);
        $this->doc(['total' => 900, 'date' => '2026-04-25']);   // بعد يومنا من الشهر السابق
        $this->doc(['total' => 150, 'date' => '2026-05-10']);

        $trend = $this->get(route('ceo'))->assertOk()->viewData('trend');
        $this->assertSame([150.0, 100.0, 50], [$trend['now'], $trend['prev'], $trend['pct']]);
        $this->assertStringContainsString('الأيام نفسها', $trend['verdict']);
        $this->assertSame(50, $this->get(route('performance'))->assertOk()->viewData('company')['growth']);

        // والرسمُ يبقى بالأشهر كاملةً
        $this->assertSame(1000.0, $this->get(route('ceo'))->viewData('months')[4]['i']);
    }

    /* ── الفلوس ── */

    public function test_the_audit_and_the_screen_keep_the_fils(): void
    {
        $this->actingAs($this->owner);
        $doc = $this->doc(['doc_no' => 'F-1', 'total' => 12.345, 'state' => 'مرسلة', 'currency' => 'د.ك']);

        $this->get(route('m.show', ['fin', $doc->id]))->assertOk()->assertSee('12.345')->assertDontSee('12.35');

        FinPayment::pay($this->owner, $doc, ['amount' => 7.125]);
        FinPayment::reverse($this->owner, $doc, ['amount' => 1.005, 'reason' => 'خطأ']);

        foreach (['دفعة' => '7.125', 'عكس دفعة' => '1.005'] as $action => $amount) {
            $this->assertStringContainsString($amount, (string) DB::table('audits')->where('action', $action)
                ->where('record_id', $doc->id)->orderByDesc('id')->value('name'));
        }
    }

    public function test_an_amount_is_written_in_the_decimals_of_its_currency(): void
    {
        $this->assertSame(['1,234.500', '1,234.500', '1,234.50', '1,234.500'], [Currency::format(1234.5, 'د.ك'),
            Currency::format(1234.5, 'KWD'), Currency::format(1234.5, 'دولار'), Currency::format('1234.5', null)]);
    }

    private function doc(array $with): FinDocument
    {
        return FinDocument::create($with + ['doc_no' => 'D-' . Str::random(6), 'kind' => 'فاتورة مبيعات', 'total' => 100,
            'state' => 'معتمدة', 'date' => now()->toDateString()]);
    }

    private function rate(string $from, string $to, float $rate, ?string $asOf = null): void
    {
        DB::table('currency_rates')->insert(['id' => (string) Str::uuid(), 'from_cur' => $from, 'to_cur' => $to, 'rate' => $rate,
            'as_of' => $asOf ?? now()->subYear()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        Currency::flush();
    }
}
