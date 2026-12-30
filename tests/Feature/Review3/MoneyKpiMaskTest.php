<?php

namespace Tests\Feature\Review3;

use App\Models\Company;
use App\Models\Employee;
use App\Models\FinDocument;
use App\Models\KpiDef;
use App\Models\Role;
use App\Models\User;
use App\Support\Ai\Kpi\KpiInsights;
use App\Support\Insights\KpiCentre;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/**
 * المراجعة المستقلّة لـv2.635.3 — **المؤشّرُ لا يحسب من محجوبٍ، لكنّ هدفَه يقوله.**
 *
 * `hub:kpis-baseline` (إجراءُ `docs/RUNBOOKS.md` المعتاد) يكتب في `target` القيمةَ **المقيسةَ على المنشأة كلِّها**
 * وفي `target_note` نصَّها، والمركزُ والودجةُ والجوالُ يعرضونهما لمن حُجب عنه الحقلُ أو عُزل على شركة.
 */
class MoneyKpiMaskTest extends TestCase
{
    use InteractsWithMobileAuth;

    private function analyst(array $matrix, array $rules = [], array $companies = []): User
    {
        $role = Role::create(['name' => 'محلّل', 'scope' => 'all', 'flags' => ['opsAnalytics' => 1, 'monitor' => 1],
            'matrix' => $matrix, 'field_rules' => $rules]);

        return User::create(['name' => 'محلّل', 'email' => 'mk' . uniqid() . '@test.local', 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies]);
    }

    private function invoice(float $total, array $extra = []): FinDocument
    {
        return FinDocument::create($extra + ['doc_no' => 'MK-' . strtoupper(substr(uniqid(), -7)), 'kind' => 'فاتورة مبيعات',
            'date' => now()->toDateString(), 'total' => $total, 'paid' => 0, 'state' => 'مرسلة', 'currency' => 'د.ك']);
    }

    private function kpi(string $name, string $agg, string $module, string $col): KpiDef
    {
        return KpiDef::create(['name' => $name, 'unit' => 'د.ك', 'good' => 'up', 'target' => null, 'sort' => 1,
            'formula' => ['a' => ['agg' => $agg, 'module' => $module, 'col' => $col, 'st' => ''], 'combine' => 'none']]);
    }

    private function mobile(User $u): string
    {
        return (string) $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']))
            ->getJson('/api/mobile/v1/ops/kpis')->assertOk()->getContent();
    }

    /** يُسقط الاختبارَ بكلِّ بابٍ يقول الرقم — لا بأوّلها */
    private function assertNoDoorSays(User $u, array $texts): void
    {
        $doors = [
            '/kpis' => (string) $this->actingAs($u)->get('/kpis')->assertOk()->getContent(),
            'نموذج التعديل' => (string) $this->actingAs($u)->get('/kpis?edit=' . KpiDef::first()->id)->assertOk()->getContent(),
            'مركز الجودة' => (string) $this->actingAs($u)->get(route('quality.index', ['tab' => 'kpi']))->getContent(),
            '/ (الودجة)' => (string) $this->actingAs($u)->get('/')->getContent(),
            'mobile ops/kpis' => $this->mobile($u),
            'KpiCentre::rows' => json_encode(array_map(fn ($r) => array_diff_key($r, ['formula' => 1]), KpiCentre::rows($u)), JSON_UNESCAPED_UNICODE),
        ];
        $said = [];
        foreach ($doors as $name => $body) {
            foreach ($texts as $t) if (str_contains($body, $t)) $said[] = $name . ' ⟵ ' . $t;
        }
        $this->assertSame([], $said, 'أبوابٌ تقول الرقمَ المحجوب');
    }

    public function test_هدفُ_خطِّ_الأساس_لا_يقول_راتباً_حُجب_عن_القارئ(): void
    {
        $this->seedCore();
        Employee::create(['name' => 'وحيد', 'dept' => 'تطوير', 'salary' => 918273, 'status' => 'على رأس العمل']);
        $this->kpi('متوسط الراتب', 'avg', 'hr', 'salary');
        $this->artisan('hub:kpis-baseline')->assertExitCode(0);
        $this->assertSame(918273.0, (float) KpiDef::first()->target, 'خطُّ الأساس = الراتبُ نفسُه');

        $this->assertNoDoorSays($this->analyst(['hr' => ['v' => 1]]), ['918,273', '918273']);
    }

    public function test_هدفُ_خطِّ_الأساس_لا_يقول_إجماليّاً_محجوباً_بقاعدة_الدور(): void
    {
        $this->seedCore();
        $this->invoice(734521);
        $this->kpi('مجموع الفواتير', 'sum', 'fin', 'total');
        $this->artisan('hub:kpis-baseline')->assertExitCode(0);

        $this->assertNoDoorSays($this->analyst(['fin' => ['v' => 1]], ['fin' => ['total' => 'hide']]), ['734,521', '734521']);
    }

    public function test_هدفُ_خطِّ_الأساس_لا_يقول_للمعزول_مجموعَ_الشركات(): void
    {
        $this->seedCore();
        [$a, $b] = [Company::create(['name_ar' => 'ألف']), Company::create(['name_ar' => 'باء'])];
        $this->invoice(111000, ['company_id' => $a->id]);
        $this->invoice(645789, ['company_id' => $b->id]);
        $this->kpi('مجموع الفواتير', 'sum', 'fin', 'total');
        $this->artisan('hub:kpis-baseline')->assertExitCode(0);

        $iso = $this->analyst(['fin' => ['v' => 1]], [], [$a->id]);
        $this->assertSame(111000.0, KpiCentre::rows($iso)[0]['value'], 'القيمةُ بنطاقه');
        // ٧٥٦٬٧٨٩ مجموعُ الشركتين، و−٦٤٥٬٧٨٩ «الانحراف» = فواتيرُ باء بعينها
        $this->assertNoDoorSays($iso, ['756,789', '756789', '645,789', '645789']);
    }

    /** تحليلُ الذكاء حُجب عن المعزول، وجملتُه نفسُها تُنسَخ في ملاحظة الهدف حين يُعتمد — وهذه يقرؤها الجميع */
    public function test_ملاحظةُ_هدفٍ_اعتُمد_من_الذكاء_لا_تقول_للمعزول_رقمَ_المنشأة(): void
    {
        $this->seedCore();
        [$a, $b] = [Company::create(['name_ar' => 'ألف']), Company::create(['name_ar' => 'باء'])];
        $this->invoice(111000, ['company_id' => $a->id]);
        $this->invoice(645789, ['company_id' => $b->id]);
        $k = $this->kpi('مجموع الفواتير', 'sum', 'fin', 'total');
        DB::table('kpi_insights')->insert(['id' => (string) Str::uuid(), 'kind' => 'kpi', 'kpi_id' => $k->id, 'status' => 'ok', 'hash' => 'x',
            'explanation' => 'المجموع 756,789 د.ك', 'actions' => '[]', 'generated_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            'target' => json_encode(['value' => 800000, 'why' => 'المجموعُ الآن 756,789 ويرتفع'], JSON_UNESCAPED_UNICODE)]);
        $this->assertTrue(KpiInsights::decideTarget($this->owner, $k->id, 'applied')['ok']);

        $this->assertNoDoorSays($this->analyst(['fin' => ['v' => 1]], [], [$a->id]), ['756,789', '756789']);
    }
}
