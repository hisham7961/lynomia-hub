<?php

namespace Tests\Feature\Review3;

use App\Models\Budget;
use App\Models\Company;
use App\Models\FinDocument;
use App\Models\Role;
use App\Models\User;
use App\Support\Finance\Currency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** المراجعة المستقلّة لـv2.635.3 — فعليُّ الميزانية بعملتها: الأرقامُ محسوبةٌ باليد، والتنبيهُ لا يصمت */
class MoneyBudgetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Currency::flush();
    }

    protected function tearDown(): void
    {
        Currency::flush();
        parent::tearDown();
    }

    private function expense(float $total, ?string $currency, string $date, array $extra = []): void
    {
        FinDocument::create($extra + ['doc_no' => 'MB-' . strtoupper(substr(uniqid(), -7)), 'kind' => 'مصروف', 'date' => $date,
            'total' => $total, 'state' => 'مدفوعة', 'cat' => 'تطوير', 'currency' => $currency]);
    }

    private function budget(array $extra = []): Budget
    {
        return Budget::create($extra + ['name' => 'ميزانية التطوير', 'scope' => 'شركة', 'cat' => 'تطوير', 'amount' => 1000,
            'currency' => 'د.ك', 'alert_pct' => 80, 'status' => 'نشطة']);
    }

    private function rate(string $from, string $to, float $rate, string $asOf): void
    {
        DB::table('currency_rates')->insert(['id' => (string) Str::uuid(), 'from_cur' => $from, 'to_cur' => $to, 'rate' => $rate,
            'as_of' => $asOf, 'source' => 'اختبار', 'created_at' => now(), 'updated_at' => now()]);
        Currency::flush();
    }

    private function alerts(): array
    {
        return DB::table('notifications_hub')->where('kind', 'like', 'budget:%')->orderBy('id')->pluck('text')->all();
    }

    /**
     * ميزانيةُ ألفِ دينار، صُرف عليها خمسةُ آلافِ دولار (نحو ١٥٣٪) ولا سعرَ مسجَّل. في v2.635.2 كان يصل تنبيه،
     * والآن: لا تنبيه، والبطاقةُ خضراءُ «٠٪ · لم يُبلغ بعد».
     */
    public function test_مصروفٌ_بعملةٍ_بلا_سعرٍ_يفوق_الميزانيةَ_ولا_يمرّ_بصمت(): void
    {
        $this->seedCore();
        $b = $this->budget();
        $this->expense(5000, 'دولار', now()->toDateString());
        $this->artisan('hub:automation')->assertExitCode(0);
        $html = (string) $this->actingAs($this->owner)->get('/m/budgets/' . $b->id)->assertOk()->getContent();

        $said = [];
        if ($this->alerts() === []) $said[] = 'لا إشعارَ وصل أحداً';
        if (str_contains($html, 'wq-tank ok')) $said[] = 'البطاقةُ خضراء';
        if (preg_match('/حد التنبيه 80٪، لم يُبلغ بعد/u', $html)) $said[] = '«لم يُبلغ بعد» وهو لا يُعرف';
        $this->assertSame([], $said, 'خمسةُ آلافِ دولارٍ على ميزانيةِ ألفِ دينار');
    }

    /** شهران بسعرين، ومقلوبٌ، ومرتجعٌ سالب، وملغى لا يُحسب، وخارج المدة: ١٠٠ + ١٠٠٠×٠٫٣٠ + ٢٠٠٠×٠٫٣١ − ٥٠×٠٫٣١ + ١٠÷٣٫٢ = ١٠٠٧٫٦٢٥ */
    public function test_التحويلُ_بسعرِ_شهرِه_كما_يُحسب_باليد(): void
    {
        $this->seedCore();
        $this->rate('USD', 'KWD', 0.30, '2026-01-01');
        $this->rate('USD', 'KWD', 0.31, '2026-02-10');
        $this->rate('د.ك', 'يورو', 3.2, '2026-01-01');       // مقلوبٌ مسجَّلٌ من الدينار
        $this->expense(100, 'KWD', '2026-01-05');
        $this->expense(1000, 'دولار', '2026-01-31');
        $this->expense(2000, 'USD', '2026-02-28');
        $this->expense(-50, 'دولار', '2026-02-11');
        $this->expense(10, 'EUR', '2026-02-20');
        $this->expense(9999, 'دولار', '2026-02-20', ['state' => 'ملغاة']);
        $this->expense(9999, 'دولار', '2025-12-31');
        $this->expense(9999, 'دولار', '2026-03-01');
        $dead = (array) config('hub.fin.dead');
        FinDocument::where('state', 'ملغاة')->update(['state' => $dead[0]]);

        $ba = hub_budget_actual($this->budget(['amount' => 2000, 'date_from' => '2026-01-01', 'date_to' => '2026-02-28']));
        $this->assertSame(1007.625, $ba['spent']);
        $this->assertSame(50, $ba['pct']);
        $this->assertSame(992.375, $ba['remain']);
        $this->assertTrue($ba['converted']);
    }

    /**
     * ميزانيةُ ألفِ دينار: ١٠٠ د.ك + ٢٥٠٠ دولار بسعر ٠٫٣٠ = ٨٥٠ (٨٥٪، فوق حدِّ التنبيه). ثمّ مصروفٌ بخمسةِ يوروهاتٍ بلا سعر:
     * المصروفُ زاد، والفعليُّ ينزل إلى ١٠٠ (١٠٪) ويسكت التنبيه، والبطاقةُ تقول عن الدولار «بلا سعر صرف» وله سعر.
     */
    public function test_مصروفٌ_صغيرٌ_بلا_سعرٍ_لا_يُنقص_الفعليَّ_ولا_يُسكت_التنبيه(): void
    {
        $this->seedCore();
        $this->rate('دولار', 'د.ك', 0.30, now()->subYear()->toDateString());
        $b = $this->budget();
        $this->expense(100, 'د.ك', now()->toDateString());
        $this->expense(2500, 'دولار', now()->toDateString());
        $this->assertSame([850.0, 85], [hub_budget_actual($b)['spent'], hub_budget_actual($b)['pct']]);

        $this->expense(5, 'يورو', now()->toDateString());
        $ba = hub_budget_actual($b);
        $this->artisan('hub:automation')->assertExitCode(0);
        $this->assertGreaterThanOrEqual(850.0, $ba['spent'], 'مصروفٌ زاد فنقص الفعليّ؛ والبطاقةُ تقول: «' . \App\Support\Finance\BudgetActual::note($ba) . '»، والتنبيهات: ' . count($this->alerts()));
    }

    /** سعران لعملةٍ واحدةٍ سُجِّلا باسمين: الأحدثُ يحكم أيّاً كان اسمُه */
    public function test_أحدثُ_سعرٍ_يحكم_وإن_سُجِّل_بالاسم_الآخر(): void
    {
        $this->seedCore();
        $this->rate('دولار', 'د.ك', 0.20, '2026-01-01');
        $this->rate('USD', 'KWD', 0.31, '2026-06-01');
        $this->assertSame(310.0, Currency::convert(1000, 'دولار', 'د.ك', '2026-07-31'));
    }

    /** «ريال» قد يكون سعودياً أو قطرياً: لا يُجمَع مع `SAR` حتى يقول أحدٌ إنّهما واحد، بسعرٍ يسجّله */
    public function test_الريالُ_لا_يُجمَع_مع_ريالٍ_سعوديٍّ_تخميناً(): void
    {
        $this->seedCore();
        $b = $this->budget(['currency' => 'ريال']);
        $this->expense(300, 'ريال', now()->toDateString());
        $this->expense(200, 'SAR', now()->toDateString());
        $ba = hub_budget_actual($b);
        $this->assertSame([300.0, ['SAR' => 200.0]], [$ba['spent'], $ba['other']]);
        $this->assertTrue(Currency::known('ريال') && Currency::known('SAR'));

        $this->rate('SAR', 'ريال', 1, now()->subMonth()->toDateString());
        $this->assertSame([500.0, []], [hub_budget_actual($b)['spent'], hub_budget_actual($b)['other']]);
    }

    /** مراقبُ شركةٍ لا يصله تنبيهُ ميزانيةِ غيرها، ولا يصله في نصِّها ما ليس لها */
    public function test_التنبيهُ_بنطاق_مستلمِه(): void
    {
        $this->seedCore();
        [$a, $c] = [Company::create(['name_ar' => 'ألف']), Company::create(['name_ar' => 'باء'])];
        $this->budget(['name' => 'ميزانية ألف', 'company_id' => $a->id]);
        $this->budget(['name' => 'ميزانية باء', 'company_id' => $c->id]);
        $this->expense(900, 'د.ك', now()->toDateString(), ['company_id' => $a->id]);
        $this->expense(950, 'د.ك', now()->toDateString(), ['company_id' => $c->id]);
        $this->expense(77, 'دولار', now()->toDateString(), ['company_id' => $c->id]);
        $role = Role::create(['name' => 'مراقب', 'scope' => 'all', 'flags' => ['monitor' => 1], 'matrix' => ['budgets' => ['v' => 1]]]);
        $u = User::create(['name' => 'مراقب', 'email' => 'mb@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [$a->id]]);
        $this->artisan('hub:automation')->assertExitCode(0);

        $mine = DB::table('notifications_hub')->where('kind', 'like', 'budget:%')->where('user_id', $u->id)->pluck('text')->all();
        $this->assertCount(1, $mine);
        $this->assertStringContainsString('ميزانية ألف', $mine[0]);
        $this->assertStringContainsString('90٪', $mine[0]);
        $this->assertStringNotContainsString('دولار', $mine[0]);
    }
}
