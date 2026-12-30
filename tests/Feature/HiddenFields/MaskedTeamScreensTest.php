<?php

namespace Tests\Feature\HiddenFields;

use App\Models\AiCommitment;
use App\Models\Employee;
use App\Models\FinDocument;
use App\Models\Idea;
use App\Models\Issue;
use App\Models\KeyResult;
use App\Models\Objective;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkUpdate;
use App\Support\Platform\Modules\FieldMask;
use App\Support\Workforce\ExecutionStats;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/** لوحاتُ الفريق: ما حُجب عن الدور لا يُقرأ رقماً ولا نسبةً ولا ترتيباً، ولا يُقال مكانَه صفرٌ ولا «لا يوجد» */
class MaskedTeamScreensTest extends TestCase
{
    use MasksReader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
    }

    private function person(array $more = []): Employee
    {
        return Employee::create($more + ['name' => 'زميلة العمل', 'status' => 'نشط', 'user_id' => $this->employee->id, 'dept' => 'قسم مكتوم', 'title' => 'مسمى مكتوم', 'phone' => '55512377', 'email' => 'hidden.mail@t.local']);
    }

    /* ───────── الأهداف ───────── */

    public function test_hidden_key_results_leave_no_ratio_on_the_boards_and_the_stored_progress_is_kept(): void
    {
        $o = Objective::create(['title' => 'هدف الفريق', 'level' => 'الشركة', 'status' => 'قيد التنفيذ', 'progress' => 0, 'date_start' => now()->subDays(30), 'due' => now()->subDays(3)]);
        // ٣٧٪ و٦١٪، والهدفُ وسطُهما ٤٩٪
        foreach ([['نتيجة أولى', 259, 700], ['نتيجة ثانية', 183, 300]] as [$t, $now, $target]) {
            KeyResult::create(['objective_id' => $o->id, 'title' => $t, 'start_value' => 0, 'target_value' => $target, 'current_value' => $now, 'weight' => 1, 'source' => 'manual']);
        }
        foreach ([['krs' => ['currentValue']], ['krs' => ['targetValue']], ['okrs' => ['progress']]] as $hide) {
            $u = $this->reader($hide, ['opsAnalytics']);
            $gone = ['49٪', '49%', ...(isset($hide['krs']) ? ['37٪', '37%', '61٪', '61%'] : [])];
            foreach (['/okrs', '/performance'] as $url) $this->assertShows($this->seenBy($u, $url), $gone, ['هدف الفريق', 'محجوب'], $url);
        }
        $blind = $this->reader(['krs' => ['objectiveId']]);
        $this->assertShows($this->seenBy($blind, '/okrs'), ['49٪', '37٪', 'نتيجة أولى', 'بلا نتائج'], ['نتائجُ هذا الهدف محجوبة عن دورك']);
        // وتحديثُ من لا يرى يحفظ الرقمَ كاملاً
        $this->actingAs($blind)->post(route('okrs.refresh'))->assertRedirect();
        $this->assertSame(49, (int) $o->fresh()->progress);
        $this->assertShows($this->seenBy($this->owner, '/okrs'), [], ['37٪', '49٪', 'فات موعدَه']);
    }

    public function test_an_objective_with_a_hidden_deadline_is_not_called_late(): void
    {
        $o = Objective::create(['title' => 'هدف فات موعده', 'level' => 'الشركة', 'status' => 'قيد التنفيذ', 'date_start' => now()->subDays(30), 'due' => now()->subDays(3)]);
        KeyResult::create(['objective_id' => $o->id, 'title' => 'نتيجة', 'start_value' => 0, 'target_value' => 100, 'current_value' => 50, 'weight' => 1, 'source' => 'manual']);
        $this->assertSame(1, $this->actingAs($this->owner)->get('/okrs')->original->getData()['b']['overdue']);
        $html = $this->seenBy($u = $this->reader(['okrs' => ['due']]), '/okrs');
        $this->assertShows($html, [now()->subDays(3)->toDateString(), 'bdg bad">فات موعدَه', 'متأخر 3 يوماً'], ['الإيقاع محجوب عن دورك']);
        $this->assertNull($this->actingAs($u)->get('/okrs')->original->getData()['b']['overdue']);
    }

    /* ───────── الأداء ───────── */

    public function test_performance_never_adds_two_currencies_and_masks_hidden_money(): void
    {
        $this->travelTo(now()->setDay(20)->setTime(12, 0));
        foreach ([[410000, 'د.ك'], [277000, 'دولار']] as [$t, $cur]) {
            FinDocument::create(['doc_no' => "INV-$t", 'kind' => 'فاتورة مبيعات', 'total' => $t, 'currency' => $cur, 'date' => now()->subDays(5)->toDateString(), 'state' => 'مرسلة', 'partner' => 'شريك']);
        }
        $this->assertShows($this->seenBy($this->owner, '/performance'), ['687,000'], ['410,000', '277,000']);
        foreach (['total', 'currency', 'kind'] as $k) {
            $this->assertShows($this->seenBy($this->reader(['fin' => [$k]], ['finAnalytics', 'opsAnalytics', 'monitor']), '/performance'), ['410,000', '277,000', '687,000'], ['محجوب عن دورك'], $k);
        }
    }

    public function test_execution_numbers_of_hidden_fields_are_null_not_zero(): void
    {
        $this->person();
        Task::create(['title' => 'مهمة', 'assignee_id' => $this->employee->id, 'status' => 'قيد التنفيذ', 'due' => now()->subDays(2)]);
        $range = \App\Support\Platform\TimeRange::fromRequest(null, '30d');
        $full = ExecutionStats::org($range, $this->reader());
        $this->assertSame(1, $full['overdue']);
        $x = ExecutionStats::org($range, $this->reader(['tasks' => ['status'], 'hr' => ['dept']]));
        $this->assertNull($x['overdue']);
        $this->assertNull($x['completed']);
        $this->assertNull($x['departments'], 'لوحُ الأقسام بلا قسم');
        $u = $this->reader(['tasks' => ['status'], 'hr' => ['dept'], 'tickets' => ['status']], ['opsAnalytics', 'monitor', 'hrAnalytics']);
        $this->assertShows($this->seenBy($u, '/workforce/overview'), ['قسم مكتوم'], ['محجوب', 'قسمُ الموظف محجوب عن دورك']);
    }

    /* ───────── الابتكار ───────── */

    public function test_hidden_idea_scores_do_not_leak_through_the_order_and_a_hidden_text_is_not_promoted(): void
    {
        foreach ([['فكرة ضعيفة', 1, 0], ['فكرة قوية', 9, 1]] as [$t, $n, $min]) {
            $i = Idea::create(['title' => $t, 'status' => 'معتمدة', 'impact' => $n, 'confidence' => $n, 'ease' => $n, 'problem' => 'مشكلة مكتومة']);
            $i->forceFill(['created_at' => now()->subMinutes($min)])->saveQuietly();
        }
        $order = fn (string $h) => mb_strpos($h, 'فكرة قوية') < mb_strpos($h, 'فكرة ضعيفة');
        $this->assertTrue($order($this->seenBy($this->owner, '/innovation')), 'الأعلى درجةً أولاً لمن يراها');
        $html = $this->seenBy($this->reader(['ideas' => ['impact']]), '/innovation');
        $this->assertFalse($order($html), 'ومن حُجبت عنه يقرأ الأحدثَ أولاً');
        $this->assertShows($html, ['729'], ['درجة ICE محجوبة عن دورك']);

        $idea = Idea::where('title', 'فكرة قوية')->firstOrFail();
        $u = $this->reader(['ideas' => ['problem']]);
        $this->assertShows($this->seenBy($u, '/innovation'), ['مشكلة مكتومة']);
        $this->actingAs($u)->post(route('ideas.promote', $idea->id))->assertForbidden();
        $this->assertSame(0, Project::count());
        $this->actingAs($this->reader())->post(route('ideas.promote', $idea->id))->assertRedirect();
        $this->assertSame(1, Project::count());
    }

    /* ───────── الدليل والحسابات ───────── */

    public function test_the_directory_and_account_screens_mask_the_file(): void
    {
        $this->person();
        $u = $this->reader(['hr' => ['dept', 'title', 'phone', 'email', 'status']], ['users', 'hrAnalytics']);
        $this->assertShows($this->seenBy($u, '/team'), ['قسم مكتوم', 'مسمى مكتوم', '55512377', 'hidden.mail', 'بلا مسمّى', 'بلا قسم'], ['زميلة العمل', 'محجوب']);
        $this->assertShows($this->seenBy($u, '/staff'), ['قسم مكتوم', 'hidden.mail'], ['محجوب']);
        $this->assertShows($this->seenBy($this->owner, '/team'), [], ['قسم مكتوم', 'مسمى مكتوم']);
    }

    public function test_hidden_account_fields_stay_as_they_were_after_a_save(): void
    {
        $mate = $this->employee;
        $mate->forceFill(['email' => 'mate.hidden@t.local', 'phone' => '+96555512377', 'job_title' => 'مسمى الحساب', 'allowed_ips' => '10.9.8.7'])->save();
        $u = $this->reader(['users' => ['email', 'phone', 'title', 'allowedIp', 'roleId', 'status']], ['users']);
        $this->assertShows($this->seenBy($u, '/admin/users'), ['mate.hidden', $mate->role->name . '</p>'], ['البريد محجوب عن دورك']);
        $this->assertShows($this->seenBy($u, "/admin/users/{$mate->id}/edit"), ['mate.hidden', '55512377', 'مسمى الحساب', '10.9.8.7'], ['محجوب عن دورك']);
        // والتصفيةُ بالمحجوب لا تكشفه
        $all = substr_count($this->seenBy($u, '/admin/users'), 'البريد محجوب عن دورك');
        foreach (['?role=' . $mate->role_id, '?status=' . rawurlencode('موقوف'), '?q=mate.hidden'] as $i => $q) {
            $this->assertSame($i === 2 ? 0 : $all, substr_count($this->seenBy($u, '/admin/users' . $q), 'البريد محجوب عن دورك'), $q);
        }
        $this->actingAs($u)->put("/admin/users/{$mate->id}", ['name' => 'اسمٌ جديد'])->assertSessionHasNoErrors()->assertRedirect();
        $now = $mate->fresh();
        $this->assertSame(['اسمٌ جديد', 'mate.hidden@t.local', '+96555512377', 'مسمى الحساب', '10.9.8.7', $mate->role_id, 'نشط'],
            [$now->name, $now->email, $now->phone, $now->job_title, $now->allowed_ips, $now->role_id, $now->status]);
    }

    /* ───────── المتابعات وصحّة المشروع ───────── */

    public function test_a_followup_built_on_a_hidden_report_shows_neither_its_text_nor_its_dates(): void
    {
        $boss = $this->reader(['updates' => ['doing', 'workDate']]);
        $this->person(['manager_id' => $boss->id]);
        AiCommitment::create(['user_id' => $this->employee->id, 'what' => 'التزامٌ مكتوم', 'quote' => 'قولٌ مكتوم', 'source_module' => 'updates', 'source_id' => (string) \Illuminate\Support\Str::uuid(),
            'said_on' => now()->subDays(9)->toDateString(), 'due_on' => now()->subDays(5)->toDateString(), 'status' => 'open', 'dedupe' => 'w1']);
        $this->assertShows($this->seenBy($boss, '/followups/team'), ['مكتوم', now()->subDays(5)->toDateString(), now()->subDays(9)->toDateString(), 'يوماً تأخّراً'], ['محجوب عن دورك']);
    }

    public function test_a_project_with_every_factor_hidden_is_not_called_failing(): void
    {
        $p = Project::create(['name' => 'مشروع', 'status' => 'قيد التنفيذ', 'start' => now()->subDays(20), 'target' => now()->addDays(20), 'progress' => 40]);
        Task::create(['title' => 'مهمة', 'project_id' => $p->id, 'status' => 'قيد التنفيذ', 'due' => now()->subDays(2)]);
        Issue::create(['title' => 'بلاغ', 'project_id' => $p->id, 'status' => 'مفتوح', 'severity' => 'حرج']);
        $all = array_fill_keys(array_keys(hub_modules()), '*');
        $h = hub_project_health_for($this->reader($all), $p->id);
        $this->assertNull($h['score']);
        $this->assertSame(FieldMask::TEXT, $h['label']);
        $this->assertNotNull(hub_project_health_for($this->reader(), $p->id)['score']);
    }
}
