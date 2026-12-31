<?php

namespace Tests\Feature\HiddenFields;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkUpdate;
use App\Support\Platform\Modules\FieldMask;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/**
 * ما حُجب من بيانات الموظفين لا يُقرأ من شاشةٍ أخرى: يومُهم وشهرُهم وتقاريرُهم وملفّاتُهم وأهدافُهم.
 * **وبياناتُ القارئ عن نفسه تبقى له.**
 */
class MaskedPeopleScreensTest extends TestCase
{
    use MasksReader;

    private const DAY = '2026-08-30';     // أحد، يومُ عمل
    private const OFF = '2026-08-26';     // أربعاء، ثاني يومَي إجازتها

    private User $mate;
    private Employee $emp;
    private Project $project;
    private WorkUpdate $report;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo(self::DAY . ' 15:30:00');
        $this->mate = $this->employee;
        $this->project = Project::create(['name' => 'مشروع مكتوم', 'status' => 'قيد التنفيذ']);
        $this->emp = Employee::create(['name' => 'زميلة العمل', 'status' => 'نشط', 'user_id' => $this->mate->id, 'dept' => 'تطوير', 'title' => 'محللة', 'phone' => '55512377', 'salary' => 733331, 'leave_bal' => 30]);
        Attendance::create(['emp_id' => $this->emp->id, 'date' => self::DAY, 'time_in' => '07:41', 'time_out' => '15:13', 'status' => 'حاضر', 'hours' => 7.53]);
        LeaveRequest::create(['emp_id' => $this->emp->id, 'type' => 'إجازة مرضية', 'date_from' => '2026-08-25', 'date_to' => self::OFF, 'days' => 2, 'status' => 'معتمد', 'reason' => 'سببٌ خاص']);
        $this->actingAs($this->mate);
        $this->report = WorkUpdate::create(['project_id' => $this->project->id, 'done' => 'نص التقرير المكتوم', 'problems' => 'عائق مكتوم', 'hours' => 6.37, 'work_date' => self::DAY]);
    }

    /** قارئٌ له ملفُّ موظّفٍ وحضورُ اليوم */
    private function manager(array $hide, array $flags = [], array $more = []): User
    {
        $u = $this->reader($hide, $flags, $more);
        $me = Employee::create(['name' => 'ملفُّ القارئ', 'status' => 'نشط', 'user_id' => $u->id]);
        Attendance::create(['emp_id' => $me->id, 'date' => self::DAY, 'time_in' => '06:52', 'time_out' => '14:58', 'status' => 'حاضر', 'hours' => 8.1]);

        return $u;
    }

    private static function mine(User $u): string
    {
        return (string) Employee::where('user_id', $u->id)->value('id');
    }

    public function test_hidden_attendance_is_masked_in_every_report_and_ones_own_day_stays(): void
    {
        $u = $this->manager(['attend' => ['in', 'out', 'hours', 'status']]);
        $sheet = '/reports/monthly/employee?month=2026-08&emp=';
        foreach (['/reports/daily', "/reports/daily/day?emp={$this->emp->id}", '/reports/monthly?month=2026-08', $sheet . $this->emp->id, '/workforce'] as $url) {
            $this->assertShows($this->seenBy($u, $url), ['07:41', '15:13', '>7.5<', 'لم يسجّل بعد', 'لا بيانات حضور'], ['محجوب'], $url);
        }
        foreach (['/reports/daily', $sheet . self::mine($u)] as $url) $this->assertShows($this->seenBy($u, $url), [], ['06:52', '14:58'], "$url عن نفسه");

        // والواجهتان: فراغٌ لا قيمة، بالعقد نفسه
        auth()->forgetGuards();
        $day = collect($this->getJson('/api/v1/reports/daily?date=' . self::DAY, ['Authorization' => 'Bearer ' . $this->apiToken($u)])->assertOk()->json('employees'))->keyBy('employee_id');
        $this->assertNull($day[$this->emp->id]['compliance']['time_in']);
        $this->assertNull($day[$this->emp->id]['compliance']['effective_status']);
        $this->assertStringStartsWith('06:52', $day[self::mine($u)]['compliance']['time_in']);

        // ومن يراه يراه كما كان
        $this->assertShows($this->seenBy($this->owner, '/reports/daily'), ['>محجوب<'], ['07:41', '15:13']);
    }

    public function test_the_exported_month_writes_masked_not_zero(): void
    {
        $u = $this->manager(['attend' => ['in', 'out', 'hours', 'status'], 'hr' => ['salary']], ['exp']);
        $this->assertShows($this->seenBy($u, '/reports/monthly/export?month=2026-08'), ['07:41', '15:13', '7.53'], ['محجوب', '06:52', 'زميلة العمل']);

        $row = collect(explode("\n", $this->seenBy($u, '/reports/monthly/export?month=2026-08&mode=payroll')))->first(fn ($l) => str_contains($l, 'زميلة العمل'));
        $cells = str_getcsv((string) $row, ',', '"', '');
        // أيامُ الحضور والساعاتُ والراتب «محجوب»، فلا يُبنى خصمٌ على صفر
        $this->assertSame(['محجوب', 'محجوب', 'محجوب'], [$cells[4], $cells[8], $cells[12]]);
        $this->assertStringContainsString('733331.000', $this->seenBy($this->owner, '/reports/monthly/export?month=2026-08&mode=payroll'));
    }

    public function test_whoever_cannot_see_leaves_is_not_told_that_a_colleague_is_absent(): void
    {
        $u = $this->reader(['leaves' => ['from', 'to', 'status', 'type']]);
        $this->assertShows($this->seenBy($u, '/reports/daily?date=' . self::OFF), ['إجازة', 'غائب'], ['محجوب', 'زميلة العمل']);
        $this->assertShows($this->seenBy($u, "/reports/daily/day?date=" . self::OFF . "&emp={$this->emp->id}"), ['إجازة', 'التقريرُ غيرُ مطلوبٍ'], [FieldMask::TEXT]);
        $row = collect(explode('</tr>', $this->seenBy($u, "/reports/monthly/employee?month=2026-08&emp={$this->emp->id}")))->first(fn ($l) => str_contains($l, self::OFF));
        $this->assertShows((string) $row, ['إجازة', 'غائب'], [FieldMask::TEXT], 'كشفُ الشهر:');

        $this->travelTo(self::OFF . ' 15:30:00');
        $this->assertShows($this->seenBy($u, '/workforce'), ['<h4>❌ غائب بلا عذر', '<h4>🏝️ في إجازة'], ['والإجازات محجوبة عن دورك', 'زميلة العمل']);
        $this->assertShows($this->seenBy($this->owner, '/workforce'), [], ['<h4>🏝️ في إجازة <b>1']);
    }

    public function test_hidden_report_fields_are_neither_read_nor_copied_into_an_issue(): void
    {
        $u = $this->manager(['updates' => ['done', 'problems', 'projectId', 'hours']]);
        foreach (["/reports/daily/day?emp={$this->emp->id}", '/reports/review?scope=all', '/reports/daily'] as $url) {
            $this->assertShows($this->seenBy($u, $url), ['نص التقرير المكتوم', 'عائق مكتوم', 'مشروع مكتوم', '6.4'], ['محجوب'], $url);
        }
        // ووقتُ التقديم يومُه هو يومُ التقرير
        $sent = $this->report->fresh()->submitted_at->format('m-d H:i');
        $this->assertShows($this->seenBy($this->manager([]), '/reports/review?scope=all'), [], [$sent]);
        $this->assertShows($this->seenBy($this->manager(['updates' => ['workDate']]), '/reports/review?scope=all'), [$sent], ['نص التقرير المكتوم', 'اليوم محجوب عن دورك']);
        // «حوّله إلى بلاغ» ينقل نصَّ العائق إلى سجلٍّ يراه غيرُه
        $this->actingAs($u)->post(route('reports.blocker.issue', $this->report->id))->assertForbidden();
        $this->assertSame(0, \App\Models\Issue::count());
        $this->actingAs($this->reader())->post(route('reports.blocker.issue', $this->report->id))->assertRedirect();
        $this->assertSame(1, \App\Models\Issue::count());
    }
}
