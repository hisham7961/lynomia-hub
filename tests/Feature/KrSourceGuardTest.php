<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\FinDocument;
use App\Models\KeyResult;
use App\Models\KpiDef;
use App\Models\Objective;
use App\Models\Role;
use App\Models\Service;
use App\Models\User;
use Tests\TestCase;

/**
 * **نتيجةٌ رئيسيةٌ لا تفتح باباً ثانياً على ما حُجب.**
 *
 * قيمتُها الآليةُ يحسبها المجدولُ في سياق النظام ويكتبها في عمودٍ يقرؤه كلُّ من يرى النتيجة. فكان
 * من لا يرى الرواتبَ يختار «متوسط الراتب» مصدراً لنتيجةٍ يكتبها هو، ثمّ يقرأ الجوابَ بعد دقائق؛
 * ونتيجةُ شركةٍ واحدةٍ تجمع فواتيرَ الشركات كلِّها فيقرؤها المعزولُ على تلك الشركة.
 */
class KrSourceGuardTest extends TestCase
{
    private function author(array $matrix, array $rules = [], array $companies = []): User
    {
        $role = Role::create(['name' => 'صاحب أهداف', 'scope' => 'all', 'flags' => [], 'field_rules' => $rules,
            'matrix' => $matrix + ['okrs' => ['v' => 1], 'krs' => ['v' => 1, 'a' => 1, 'e' => 1]]]);

        return User::create(['name' => 'صاحب أهداف', 'email' => 'kr' . uniqid() . '@test.local', 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies]);
    }

    private function objective(array $extra = []): Objective
    {
        return Objective::create($extra + ['title' => 'نموّ الإيراد', 'status' => 'جارٍ', 'due' => now()->addMonths(2)->toDateString()]);
    }

    private function invoice(float $total, array $extra = []): void
    {
        FinDocument::create($extra + ['doc_no' => 'KR-' . strtoupper(substr(uniqid(), -7)), 'kind' => 'فاتورة مبيعات',
            'date' => now()->toDateString(), 'total' => $total, 'paid' => 0, 'state' => 'مرسلة', 'currency' => 'د.ك']);
    }

    private function tryWrite(User $u, Objective $o, array $source)
    {
        return $this->actingAs($u)->post('/m/krs', $source + ['title' => 'نتيجة', 'objectiveId' => $o->id, 'startValue' => 0, 'targetValue' => 10]);
    }

    public function test_من_لا_يقرأ_المصدرَ_لا_يختاره(): void
    {
        $this->seedCore();
        $o = $this->objective();
        Employee::create(['name' => 'وحيد', 'dept' => 'تطوير', 'salary' => 918273, 'status' => 'على رأس العمل']);
        $sum = ['source' => 'sum', 'srcModule' => 'fin', 'srcCol' => 'total'];
        $pay = ['source' => 'avg', 'srcModule' => 'hr', 'srcCol' => 'salary'];

        // وحدةٌ ليست له · وحقلٌ محجوبٌ بقاعدة الدور · وحقلٌ حسّاسٌ بلا مفتاحه
        $this->tryWrite($this->author([]), $o, $sum)->assertSessionHasErrors('srcModule');
        $this->tryWrite($this->author(['fin' => ['v' => 1]], ['fin' => ['total' => 'hide']]), $o, $sum)->assertSessionHasErrors('srcModule');
        $this->tryWrite($this->author(['hr' => ['v' => 1]]), $o, $pay)->assertSessionHasErrors('srcModule');
        $this->tryWrite($this->author(['fin' => ['v' => 1]], ['fin' => ['state' => 'hide']]), $o,
            ['source' => 'count', 'srcModule' => 'fin', 'srcStatus' => 'مدفوعة'])->assertSessionHasErrors('srcModule');

        // ومؤشّرٌ مبنيٌّ على ما لا يقرؤه
        $kpi = KpiDef::create(['name' => 'متوسط الراتب', 'good' => 'up', 'sort' => 1,
            'formula' => ['a' => ['agg' => 'avg', 'module' => 'hr', 'col' => 'salary', 'st' => ''], 'combine' => 'none']]);
        // والرسالةُ على الحقل الظاهر لهذا المصدر: «وحدة المصدر» لا تظهر لمن اختار مؤشّراً
        $this->tryWrite($this->author(['hr' => ['v' => 1]]), $o, ['source' => 'kpi', 'kpiId' => $kpi->id])->assertSessionHasErrors('kpiId');
        $this->assertSame(0, KeyResult::count());

        // ومن يقرؤه يختاره
        $this->tryWrite($this->author(['fin' => ['v' => 1]]), $o, $sum)->assertSessionHasNoErrors()->assertRedirect();
        $this->tryWrite($this->author(['hr' => ['v' => 1, 'fieldsec' => 1]]), $o, $pay)->assertSessionHasNoErrors()->assertRedirect();
        $this->tryWrite($this->owner, $o, ['source' => 'kpi', 'kpiId' => $kpi->id])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(3, KeyResult::count());
    }

    public function test_وتحويلُ_نتيجةٍ_قائمةٍ_إلى_مصدرٍ_محجوبٍ_يُردّ_وتعديلُ_غيره_يمرّ(): void
    {
        $this->seedCore();
        $o = $this->objective();
        $kr = KeyResult::create(['title' => 'رواتب', 'objective_id' => $o->id, 'source' => 'avg', 'src_module' => 'hr',
            'src_col' => 'salary', 'start_value' => 0, 'target_value' => 10]);
        $u = $this->author(['tasks' => ['v' => 1]]);
        $body = ['title' => 'رواتب', 'objectiveId' => $o->id, 'source' => 'avg', 'srcModule' => 'hr', 'srcCol' => 'salary', 'startValue' => 0];

        // كتبها من يملكها: هذا يغيّر هدفَها ولا يغيّر مصدرَها
        $this->actingAs($u)->put('/m/krs/' . $kr->id, ['targetValue' => 20] + $body)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(20.0, (float) $kr->fresh()->target_value);

        $this->actingAs($u)->put('/m/krs/' . $kr->id, ['srcCol' => 'id', 'srcStatus' => 'على رأس العمل', 'targetValue' => 20] + $body)
            ->assertSessionHasErrors('srcModule');
        $this->assertSame('salary', $kr->fresh()->src_col);
    }

    public function test_مقياسٌ_زمنيٌّ_على_سجلٍّ_خارج_نطاقه_لا_يُختار(): void
    {
        $this->seedCore();
        [$a, $b] = [Company::create(['name_ar' => 'ألف']), Company::create(['name_ar' => 'باء'])];
        $far = Service::create(['name' => 'خدمة باء', 'company_id' => $b->id]);
        $near = Service::create(['name' => 'خدمة ألف', 'company_id' => $a->id]);
        $o = $this->objective(['company_id' => $a->id]);
        $u = $this->author(['services' => ['v' => 1]], [], [$a->id]);
        $src = fn (Service $s) => ['source' => 'metric', 'srcModule' => 'services', 'srcRecord' => $s->id, 'srcMetric' => 'mrr', 'companyId' => $a->id];

        $this->tryWrite($u, $o, $src($far))->assertSessionHasErrors('srcModule');
        $this->tryWrite($u, $o, $src($near))->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_نتيجةُ_شركةٍ_تقيس_سجلّاتِها_وحدَها(): void
    {
        $this->seedCore();
        [$a, $b] = [Company::create(['name_ar' => 'ألف']), Company::create(['name_ar' => 'باء'])];
        $this->invoice(111000, ['company_id' => $a->id]);
        $this->invoice(645789, ['company_id' => $b->id]);
        $o = $this->objective(['company_id' => $a->id]);
        $kpi = KpiDef::create(['name' => 'مجموع الفواتير', 'good' => 'up', 'sort' => 1,
            'formula' => ['a' => ['agg' => 'sum', 'module' => 'fin', 'col' => 'total', 'st' => ''], 'combine' => 'none']]);
        $kr = fn (array $x) => KeyResult::create($x + ['title' => 'إيراد', 'objective_id' => $o->id, 'start_value' => 0, 'target_value' => 900000]);
        $mine = $kr(['source' => 'sum', 'src_module' => 'fin', 'src_col' => 'total', 'company_id' => $a->id]);
        $viaKpi = $kr(['source' => 'kpi', 'kpi_id' => $kpi->id, 'company_id' => $a->id]);
        // المراجعةُ المستقلّة: نتيجةٌ بلا شركةٍ تحت هدفِ ألف كانت تقيس الشركتين، وأهلُ ألف يقرؤونها في هدفهم
        $under = $kr(['source' => 'sum', 'src_module' => 'fin', 'src_col' => 'total']);
        $under->forceFill(['company_id' => null])->saveQuietly();
        $whole = $kr(['source' => 'sum', 'src_module' => 'fin', 'src_col' => 'total', 'objective_id' => $this->objective(['title' => 'المنشأة'])->id]);

        $this->artisan('hub:automation')->run();

        $this->assertSame(111000.0, (float) $mine->fresh()->current_value, 'نتيجةُ ألف جمعت فواتيرَ باء');
        $this->assertSame(111000.0, (float) $viaKpi->fresh()->current_value);
        $this->assertSame(111000.0, (float) $under->fresh()->current_value, 'ونتيجةٌ بلا شركةٍ تقيس شركةَ هدفها');
        $this->assertSame(756789.0, (float) $whole->fresh()->current_value, 'وما لا شركةَ له ولا لهدفه يقيس المنشأةَ كما كان');

        // والمعزولُ على ألف يقرؤها في صفحتها: لا أثرَ لمجموع الشركتين
        $u = $this->author(['fin' => ['v' => 1]], [], [$a->id]);
        foreach (['/m/krs/' . $mine->id, '/okrs'] as $url) {
            $html = (string) $this->actingAs($u)->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('756,789', $html);
            $this->assertStringNotContainsString('756789', $html);
        }
        $this->assertSame(111000.0, (float) hub_kr_read($mine->fresh(), $u));
        $this->assertSame(111000.0, (float) hub_kr_read($mine->fresh(), $this->owner));
    }
}
