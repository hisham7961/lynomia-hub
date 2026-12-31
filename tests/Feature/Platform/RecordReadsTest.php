<?php

namespace Tests\Feature\Platform;

use App\Console\Commands\HubBackup;
use App\Models\Attachment;
use App\Models\Attendance;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\ClientMembership;
use App\Models\Company;
use App\Models\Contract;
use App\Models\ContractObligation;
use App\Models\Employee;
use App\Models\FinDocument;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\Project;
use App\Models\Purchase;
use App\Models\Quote;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Models\VaultSecret;
use App\Models\WorkUpdate;
use App\Support\Access\RecordReads;
use App\Support\Ai\Ask\AskTools;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\Settings;
use App\Support\Workforce\TeamDirectory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Support\MakesApprovals;
use Tests\TestCase;

/** **من قرأ السجلَّ الحساس** (D-032): قيدٌ لكلِّ شخصٍ وسجلٍّ في الساعة من كلِّ باب، بلا قيمة، ولمن يحقُّ له وحده */
class RecordReadsTest extends TestCase
{
    use InteractsWithMobileAuth, MakesApprovals;

    private const SALARY = 731904;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo(now()->addHour()->startOfHour()->addMinutes(5));      // بعد الآن: رمزُ الجوال يُقاس بساعة الجهاز
        // الراتبُ و IBAN خلف مفتاحهما، والموظفةُ والمشاهدُ يحملانه هنا كي يُختبر الحجبُ بقاعدته لا بغيابه
        foreach ([$this->employee, $this->viewer] as $u) {
            $m = $u->role->matrix;
            $m['hr']['fieldsec'] = 1;
            $u->role->forceFill(['matrix' => $m])->save();
        }
    }

    // ── الافتراضُ سلوكُ اليوم ──

    public function test_nothing_is_recorded_until_a_module_is_chosen(): void
    {
        $e = $this->staff();
        $asked = [];
        DB::listen(function ($q) use (&$asked) { if (str_contains($q->sql, 'record_reads')) $asked[] = $q->sql; });

        $this->actingAs($this->owner)->get(route('m.show', ['hr', $e->id]))->assertOk()->assertDontSee('من قرأ هذا السجل');
        $this->get(route('m.index', 'hr'))->assertOk();
        $this->withToken($this->apiToken($this->owner))->getJson('/api/v1/hr/' . $e->id)->assertOk();
        AskTools::run('hub_record', ['module' => 'hr', 'id' => $e->id], $this->owner);

        $this->assertSame([], $asked, 'لا كتابةَ ولا استعلامَ ما لم تُختر وحدة');
        $this->assertSame(0, DB::table('record_reads')->count());
        $this->assertNull(RecordReads::of($this->owner, 'hr', $e->id));
    }

    public function test_only_the_chosen_module_is_recorded(): void
    {
        $e = $this->staff();
        $b = BankAccount::create(['name' => 'صندوق']);
        RecordReads::track(['banks'], 365);

        $this->actingAs($this->owner)->get(route('m.show', ['hr', $e->id]))->assertOk();
        $this->get(route('m.show', ['banks', $b->id]))->assertOk();

        $this->assertSame([$b->id], DB::table('record_reads')->pluck('record_id')->all());
    }

    // ── مرّةً في الساعة ──

    public function test_one_entry_for_a_person_and_a_record_in_the_hour(): void
    {
        $e = $this->staff();
        RecordReads::track(['hr'], 365);

        $this->actingAs($this->employee)->get(route('m.show', ['hr', $e->id]))->assertOk();
        $this->travel(20)->minutes();
        $this->get(route('m.show', ['hr', $e->id]))->assertOk();
        $this->get(route('m.index', 'hr'))->assertOk();
        $one = $this->entries();
        $this->assertCount(1, $one);
        $this->assertSame('page,list', $one[0]->doors, 'والبابُ الثاني يُضاف إلى القيد نفسِه');
        $this->assertSame(5, (int) substr($one[0]->first_at, 14, 2), 'والوقتُ وقتُ القراءة الأولى');

        $this->actingAs($this->viewer)->get(route('m.show', ['hr', $e->id]))->assertOk();
        $this->assertCount(2, $this->entries(), 'وللشخص الآخر قيدُه');

        $this->travel(1)->hours();
        $this->actingAs($this->employee)->get(route('m.show', ['hr', $e->id]))->assertOk();
        $this->assertCount(3, $this->entries(), 'وللساعة التالية قيدُها');
        $this->assertSame([$this->employee->id, $this->viewer->id, $this->employee->id], $this->entries()->pluck('user_id')->all());
    }

    public function test_a_request_that_lost_the_race_adds_to_the_entry_instead_of_failing(): void
    {
        $e = $this->staff();
        RecordReads::track(['hr'], 365);
        // طلبٌ موازٍ للشخص نفسِه يسبق بين قراءة القيود وإدراجها
        $done = false;
        DB::listen(function ($q) use (&$done, $e) {
            if ($done || ! preg_match('/^select .*doors.* from .record_reads. where/', $q->sql)) return;
            $done = true;
            DB::table('record_reads')->insert(['user_id' => $this->employee->id, 'module' => 'hr', 'record_id' => $e->id,
                'read_hour' => now()->startOfHour(), 'first_at' => now(), 'doors' => 'list', 'fields' => '["name"]']);
        });

        $this->actingAs($this->employee)->get(route('m.show', ['hr', $e->id]))->assertOk();

        $this->assertTrue($done);
        $this->assertCount(1, $this->entries());
        $this->assertSame('page,list', $this->entries()[0]->doors);
        $this->assertContains('salary', json_decode($this->entries()[0]->fields, true));
    }

    // ── الأبواب ──

    public function test_every_door_of_the_web_is_recorded(): void
    {
        $e = $this->staff();
        $t = $this->aTask();
        $v = VaultSecret::create(['title' => 'مفتاح', 'secret_cipher' => 'k-998877665']);
        $q = Quote::create(['title' => 'عرض', 'status' => 'مسودة']);
        $p = Purchase::create(['doc_no' => 'PO-1', 'items' => 'أوراق']);
        $file = $this->attach('hr', $e->id);
        RecordReads::track(['hr', 'tasks', 'vault', 'quotes', 'purchases'], 365);
        $this->actingAs($this->owner);

        foreach ([
            ['page', $e->id, fn () => $this->get(route('m.show', ['hr', $e->id]))],
            ['page', $e->id, fn () => $this->get(route('portal.employee', $e->id))],
            ['form', $e->id, fn () => $this->get(route('m.edit', ['hr', $e->id]))],
            ['form', $e->id, fn () => $this->get(route('m.create', ['hr', 'from' => $e->id]))],
            ['list', $e->id, fn () => $this->get(route('m.index', 'hr'))],
            ['list', $t->id, fn () => $this->get(route('m.board', 'tasks'))],
            ['export', $e->id, fn () => $this->get(route('m.export', 'hr'))],
            ['print', $q->id, fn () => $this->get(route('quotes.doc', $q->id))],
            ['print', $p->id, fn () => $this->get(route('purchases.doc', $p->id))],
            ['file', $e->id, fn () => $this->get(route('att.dl', $file->id))],
            ['reveal', $v->id, fn () => $this->post(route('m.secret', ['vault', $v->id, 'secret']))],
        ] as $i => [$door, $id, $open]) {
            DB::table('record_reads')->delete();
            $this->assertLessThan(300, $open()->getStatusCode(), "$i $door");
            $row = $this->entries()->firstWhere('record_id', $id);
            $this->assertNotNull($row, "$i: بابُ «{$door}» لا يُسجَّل");
            $this->assertSame($door, $row->doors, (string) $i);
            $this->assertSame($this->owner->id, $row->user_id);
        }
    }

    /** شاشاتٌ خارج وحدتها تعرض الراتبَ وقيمةَ العقد ونصَّ التقرير: كانت تُقرأ منها ويُقال إن أحداً لم يقرأ السجل */
    public function test_the_other_screens_that_show_the_values_are_doors_too(): void
    {
        $e = $this->staff(['status' => 'نشط', 'user_id' => $this->employee->id]);
        $p = Project::create(['name' => 'منصّة', 'status' => 'قيد التنفيذ', 'budget' => 5000, 'cost' => 1200]);
        // آخرُ يومٍ في الشهر يسقط من مدى SQLite (تاريخٌ محفوظٌ بساعته)، فيُختار ما قبله
        $at = now()->isLastOfMonth() ? now()->subDay() : now();
        [$day, $month] = [$at->toDateString(), $at->format('Y-m')];
        $w = WorkUpdate::create(['work_date' => $day, 'done' => 'نقلُ الحساب', 'problems' => 'تأخّر المورّد', 'hours' => 3, 'project_id' => $p->id, 'submitted_at' => now()]);
        $w->forceFill(['created_by' => $this->employee->id])->save();
        $a = Attendance::create(['emp_id' => $e->id, 'date' => $day, 'time_in' => '08:00', 'time_out' => '15:00', 'hours' => 7, 'status' => 'حاضر']);
        $c = Contract::create(['title' => 'عقدُ الصيانة', 'type' => 'عقد عميل', 'status' => 'ساري', 'party' => 'المورّد', 'value' => 9000, 'currency' => 'د.ك', 'date_end' => now()->addDays(20)]);
        $r = Contract::create(['title' => 'عقدٌ يُجدَّد', 'type' => 'عقد عميل', 'status' => 'قيد التجديد', 'value' => 100, 'date_end' => now()->addYear()]);
        $o = ContractObligation::create(['title' => 'تسليم', 'contract_id' => $c->id, 'due' => now()->addDays(5), 'amount' => 70, 'status' => 'قائم']);
        $pay = PayrollRun::create(['name' => 'مسيّرُ الشهر', 'month' => $month, 'status' => 'مسودة']);
        PayrollLine::create(['run_id' => $pay->id, 'emp_id' => $e->id, 'base' => self::SALARY, 'allow' => 50, 'net' => self::SALARY + 50]);
        RecordReads::track(['hr', 'projects', 'updates', 'attend', 'contracts', 'obligations'], 365);
        $this->actingAs($this->owner);
        $stamps = ['date', 'empId', 'hours', 'in', 'out', 'status'];
        $entry = ['done', 'hours', 'progress', 'projectId', 'taskId', 'workDate'];

        foreach ([
            [route('team'), 'team', ['hr' => [$e->id => ['dept', 'name', 'salary', 'title']]]],
            [route('legal'), 'legal', ['contracts' => [$c->id => ['currency', 'end', 'party', 'renewal', 'title', 'type', 'value'], $r->id => ['doc_no', 'status', 'title']],
                'obligations' => [$o->id => ['amount', 'currency', 'due', 'ownerId', 'status', 'title']]]],
            [route('reports.review'), 'reports', ['updates' => [$w->id => $entry]]],
            [route('reports.day', ['emp' => $e->id, 'date' => $day]), 'reports', ['attend' => [$a->id => $stamps],
                'updates' => [$w->id => ['doing', 'done', 'hours', 'next', 'problems', 'progress', 'projectId', 'taskId', 'workDate']]]],
            [route('reports.projects.show', $p->id), 'reports', ['updates' => [$w->id => ['doing', 'done', 'hours', 'needs', 'next', 'problems', 'progress', 'projectId', 'workDate']]]],
            [route('reports.monthly.employee', ['emp' => $e->id, 'month' => $month]), 'reports', ['attend' => [$a->id => $stamps]]],
            [route('reports.monthly.export', ['month' => $month]), 'export', ['attend' => [$a->id => $stamps]]],
            [route('reports.monthly.export', ['month' => $month, 'mode' => 'payroll']), 'export', ['hr' => [$e->id => ['dept', 'name', 'salary']]]],
            [route('m.show', ['payroll', $pay->id]), 'payroll', ['hr' => [$e->id => ['allow', 'name', 'salary']]]],
            [route('costs.index'), 'costs', ['projects' => [$p->id => ['cost', 'name', 'status']]]],
            [route('costs.index', ['p' => $p->id]), 'costs', ['projects' => [$p->id => ['budget', 'cost', 'name']]]],
        ] as [$url, $door, $want]) {
            DB::table('record_reads')->delete();
            $res = $this->get($url)->assertOk();
            if ($door === 'export') $res->streamedContent();
            $got = [];
            foreach ($this->entries() as $row) {
                $this->assertSame([$door, $this->owner->id], [$row->doors, $row->user_id], $url);
                $got[$row->module][$row->record_id] = json_decode($row->fields, true);
            }
            $this->assertEquals($want, $got, $url);
        }

        // والجوال: طابورُ المراجعة، وردُّ المراجعة نفسُه يعيد نصَّ التقرير
        $h = $this->phone($this->owner);
        foreach ([fn () => $this->withHeaders($h)->getJson('/api/mobile/v1/reports/daily?scope=team&date=' . $day),
            fn () => $this->withHeaders($h)->postJson("/api/mobile/v1/reports/daily/{$w->id}/review", ['action' => 'accept'])] as $i => $ask) {
            DB::table('record_reads')->delete();
            $ask()->assertOk()->assertSee('نقلُ الحساب', false);
            $this->assertSame([[$w->id, 'mobile']], $this->entries()->map(fn ($x) => [$x->record_id, $x->doors])->all(), (string) $i);
            $this->assertContains('done', json_decode($this->entries()[0]->fields, true));
        }
    }

    /** المحاسبُ بلا وحدة الموظفين يرى الرواتبَ في المسيّر، وحاملُ راية المالية يرى التكلفةَ بلا وحدة المشاريع: يُكتب ما عرضته الصفحة، لا أكثرَ ولا أقلّ */
    public function test_a_screen_with_its_own_gate_names_what_it_showed(): void
    {
        $e = $this->staff();
        $p = Project::create(['name' => 'منصّة', 'status' => 'قيد التنفيذ', 'budget' => 51379, 'cost' => 12431]);
        $pay = PayrollRun::create(['name' => 'مسيّر', 'month' => now()->format('Y-m'), 'status' => 'مسودة']);
        PayrollLine::create(['run_id' => $pay->id, 'emp_id' => $e->id, 'base' => self::SALARY, 'net' => self::SALARY]);
        RecordReads::track(['hr', 'projects'], 365);
        $m = $this->viewer->role->matrix;
        unset($m['projects'], $m['hr']['fieldsec']);
        $this->viewer->role->forceFill(['matrix' => $m, 'flags' => ['monitor' => 1]])->save();
        $this->assertSame('hide', hub_field_mode($this->viewer->fresh(), 'hr', 'salary'), 'المقدّمة: الراتبُ محجوبٌ عنه في وحدته');
        $said = function (string $url, string $id, array $values): array {
            DB::table('record_reads')->delete();
            $page = (string) $this->actingAs($this->viewer->fresh())->get($url)->assertOk()->getContent();
            $fields = json_decode((string) $this->entries()->firstWhere('record_id', $id)?->fields, true);
            foreach ($values as $field => $n) $this->assertSame(str_contains($page, number_format($n)), in_array($field, $fields, true), "$url $field");

            return $fields;
        };
        $sheet = route('m.show', ['payroll', $pay->id]);

        $this->assertContains('salary', $said($sheet, $e->id, ['salary' => self::SALARY]));
        $said(route('costs.index', ['p' => $p->id]), $p->id, ['budget' => 51379, 'cost' => 12431]);
        $said(route('costs.index'), $p->id, ['cost' => 12431]);

        // ومن حُجب عنه مبلغُ المسيّر كذلك
        $this->viewer->role->update(['field_rules' => ['payroll' => ['total' => 'hide', 'currency' => 'hide']]]);
        $said($sheet, $e->id, ['salary' => self::SALARY]);
    }

    /** دليلُ الفريق: القيدُ لمن عُرض من ملفّه ما يُحجب، لا لكلِّ من ذُكر اسمُه. والصفحةُ المحفوظة قراءةٌ كذلك */
    public function test_the_directory_records_those_whose_file_it_shows(): void
    {
        $paid = $this->staff();
        $soon = $this->staff(['name' => 'منى', 'salary' => null, 'pass_exp' => now()->addDays(20)]);
        $id = $this->staff(['name' => 'هدى', 'salary' => null, 'iqama_exp' => now()->addDays(10)]);
        $this->staff(['name' => 'علي', 'salary' => null, 'pass_exp' => now()->addYear()]);
        RecordReads::track(['hr'], 365);
        $got = fn () => $this->entries()->mapWithKeys(fn ($r) => [$r->record_id => json_decode($r->fields, true)])->all();
        $all = [$paid->id => ['dept', 'name', 'salary', 'title'], $soon->id => ['dept', 'name', 'passExp', 'title'], $id->id => ['dept', 'iqamaExp', 'name', 'title']];

        $this->actingAs($this->viewer)->get(route('team'))->assertOk()->assertSee('علي');
        $this->assertEquals($all, $got());
        DB::table('record_reads')->delete();
        $n = 0;
        DB::listen(function ($q) use (&$n) { if (str_contains($q->sql, 'from "employees"') || str_contains($q->sql, 'from `employees`')) $n++; });
        $this->get(route('team'))->assertOk();
        $this->assertSame(0, $n, 'المقدّمة: الصفحةُ من الخبيئة');
        $this->assertEquals($all, $got());

        // الجوالُ لا يعرض الراتب: قيدُه لأصحاب التنبيهات وحدهم
        $h = $this->phone($this->viewer);
        DB::table('record_reads')->delete();
        $this->withHeaders($h)->getJson('/api/mobile/v1/ops/team')->assertOk();
        $this->assertEquals([$soon->id => $all[$soon->id], $id->id => $all[$id->id]], $got());

        // ومن حُجب عنه الراتبُ والجوازُ لا يُكتب أنه رآهما، ولا قيدَ لمن لم يُعرض منه إلا اسمُه
        $this->flushHeaders();
        $this->viewer->role->update(['field_rules' => ['hr' => ['salary' => 'hide', 'passExp' => 'hide']]]);
        DB::table('record_reads')->delete();
        $this->actingAs($this->viewer->fresh())->get(route('team', ['fresh' => 1]))->assertOk()->assertSee('سارة');
        $this->assertEquals([$id->id => $all[$id->id]], $got());

        // وقربُ الإقامة على بطاقة صاحبها ولو لم يسعه شريطُ «ما يستحق التفاتاً»
        $many = [$id->id];
        foreach (range(1, TeamDirectory::ALERTS_SHOWN + 1) as $i) $many[] = $this->staff(['name' => 'موظف ' . $i, 'salary' => null, 'iqama_exp' => now()->addDays(10)])->id;
        DB::table('record_reads')->delete();
        $this->get(route('team', ['fresh' => 1]))->assertOk();
        $this->assertEqualsCanonicalizing($many, array_keys($got()));
    }

    /** خلوُّ السجلّ ليس نفياً: يُقال ما سُجّل وما لا يُسجَّل، في كلِّ موضعٍ يُقرأ منه */
    public function test_an_empty_log_never_says_no_one_saw_the_record(): void
    {
        $e = $this->staff();
        RecordReads::track(['hr'], 365);
        $text = fn (string $url) => html_entity_decode(strip_tags((string) $this->actingAs($this->owner)->get($url)->assertOk()->getContent()));

        $page = $text(route('m.show', ['hr', $e->id]));
        $this->assertStringContainsString('لم تُسجَّل له قراءةٌ قبل قراءتك هذه', $page);
        $this->assertStringNotContainsString('لم يقرأه أحد', $page);
        $this->assertStringContainsString('ولا يُسجَّل ' . RecordReads::GAPS, $page);
        $this->assertStringContainsString(RecordReads::GAPS, $text(route('m.show', ['hr', $e->id])), 'ويبقى القولُ حين يكون فيه قرّاء');

        $this->assertLessThanOrEqual(120, strlen(implode(',', array_keys(RecordReads::DOORS))), 'الأبوابُ كلُّها في عمودٍ عرضُه 120');
        $page = $text(route('audit.coverage'));
        $this->assertStringContainsString(RecordReads::GAPS, $page);
        foreach (RecordReads::DOORS as $door) $this->assertStringContainsString($door, $page);
        $this->assertStringContainsString('ولا يشمل ما يظهر من السجل في اللوحات والملخّصات والبحث والقوائم التي تجمع أكثر من وحدة، ولا اسمَه داخل سجلٍّ آخر',
            (string) config('hub_settings')['internal']['audit.read_modules']['why']);

        $h = $this->phone($this->owner);
        $this->withHeaders($h)->getJson('/api/mobile/v1/hr/' . $e->id . '/reads')->assertOk()
            ->assertJsonPath('data.not_recorded', 'ولا يُسجَّل ' . RecordReads::GAPS . '.');
    }

    public function test_the_phone_the_api_and_ask_are_recorded(): void
    {
        $e = $this->staff();
        RecordReads::track(['hr', 'tasks'], 365);
        $t = $this->aTask();
        $phone = $this->phone($this->owner);
        $key = $this->apiToken($this->owner);

        foreach ([
            ['mobile', $e->id, fn () => $this->getJson('/api/mobile/v1/hr/' . $e->id, $phone)],
            ['mobile', $e->id, fn () => $this->getJson('/api/mobile/v1/hr', $phone)],
            ['mobile', $t->id, fn () => $this->getJson('/api/mobile/v1/sync/tasks', $phone)],
            ['api', $e->id, fn () => $this->getJson('/api/v1/hr/' . $e->id, ['Authorization' => 'Bearer ' . $key])],
            ['api', $e->id, fn () => $this->getJson('/api/v1/hr', ['Authorization' => 'Bearer ' . $key])],
            ['api', $e->id, fn () => $this->getJson('/api/v1/metrics/hr/' . $e->id, ['Authorization' => 'Bearer ' . $key])],
        ] as $i => [$door, $id, $open]) {
            DB::table('record_reads')->delete();
            $this->app['auth']->forgetGuards();
            $open()->assertOk();
            $row = $this->entries()->firstWhere('record_id', $id);
            $this->assertSame($door, $row?->doors, "$i: بابُ «{$door}» لا يُسجَّل");
        }

        // أداةُ «اسأل Hub» تعمل داخل بثٍّ لا يعود إلى الوسائط: قيدُها يُكتب لحظتَها
        foreach (['hub_record' => ['id' => $e->id], 'hub_list' => []] as $tool => $args) {
            DB::table('record_reads')->delete();
            $this->assertTrue(AskTools::run($tool, ['module' => 'hr'] + $args, $this->owner)['ok']);
            $this->assertSame(['ask'], $this->entries()->pluck('doors')->all(), $tool);
        }
    }

    public function test_the_page_of_a_request_on_a_record_reads_that_record(): void
    {
        $this->hubSetting('sec.approve_edits', '1');
        $t = $this->aTask();
        $approver = $this->approver('chief@test.local');
        RecordReads::track(['tasks'], 365);
        $ap = $this->protectedEdit($this->employee, $t, ['title' => 'عنوانٌ جديد']);
        DB::table('record_reads')->delete();

        $this->actingAs($approver)->get(route('m.show', ['approvals', $ap->id]))->assertOk();

        $row = $this->entries()->firstWhere('record_id', $t->id);
        $this->assertSame('approval', $row?->doors);
        $this->assertSame(['title'], json_decode($row->fields, true), 'ما عُرض منه في الفرق وحده');
    }

    public function test_the_audit_log_shows_values_so_it_is_a_door(): void
    {
        $e = $this->staff();
        $this->actingAs($this->owner);
        $e->update(['title' => 'مديرة']);
        $log = DB::table('audits')->where('record_id', $e->id)->where('action', 'تعديل')->orderByDesc('id')->value('id');
        RecordReads::track(['hr'], 365);
        $this->travel(1)->minutes();

        $this->get(route('audit.index'))->assertOk();
        $this->assertSame('audit', $this->entries()->firstWhere('record_id', $e->id)?->doors);

        DB::table('record_reads')->delete();
        $this->get(route('audit.show', $log))->assertOk();
        $this->assertSame('audit', $this->entries()->firstWhere('record_id', $e->id)?->doors);
    }

    public function test_a_client_reading_from_the_portal_is_recorded(): void
    {
        $mine = Client::create(['name' => 'عميل ألف']);
        $other = Client::create(['name' => 'عميل باء']);
        $u = User::create(['name' => 'مندوبة ألف', 'email' => 'a@ext.local', 'password' => 'Secret!2026x', 'status' => 'نشط',
            'password_changed_at' => now(), 'account_type' => 'client']);
        ClientMembership::create(['client_id' => $mine->id, 'user_id' => $u->id, 'role' => 'owner', 'status' => 'active', 'activated_at' => now()]);
        [$a, $b] = array_map(fn ($c) => FinDocument::create(['doc_no' => 'INV-' . $c->name, 'kind' => 'فاتورة مبيعات',
            'client_id' => $c->id, 'total' => 1500, 'paid' => 500, 'state' => 'مرسلة']), [$mine, $other]);
        RecordReads::track(['fin'], 365);

        $this->actingAs($u)->get(route('portal.invoices'))->assertOk();
        $this->assertSame([$a->id], $this->entries()->pluck('record_id')->all(), 'ما عُرض عليه لا كلُّ الجدول');
        $this->assertSame('portal', $this->entries()[0]->doors);

        DB::table('record_reads')->delete();
        $this->get(route('portal.invoice', $b->id))->assertNotFound();
        $this->assertCount(0, $this->entries());

        $this->getJson('/api/mobile/v1/portal/invoices/' . $a->id, $this->phone($u))->assertOk();
        $this->assertSame(['portal'], $this->entries()->pluck('doors')->all());
    }

    // ── ما يُكتب ──

    public function test_an_entry_names_the_fields_and_never_holds_a_value(): void
    {
        $e = $this->staff();
        RecordReads::track(['hr'], 365);
        $this->actingAs($this->owner)->get(route('m.show', ['hr', $e->id]))->assertOk();
        $this->withToken($this->apiToken($this->owner))->getJson('/api/v1/hr/' . $e->id)->assertOk();

        $row = $this->entries()[0];
        $this->assertContains('salary', json_decode($row->fields, true));
        foreach ((array) $row as $v) {
            $this->assertStringNotContainsString((string) self::SALARY, (string) $v);
            $this->assertStringNotContainsString('سارة', (string) $v);
        }
    }

    public function test_what_was_hidden_from_the_reader_is_not_claimed_as_read(): void
    {
        $e = $this->staff();
        $v = VaultSecret::create(['title' => 'مفتاح', 'secret_cipher' => 'k-998877665']);
        RecordReads::track(['hr', 'vault'], 365);
        $this->employee->role->forceFill(['field_rules' => ['hr' => ['salary' => 'hide']]])->save();

        $this->actingAs($this->employee->fresh())->get(route('m.show', ['hr', $e->id]))->assertOk();
        $saw = json_decode($this->entries()[0]->fields, true);
        $this->assertContains('iban', $saw);
        $this->assertNotContains('salary', $saw, 'حُجب عنه الراتبُ فلم يقرأه');

        // والسرُّ يُرسم نقاطاً في الصفحة، ولا يُقرأ إلا بكشفه
        DB::table('record_reads')->delete();
        $this->actingAs($this->owner)->get(route('m.show', ['vault', $v->id]))->assertOk();
        $this->assertNotContains('secret', json_decode($this->entries()[0]->fields, true));
        $this->post(route('m.secret', ['vault', $v->id, 'secret']))->assertOk();
        $this->assertContains('secret', json_decode($this->entries()[0]->fields, true));
        $this->assertSame('page,reveal', $this->entries()[0]->doors);
    }

    public function test_an_api_reader_who_picks_fields_read_only_those(): void
    {
        $e = $this->staff();
        RecordReads::track(['hr'], 365);

        $this->withToken($this->apiToken($this->owner))->getJson('/api/v1/hr/' . $e->id . '?fields=name,dept')->assertOk();

        $this->assertSame(['dept', 'name'], json_decode($this->entries()[0]->fields, true));
    }

    public function test_a_page_that_did_not_open_was_not_read(): void
    {
        [$a, $b] = [Company::create(['name_ar' => 'ألف']), Company::create(['name_ar' => 'باء'])];
        $e = $this->staff(['company_id' => $b->id]);
        RecordReads::track(['hr'], 365);
        $away = $this->approver('away@test.local', [], ['companies' => [$a->id]]);

        $this->actingAs($away)->get(route('m.show', ['hr', $e->id]))->assertNotFound();
        $this->get(route('m.index', 'hr'))->assertOk();
        $this->assertCount(0, $this->entries());

        // وصفحةٌ سقطت بعد أن جُمع القيد
        RecordReads::saw('hr', $e->id, 'page', ['name'], $this->owner);
        RecordReads::settle(response('', 500));
        RecordReads::settle(response('', 200));
        $this->assertCount(0, $this->entries());
    }

    public function test_a_write_that_fails_never_breaks_the_page(): void
    {
        $e = $this->staff();
        RecordReads::track(['hr'], 365);
        DB::connection()->beforeExecuting(function (string $sql) {
            if (str_starts_with($sql, 'insert') && str_contains($sql, 'record_reads')) throw new \RuntimeException('القرصُ ممتلئ');
        });

        $this->actingAs($this->owner)->get(route('m.show', ['hr', $e->id]))->assertOk()->assertSee('سارة');

        $this->assertCount(0, $this->entries());
        $this->assertTrue(DB::table('error_events')->where('message', 'like', '%القرصُ ممتلئ%')->exists(), 'ويُبلَّغ العطلُ ولا يُكتم');
    }

    /** نُشرت الشيفرةُ قبل الهجرة: خريطةُ المخطَّط تقول إن الجدول غائب، فلا سؤالَ عنه ولا كتابة */
    public function test_the_code_works_before_its_table_exists(): void
    {
        $e = $this->staff();
        RecordReads::track(['hr'], 365);
        $c = DB::connection();
        $key = implode('|', [$c->getName(), $c->getDatabaseName(), $c->getTablePrefix(), 'record_reads']);
        (new \ReflectionProperty(SchemaCache::class, 'memo'))->setValue(null, [$key => ['exp' => microtime(true) + 300, 'cols' => []]]);
        $asked = [];
        DB::listen(function ($q) use (&$asked) { if (str_contains($q->sql, 'record_reads')) $asked[] = $q->sql; });

        $this->actingAs($this->owner)->get(route('m.show', ['hr', $e->id]))->assertOk()->assertDontSee('من قرأ هذا السجل');
        $this->assertSame(0, RecordReads::prune());
        $this->assertSame([], $asked);
    }

    /** عاملٌ طويلُ العمر: طلبٌ لا يحمل إعدادَ الذي قبله */
    public function test_a_choice_saved_elsewhere_is_seen_by_the_next_request_of_the_same_process(): void
    {
        $e = $this->staff();
        $this->actingAs($this->owner)->get(route('m.show', ['hr', $e->id]))->assertOk();
        Settings::put('audit.read_modules', ['hr' => ['since' => now()->toDateTimeString(), 'until' => null]], 'cli');

        $this->get(route('m.show', ['hr', $e->id]))->assertOk();

        $this->assertCount(1, $this->entries());
    }

    // ── من يرى ──

    public function test_the_readers_show_on_the_record_to_the_audit_flag_alone(): void
    {
        $e = $this->staff();
        RecordReads::track(['hr'], 365);
        $this->actingAs($this->employee)->get(route('m.show', ['hr', $e->id]))->assertOk()->assertDontSee('من قرأ هذا السجل');

        $this->actingAs($this->owner)->get(route('m.show', ['hr', $e->id]))->assertOk()
            ->assertSee('من قرأ هذا السجل')->assertSee('موظفة')->assertSee('صفحة السجل');

        $this->getJson("/api/mobile/v1/hr/{$e->id}/reads", $this->phone($this->employee))->assertForbidden();
        $r = $this->getJson("/api/mobile/v1/hr/{$e->id}/reads", $this->phone($this->owner))->assertOk();
        $this->assertTrue($r->json('data.tracked'));
        $this->assertSame([$this->owner->id, $this->employee->id], array_column(array_column($r->json('data.reads'), 'by'), 'id'));
        $this->assertSame('page', $r->json('data.reads.1.doors.0.key'));
        $this->assertContains('salary', array_column($r->json('data.reads.1.fields'), 'key'));
    }

    /** شرطُ القبول: قارئٌ معزول لا يرى قيدَ كيانٍ خارج منحه */
    public function test_an_isolated_auditor_never_sees_the_readers_of_another_company(): void
    {
        [$a, $b] = [Company::create(['name_ar' => 'ألف']), Company::create(['name_ar' => 'باء'])];
        $mine = $this->staff(['company_id' => $a->id]);
        $theirs = $this->staff(['company_id' => $b->id]);
        RecordReads::track(['hr'], 365);
        $this->actingAs($this->owner)->get(route('m.show', ['hr', $mine->id]))->assertOk();
        $this->get(route('m.show', ['hr', $theirs->id]))->assertOk();

        $auditor = $this->approver('audit@test.local', ['flags' => ['audit' => 1]], ['companies' => [$a->id]]);
        $this->assertCount(1, RecordReads::of($auditor, 'hr', $mine->id)['rows']);
        $this->assertSame([], RecordReads::of($auditor, 'hr', $theirs->id)['rows'], 'والدالةُ نفسُها تنطّق، لا الصفحةُ وحدها');
        $this->actingAs($auditor)->get(route('m.show', ['hr', $theirs->id]))->assertNotFound();

        $phone = $this->phone($auditor);
        $this->getJson("/api/mobile/v1/hr/{$theirs->id}/reads", $phone)->assertNotFound();
        $this->getJson("/api/mobile/v1/hr/{$mine->id}/reads", $phone)->assertOk()->assertJsonCount(1, 'data.reads');

        // ومن ليست له الوحدةُ لا يراها برايته
        $matrix = $auditor->role->matrix;
        unset($matrix['hr']);
        $auditor->role->forceFill(['matrix' => $matrix])->save();
        $this->assertNull(RecordReads::of($auditor->fresh(), 'hr', $mine->id));
    }

    public function test_the_name_of_a_field_hidden_from_the_auditor_is_not_told(): void
    {
        $e = $this->staff();
        RecordReads::track(['hr'], 365);
        $this->actingAs($this->owner)->get(route('m.show', ['hr', $e->id]))->assertOk();
        $auditor = $this->approver('audit@test.local', ['flags' => ['audit' => 1], 'field_rules' => ['hr' => ['title' => 'hide']]]);

        $told = RecordReads::of($auditor, 'hr', $e->id)['rows'][0]['fields'];

        $this->assertArrayHasKey('dept', $told);
        $this->assertArrayNotHasKey('title', $told, 'حُجب بقاعدة دوره');
        $this->assertArrayNotHasKey('salary', $told, 'وهذا خلف مفتاح الحقول الحسّاسة ولا يحمله');
    }

    public function test_the_phone_knows_where_to_offer_the_readers(): void
    {
        RecordReads::track(['hr'], 365);
        $ask = function (User $u) {
            $r = $this->getJson('/api/mobile/v1/schema', $this->phone($u))->assertOk();

            return array_keys(array_filter(array_column($r->json('data.modules'), 'reads', 'key')));
        };

        $this->assertSame(['hr'], $ask($this->owner));
        $this->assertSame([], $ask($this->employee));
    }

    // ── الإعداد ──

    public function test_the_owner_alone_chooses_what_is_recorded(): void
    {
        $auditor = $this->approver('audit@test.local', ['flags' => ['audit' => 1]]);
        $this->actingAs($auditor)->post(route('audit.reads'), ['modules' => ['hr'], 'keep_days' => 90])->assertForbidden();
        $this->assertSame([], RecordReads::modules());

        $this->actingAs($this->owner);
        $this->get(route('audit.coverage'))->assertOk()->assertSee('لا تُسجَّل قراءةُ أيِّ وحدة');
        $this->from(route('audit.coverage'))->post(route('audit.reads'), ['modules' => ['nothing'], 'keep_days' => 90])->assertSessionHasErrors('modules.0');
        $this->from(route('audit.coverage'))->post(route('audit.reads'), ['modules' => ['users'], 'keep_days' => 90])->assertSessionHasErrors('modules.0');
        $this->from(route('audit.coverage'))->post(route('audit.reads'), ['modules' => ['hr'], 'keep_days' => 5])->assertSessionHasErrors('keep_days');
        $this->assertSame([], RecordReads::modules());

        $this->post(route('audit.reads'), ['modules' => ['hr', 'banks'], 'keep_days' => 90])->assertSessionHasNoErrors();
        $this->assertTrue(RecordReads::tracks('hr') && RecordReads::tracks('banks'));
        $this->assertSame(90, RecordReads::keepDays());
        $this->assertSame(1, DB::table('audits')->where('after', 'like', '%audit.read_modules%')->count(), 'والتغييرُ في التدقيق بقيدٍ واحد');
        $this->get(route('audit.coverage'))->assertOk()->assertSee('يُسجَّل من قرأ سجلّات');
    }

    public function test_stopping_keeps_what_was_recorded_and_says_when(): void
    {
        $e = $this->staff();
        RecordReads::track(['hr'], 60);
        $this->actingAs($this->owner)->get(route('m.show', ['hr', $e->id]))->assertOk();
        $this->travel(1)->days();
        $this->identityConfirmed();   // إيقافُ التسجيل يسأل «من أنت»
        RecordReads::track([], 60);

        $this->get(route('m.show', ['hr', $e->id]))->assertOk()->assertSee('سُجّلت القراءة من');
        $this->assertCount(1, $this->entries(), 'ولا يُكتب بعد التوقّف');
        $of = RecordReads::of($this->owner, 'hr', $e->id);
        $this->assertNotNull($of['until']);
        $this->assertCount(1, $of['rows']);

        // وبعد أن يمضي عمرُ آخر قيدٍ لا يبقى ما يُعرض
        $this->travel(61)->days();
        $this->assertNull(RecordReads::of($this->owner, 'hr', $e->id));
        // والعودةُ إلى التسجيل بدايةٌ جديدة لا وصلٌ لما انقطع
        RecordReads::track(['hr'], 60);
        $this->assertSame(now()->toDateString(), substr(RecordReads::modules()['hr']['since'], 0, 10));
    }

    public function test_saving_again_does_not_move_the_start(): void
    {
        RecordReads::track(['hr'], 365);
        $was = RecordReads::modules()['hr']['since'];
        $this->travel(3)->days();

        RecordReads::track(['banks', 'hr'], 365);

        $this->assertSame($was, RecordReads::modules()['hr']['since']);
        $this->assertSame(now()->toDateString(), substr(RecordReads::modules()['banks']['since'], 0, 10));
    }

    // ── العمرُ والنسخ ──

    public function test_entries_live_as_long_as_declared_and_no_less_than_a_month(): void
    {
        $e = $this->staff();
        RecordReads::track(['hr'], 40);
        $at = fn (int $days) => DB::table('record_reads')->insert(['user_id' => $this->owner->id, 'module' => 'hr', 'record_id' => $e->id,
            'read_hour' => now()->subDays($days)->startOfHour(), 'first_at' => now()->subDays($days), 'doors' => 'page', 'fields' => '[]']);
        foreach ([1, 39, 41, 300] as $d) $at($d);

        $this->artisan('hub:automation')->assertSuccessful();
        $this->assertCount(2, $this->entries());

        // إعدادٌ حُفظ بأقلّ من الحدّ (من سطر الأوامر مثلاً) لا يمحو شهراً
        Settings::put('retention.record_reads_days', 1, 'cli');
        $at(20);
        RecordReads::prune();
        $this->assertCount(2, $this->entries(), 'عمرُ ٣٩ مضى وعمرُ ٢٠ بقي');
    }

    public function test_the_table_is_in_the_backup(): void
    {
        $this->assertContains('record_reads', HubBackup::coveredTables());
    }

    public function test_a_long_list_costs_a_handful_of_queries(): void
    {
        foreach (range(1, 25) as $i) $this->staff(['name' => 'موظف ' . $i]);
        RecordReads::track(['hr'], 365);
        $n = 0;
        SchemaCache::hasTable('record_reads');           // جوابٌ يُحفظ للعملية كلِّها
        DB::listen(function ($q) use (&$n) { if (str_contains($q->sql, 'record_reads')) $n++; });

        $this->actingAs($this->owner)->get(route('m.index', 'hr'))->assertOk();
        $this->assertSame(2, $n, 'سؤالٌ عمّا سُجّل وإدراجٌ واحد، لا استعلامَ لكلِّ صفّ');
        $this->assertGreaterThan(10, $this->entries()->count());

        $n = 0;
        $this->get(route('m.index', 'hr'))->assertOk();
        $this->assertSame(1, $n, 'والقراءةُ الثانية في الساعة سؤالٌ واحد بلا كتابة');
    }

    // ── مساعدات ──

    private function staff(array $more = []): Employee
    {
        return Employee::create($more + ['name' => 'سارة', 'title' => 'محاسبة', 'dept' => 'المالية', 'salary' => self::SALARY,
            'iban' => 'KW81CBKU0000000000001234560101', 'status' => 'على رأس العمل']);
    }

    /** دخولٌ من الجوال برمزٍ وتنصيبٍ له، والجلسةُ السابقة تُنسى @return array<string,string> */
    private function phone(User $u): array
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $token = $this->bearer($this->mobileLogin($u)['access_token']);
        $this->app['auth']->forgetGuards();

        return $token;
    }

    private function entries(): \Illuminate\Support\Collection
    {
        return DB::table('record_reads')->orderBy('id')->get();
    }

    private function attach(string $module, string $id): Attachment
    {
        Storage::disk('local')->put($path = 'attachments/reads-test.txt', 'نصّ');

        return Attachment::create(['module' => $module, 'record_id' => $id, 'disk' => 'local', 'path' => $path,
            'original_name' => 'عقد.txt', 'mime' => 'text/plain', 'size' => 6, 'uploaded_by' => $this->owner->id]);
    }
}
