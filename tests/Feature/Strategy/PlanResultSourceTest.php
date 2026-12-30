<?php

namespace Tests\Feature\Strategy;

use App\Models\Company;
use App\Models\Employee;
use App\Models\FinDocument;
use App\Models\KpiDef;
use App\Models\Strategy\Plan;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanStanding;
use App\Support\Insights\Strategy\PlanView;
use Tests\TestCase;

/** نتيجةُ الهدف في الخطة رقمُها في سجل الأهداف نفسُه، وما لا رقمَ له يقول لماذا، ولا يقرؤه من حُجب عنه مصدرُه */
class PlanResultSourceTest extends TestCase
{
    use StrategyFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
    }

    private function bill(float $total, Company $c, string $cur = 'د.ك', string $state = 'مرسلة'): void
    {
        FinDocument::create(['doc_no' => 'PR-' . strtoupper(substr(uniqid(), -7)), 'kind' => 'فاتورة مبيعات', 'date' => '2026-06-01',
            'total' => $total, 'paid' => 0, 'state' => $state, 'currency' => $cur, 'company_id' => $c->id]);
    }

    /** @return array<string, array<string, mixed>> سطورُ نتائج الهدف باسمها */
    private function parts(Plan $p, $as = null): array
    {
        $lines = PlanStanding::of(PlanDesk::latest($p));
        if ($as) $lines = PlanView::lines($as, (string) $this->co->id, $lines);

        return array_column(self::line($lines, 'goal')['parts'], null, 'name');
    }

    public function test_رقمُ_النتيجة_في_الخطة_هو_رقمُها_في_السجل(): void
    {
        $other = Company::create(['name_ar' => 'شركة أخرى']);
        foreach ([[100, $this->co], [300, $this->co], [5000, $other]] as [$pay, $c]) {
            Employee::create(['name' => 'موظف ' . $pay, 'dept' => 'تطوير', 'salary' => $pay, 'status' => 'على رأس العمل', 'company_id' => $c->id]);
        }
        $this->bill(40, $this->co);
        $this->bill(9000, $other);
        $kpi = KpiDef::create(['name' => 'المفوتر', 'unit' => 'د.ك', 'formula' => ['a' => ['agg' => 'sum', 'module' => 'fin', 'col' => 'total', 'st' => ''], 'combine' => 'none']]);
        $auto = ['company_id' => null];
        $rows = [
            // راتبٌ حسّاسٌ لا يقرؤه دورٌ بلا مفتاحه، ورقمُه في السجل مع ذلك معروف
            $this->kr($this->goal, 'متوسط الراتب', '0', '400', null, $auto + ['source' => 'avg', 'src_module' => 'hr', 'src_col' => 'salary']),
            $this->kr($this->goal, 'المفوتر', '0', '400', null, $auto + ['source' => 'kpi', 'kpi_id' => $kpi->id]),
            $this->kr($this->goal, 'عدد الفواتير', '0', '4', null, $auto + ['source' => 'count', 'src_module' => 'fin']),
        ];
        $p = $this->approved();

        $parts = $this->parts($p);
        $this->assertSame(['200', '40', '1'], array_map(fn ($k) => $parts[$k->title]['value'], $rows));
        auth()->logout();
        foreach ($rows as $k) $this->assertSame((float) $parts[$k->title]['value'], hub_kr_read($k->fresh()), $k->title);
    }

    public function test_ما_لا_رقمَ_له_يقول_لماذا(): void
    {
        $other = Company::create(['name_ar' => 'شركة أخرى']);
        $this->bill(40, $this->co);
        $this->bill(50, $this->co, 'دولار');
        $sum = ['source' => 'sum', 'src_module' => 'fin', 'src_col' => 'total'];
        $this->kr($this->goal, 'مبيعات بعملتين', '0', '400', null, $sum);
        $this->kr($this->goal, 'مبيعات غيرها', '0', '400', null, ['company_id' => $other->id] + $sum);
        $p = $this->approved();

        $parts = $this->parts($p);
        $this->assertSame([null, 'لا رقمَ من مصدرها: مبالغ بأكثر من عملة'], [$parts['مبيعات بعملتين']['value'], $parts['مبيعات بعملتين']['why']]);
        $this->assertSame([null, 'لا رقمَ من مصدرها: تقيس شركةً غيرَ شركة الخطة'], [$parts['مبيعات غيرها']['value'], $parts['مبيعات غيرها']['why']]);
    }

    /** عددُ الفواتير «المدفوعة» يقول حالةً حُجبت عن دوره، ولو قرأ الفواتير */
    public function test_من_حُجبت_عنه_حالةُ_المصدر_لا_يقرأ_ما_رُشّح_بها(): void
    {
        $this->bill(40, $this->co, state: 'مدفوعة');
        $this->kr($this->goal, 'فواتير مدفوعة', '0', '4', null, ['source' => 'count', 'src_module' => 'fin', 'src_status' => 'مدفوعة']);
        $p = $this->approved();
        $see = array_fill_keys(['okrs', 'krs', 'projects', 'fin'], ['v' => 1]);

        $this->assertSame('1', $this->parts($p, $this->reader([$this->co->id], $see))['فواتير مدفوعة']['value']);
        $blind = $this->parts($p, $this->reader([$this->co->id], $see, ['field_rules' => ['fin' => ['state' => 'hide']]]))['فواتير مدفوعة'];
        $this->assertSame([null, 'قيمتُها من وحدةٍ لا تظهر لحسابك'], [$blind['value'], $blind['why']]);
    }
}
