<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\FinDocument;
use App\Models\KpiDef;
use App\Models\Role;
use App\Models\User;
use App\Support\Insights\KpiCentre;
use App\Support\Insights\KpiMath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/**
 * **المؤشّرُ لا يقول لقارئه ما حُجب عنه.**
 *
 * باني المؤشّرات كان يسأل عن صلاحية الوحدة ونطاقِها ولا يسأل عن **الحقل**: من حُجبت عنه الرواتبُ
 * يبني «متوسط الراتب» فيقرؤه، ومن حُجب عنه إجماليُّ الفواتير يرى مجموعَها. والاتّجاهُ المرسومُ
 * تحت القيمة وتحليلُ الذكاء معه محسوبان على **المنشأة كلِّها** في اللقطة اليومية، فكان
 * المعزولُ على شركةٍ يقرأ فيهما أرقامَ الشركات الأخرى.
 */
class KpiMaskedFieldTest extends TestCase
{
    use InteractsWithMobileAuth;

    /** قارئُ مؤشّراتٍ (مفتاحُ مجموعة التحليلات) بمصفوفةٍ وقواعدِ حقولٍ وشركاتٍ معيّنة */
    private function analyst(array $matrix, array $rules = [], array $companies = []): User
    {
        $role = Role::create(['name' => 'محلّل', 'scope' => 'all', 'flags' => ['opsAnalytics' => 1, 'monitor' => 1],
            'matrix' => $matrix, 'field_rules' => $rules]);

        return User::create(['name' => 'محلّل', 'email' => 'an' . uniqid() . '@test.local', 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies]);
    }

    private function invoice(float $total, array $extra = []): FinDocument
    {
        return FinDocument::create($extra + ['doc_no' => 'KM-' . strtoupper(substr(uniqid(), -7)), 'kind' => 'فاتورة مبيعات',
            'date' => now()->toDateString(), 'total' => $total, 'paid' => 0, 'state' => 'مرسلة', 'currency' => 'د.ك']);
    }

    private function formula(string $module, ?string $col, string $agg = 'sum', string $st = ''): array
    {
        return ['a' => ['agg' => $agg, 'module' => $module, 'col' => $col, 'st' => $st], 'combine' => 'none'];
    }

    private function kpi(string $name, array $formula, array $extra = []): KpiDef
    {
        return KpiDef::create($extra + ['name' => $name, 'unit' => 'د.ك', 'good' => 'up', 'target' => 1, 'formula' => $formula, 'sort' => 1]);
    }

    /** لقطتان يوميّتان في سياق النظام — كما يكتبهما المجدول */
    private function snapshots(): void
    {
        auth()->logout();
        KpiCentre::snapshot(now()->subDay()->toDateString());
        KpiCentre::snapshot(now()->toDateString());
    }

    public function test_حقلٌ_محجوبٌ_لا_يُجمع_ولا_يُتوسّط_ولا_يُعدّ_بحالته(): void
    {
        $this->seedCore();
        $this->invoice(734521);
        $this->invoice(100, ['state' => 'مدفوعة']);
        $sum = $this->formula('fin', 'total');
        $view = ['fin' => ['v' => 1]];

        $this->assertSame(734621.0, hub_kpi_value($sum, $this->analyst($view)));
        $masked = $this->analyst($view, ['fin' => ['total' => 'hide']]);
        $this->assertNull(hub_kpi_value($sum, $masked), 'حُجب الإجماليُّ عن الدور وقاله المؤشّر');
        $this->assertNull(hub_kpi_value($this->formula('fin', 'total', 'avg'), $masked));
        $this->assertSame(KpiMath::HIDDEN, KpiMath::value($sum, $masked)['why']);
        // وفي الطرف الثاني من المعادلة كذلك
        $this->assertNull(hub_kpi_value(['a' => ['agg' => 'count', 'module' => 'fin'], 'combine' => 'ratio',
            'b' => ['agg' => 'sum', 'module' => 'fin', 'col' => 'total']], $masked));
        // والعدُّ بلا مرشّحٍ لا يقرأ الحقل
        $this->assertSame(2.0, hub_kpi_value($this->formula('fin', null, 'count'), $masked));

        // ومرشّحُ الحالة حقلٌ يُقرأ: عددُ المدفوع لمن حُجبت عنه الحالة
        $noState = $this->analyst($view, ['fin' => ['state' => 'hide']]);
        $this->assertNull(hub_kpi_value($this->formula('fin', null, 'count', 'مدفوعة'), $noState));
        $this->assertSame(2.0, hub_kpi_value($this->formula('fin', null, 'count'), $noState));

        // وسياقُ النظام (المجدول) والمالكُ كما كانا
        auth()->logout();
        $this->assertSame(734621.0, hub_kpi_value($sum));
        $this->assertSame(734621.0, hub_kpi_value($sum, $this->owner));
    }

    public function test_الراتبُ_خلف_مفتاحه_في_المؤشّر_كما_في_السجل(): void
    {
        $this->seedCore();
        Employee::create(['name' => 'وحيد', 'dept' => 'تطوير', 'salary' => 918273, 'status' => 'على رأس العمل']);
        $avg = $this->formula('hr', 'salary', 'avg');
        $this->kpi('متوسط الراتب', $avg);

        $blind = $this->analyst(['hr' => ['v' => 1]]);
        $this->assertNull(hub_kpi_value($avg, $blind));
        $html = (string) $this->actingAs($blind)->get('/kpis')->assertOk()->assertSee('متوسط الراتب')->assertSee(KpiMath::HIDDEN)->getContent();
        $this->assertStringNotContainsString('918,273', $html);
        $this->assertStringNotContainsString('918273', $html);

        $this->assertSame(918273.0, hub_kpi_value($avg, $this->analyst(['hr' => ['v' => 1, 'fieldsec' => 1]])));
    }

    public function test_الباني_لا_يعرض_المحجوبَ_ولا_يحفظه_ولا_يُفسد_مؤشّرَ_غيره(): void
    {
        $this->seedCore();
        $u = $this->analyst(['fin' => ['v' => 1]], ['fin' => ['total' => 'hide']]);
        $kept = $this->kpi('مجموع الفواتير', $this->formula('fin', 'total'));

        $cat = $this->actingAs($u)->get('/kpis')->assertOk()->viewData('catalog');
        $this->assertNotContains('total', array_column($cat['fin']['nums'], 'key'));
        $this->assertContains('paid', array_column($cat['fin']['nums'], 'key'));

        $body = ['name' => 'محاولة', 'good' => 'up', 'combine' => 'none', 'a_agg' => 'sum', 'a_module' => 'fin', 'a_col' => 'total'];
        $this->actingAs($u)->post('/kpis', $body)->assertStatus(422);
        $this->assertSame(1, KpiDef::count());
        $this->actingAs($u)->post('/kpis', ['a_col' => 'paid'] + $body)->assertRedirect();

        // وتعديلُ اسمِ مؤشّرٍ يقرأ ما حُجب عنه كان سيُسقط عمودَه من معادلته لأنّ القائمةَ لا تعرضه
        $this->actingAs($u)->put('/kpis/' . $kept->id, ['a_col' => ''] + $body)->assertStatus(422);
        $this->assertSame('total', $kept->fresh()->formula['a']['col']);
        $this->actingAs($this->owner)->put('/kpis/' . $kept->id, ['name' => 'مجموع'] + $body)->assertRedirect();
        $this->assertSame('مجموع', $kept->fresh()->name);
    }

    public function test_الاتّجاهُ_والتحليلُ_رقمُ_المنشأة_فلا_يراهما_من_نطاقُه_بعضُها(): void
    {
        $this->seedCore();
        [$a, $b] = [Company::create(['name_ar' => 'ألف']), Company::create(['name_ar' => 'باء'])];
        $this->invoice(111000, ['company_id' => $a->id]);
        $this->invoice(645789, ['company_id' => $b->id]);
        $k = $this->kpi('مجموع الفواتير', $this->formula('fin', 'total'), ['good' => 'down']);
        $this->snapshots();
        DB::table('kpi_insights')->insert(['id' => (string) Str::uuid(), 'kind' => 'kpi', 'kpi_id' => $k->id, 'status' => 'ok',
            'hash' => 'x', 'explanation' => 'المجموع 756789 موزع على الشركتين', 'actions' => '[]', 'generated_at' => now(),
            'created_at' => now(), 'updated_at' => now()]);

        $iso = $this->analyst(['fin' => ['v' => 1]], [], [$a->id]);
        $row = KpiCentre::rows($iso)[0];
        $this->assertSame(111000.0, $row['value']);
        $this->assertSame([], $row['trend']['series'], 'الاتّجاهُ يقول للمعزول مجموعَ الشركات كلِّها');

        $html = (string) $this->actingAs($iso)->get('/kpis')->assertOk()->getContent();
        $this->assertStringNotContainsString('756,789', $html);
        $this->assertStringNotContainsString('756789', $html);
        $m = (string) $this->withHeaders($this->bearer($this->mobileLogin($iso)['access_token']))
            ->getJson('/api/mobile/v1/ops/kpis')->assertOk()->assertJsonPath('data.items.0.trend', [])->getContent();
        $this->assertStringNotContainsString('756789', $m);

        // ومن يرى المنشأةَ كلَّها يراهما كما كانا
        $all = $this->analyst(['fin' => ['v' => 1]]);
        $this->assertCount(2, KpiCentre::rows($all)[0]['trend']['series']);
        $this->actingAs($all)->get('/kpis')->assertOk()->assertSee('المجموع 756789 موزع على الشركتين');
    }

    public function test_وحدةٌ_لا_يراها_أو_حقلٌ_حُجب_عنه_لا_اتّجاهَ_له_ولا_تحليل(): void
    {
        $this->seedCore();
        $this->invoice(645789);
        $k = $this->kpi('مجموع الفواتير', $this->formula('fin', 'total'), ['good' => 'down']);
        $this->snapshots();
        DB::table('kpi_insights')->insert(['id' => (string) Str::uuid(), 'kind' => 'kpi', 'kpi_id' => $k->id, 'status' => 'ok',
            'hash' => 'x', 'explanation' => 'الرقم 645789 مرتفع', 'actions' => '[]', 'generated_at' => now(),
            'created_at' => now(), 'updated_at' => now()]);

        foreach ([$this->analyst(['tasks' => ['v' => 1]]), $this->analyst(['fin' => ['v' => 1]], ['fin' => ['total' => 'hide']])] as $u) {
            $this->assertSame([], KpiCentre::rows($u)[0]['trend']['series']);
            $html = (string) $this->actingAs($u)->get('/kpis')->assertOk()->getContent();
            $this->assertStringNotContainsString('645,789', $html);
            $this->assertStringNotContainsString('645789', $html);
        }
    }

    public function test_التحليلُ_يُكتب_للجميع_فلا_يُشغّله_من_يرى_بعضَ_المنشأة(): void
    {
        $this->seedCore();
        $a = Company::create(['name_ar' => 'ألف']);
        $this->kpi('مجموع الفواتير', $this->formula('fin', 'total'));
        $iso = $this->analyst(['fin' => ['v' => 1]], [], [$a->id]);

        $this->actingAs($iso)->post('/kpis/ai-refresh')->assertStatus(422);
        $this->assertSame(0, DB::table('kpi_insights')->count());
    }
}
