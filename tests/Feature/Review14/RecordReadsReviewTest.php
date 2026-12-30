<?php

namespace Tests\Feature\Review14;

use App\Models\Contract;
use App\Models\Employee;
use App\Models\WorkUpdate;
use App\Support\Access\RecordReads;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** مراجعةٌ مستقلة لـD-032: أبوابٌ تخرج منها حقولُ السجلّ المتتبَّع بلا قيد، ولا يذكرها التقريرُ ولا الشاشة */
class RecordReadsReviewTest extends TestCase
{
    use InteractsWithMobileAuth;

    private const SALARY = 731904;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
    }

    private function staff(): Employee
    {
        return Employee::create(['name' => 'سارة', 'title' => 'محاسبة', 'dept' => 'المالية', 'salary' => self::SALARY, 'status' => 'نشط']);
    }

    public function test_راتب_الموظف_يقرا_من_دليل_الفريق_بلا_قيد_وصفحته_تقول_لم_يقراه_احد(): void
    {
        $e = $this->staff();
        $m = $this->viewer->role->matrix;
        $m['hr']['fieldsec'] = 1;
        $this->viewer->role->forceFill(['matrix' => $m])->save();
        RecordReads::track(['hr'], 365);

        // الراتبُ مطبوعٌ في بطاقته
        $this->actingAs($this->viewer->fresh())->get(route('team'))->assertOk()->assertSee(number_format(self::SALARY));

        $page = strip_tags((string) $this->actingAs($this->owner)->get(route('m.show', ['hr', $e->id]))->assertOk()->getContent());
        $this->assertTrue(str_contains($page, 'من قرأ هذا السجل'));
        $this->assertFalse(str_contains($page, 'لم يقرأه أحدٌ قبلك منذ بدأ التسجيل'), 'قرأ المشاهدُ راتبَه قبل قليل، والصفحةُ تنفي أن أحداً قرأ السجل');
    }

    public function test_كشف_الرواتب_الشهري_يخرج_راتب_كل_موظف_بلا_قيد(): void
    {
        $e = $this->staff();
        RecordReads::track(['hr'], 365);

        $out = $this->actingAs($this->owner)->get(route('reports.monthly.export', ['mode' => 'payroll', 'month' => now()->format('Y-m')]))
            ->assertOk()->streamedContent();
        $this->assertStringContainsString((string) self::SALARY, $out);

        $this->assertSame([$e->id], DB::table('record_reads')->where('module', 'hr')->pluck('record_id')->all(),
            'خرج راتبُه في ملفٍّ ولا قيدَ على سجله');
    }

    public function test_المراجع_يقرا_تقرير_العمل_من_شاشة_المراجعة_بلا_قيد(): void
    {
        $w = WorkUpdate::create(['work_date' => now()->toDateString(), 'done' => 'نقلتُ حساب العميل ألف', 'hours' => 3,
            'created_by' => $this->employee->id, 'submitted_at' => now()]);
        RecordReads::track(['updates'], 365);

        $this->actingAs($this->owner)->get(route('reports.review'))->assertOk()->assertSee('نقلتُ حساب العميل ألف');

        $this->assertSame([$w->id], DB::table('record_reads')->where('module', 'updates')->pluck('record_id')->all(),
            'قرأ نصَّ التقرير ولا قيدَ عليه');
    }

    public function test_المراجع_يقرا_تقارير_فريقه_من_الجوال_بلا_قيد(): void
    {
        $w = WorkUpdate::create(['work_date' => now()->toDateString(), 'done' => 'نقلتُ حساب العميل ألف', 'hours' => 3,
            'created_by' => $this->employee->id, 'submitted_at' => now()]);
        RecordReads::track(['updates'], 365);

        $h = $this->bearer($this->mobileLogin($this->owner, 'inst-review-0009')['access_token']);
        $said = $this->withHeaders($h)->getJson('/api/mobile/v1/reports/daily?scope=team')->assertOk()->json('data.entries');
        $this->assertStringContainsString('نقلتُ حساب العميل ألف', json_encode($said, JSON_UNESCAPED_UNICODE));

        $this->assertSame([$w->id], DB::table('record_reads')->where('module', 'updates')->pluck('record_id')->all(),
            'قرأ نصَّ التقرير من جوّاله ولا قيدَ عليه');
    }

    public function test_قيمة_العقد_تقرا_من_المركز_القانوني_بلا_قيد(): void
    {
        $c = Contract::create(['title' => 'عقدُ الصيانة', 'type' => 'عقد عميل', 'value' => self::SALARY, 'currency' => 'د.ك', 'date_end' => now()->addDays(10)->toDateString()]);
        RecordReads::track(['contracts'], 365);

        $this->actingAs($this->owner)->get(route('legal'))->assertOk()->assertSee(number_format(self::SALARY));

        $this->assertSame([$c->id], DB::table('record_reads')->where('module', 'contracts')->pluck('record_id')->all(),
            'قرأ عنوانَ العقد وقيمتَه وموعدَه ولا قيدَ عليه');
    }
}
