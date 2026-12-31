<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Project;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * **قيدُ التدقيق عن سجلٍّ يحمل شركةَ السجلّ** — لا الشركةَ المفتوحةَ في الشريط العلويّ لمن كتبه.
 * كان المالكُ يفتح «شركة أ» في الشريط ويعتمد مسيّراً لـ«ب» من إشعاره، فيُحفظ القيدُ باسم «أ»: يقرأ مدقّقُها
 * اسمَ مسيّرٍ في شركةٍ لا يراها، ولا يجده مدقّقُ «ب».
 */
class AuditCompanyIsTheRecordsTest extends TestCase
{
    private Company $a;

    private Company $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة أ', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة ب', 'status' => 'نشطة']);
    }

    private function auditor(Company $c): User
    {
        $all = collect(array_keys(config('hub.modules')))->mapWithKeys(fn ($m) => [$m => ['v' => 1]])->all();
        $role = Role::firstOrCreate(['name' => 'مدقّق'], ['scope' => 'all', 'flags' => ['audit' => 1], 'matrix' => $all]);

        return User::create(['name' => 'مدقّق ' . $c->name_ar, 'email' => 'audit-' . $c->id . '@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [$c->id]]);
    }

    public function test_an_act_on_another_companys_record_is_read_there_and_not_in_the_open_company(): void
    {
        $run = PayrollRun::create(['name' => 'مسيّر سريّ لشركة ب', 'month' => '2026-07', 'status' => 'مسودة', 'company_id' => $this->b->id]);
        Employee::create(['name' => 'موظف ب', 'status' => 'نشط', 'company_id' => $this->b->id, 'salary' => 500]);

        $this->actingAs($this->owner)->withSession(['hub.company' => $this->a->id]);
        $this->post(route('payroll.act', $run->id), ['do' => 'generate'])->assertRedirect();
        $this->post(route('payroll.act', $run->id), ['do' => 'approve'])->assertRedirect();

        $row = DB::table('audits')->where('action', 'اعتماد مسيّر')->where('record_id', $run->id)->first();
        $this->assertNotNull($row);
        $this->assertSame((string) $this->b->id, (string) $row->company_id);

        [$in, $out] = [$this->auditor($this->b), $this->auditor($this->a)];
        $this->actingAs($out)->withSession(['hub.company' => ''])->get(route('audit.index'))->assertOk()->assertDontSee('مسيّر سريّ لشركة ب');
        $this->actingAs($in)->withSession(['hub.company' => ''])->get(route('audit.index', ['action' => 'اعتماد مسيّر']))->assertOk()->assertSee('مسيّر سريّ لشركة ب');
    }

    /** سجلٌّ لا عمودَ شركةٍ له: شركةُ مشروعه، وإلا فلا شركة */
    public function test_the_company_comes_from_the_project_when_the_record_has_none_of_its_own(): void
    {
        $task = Task::create(['title' => 'مهمة ب', 'status' => 'جديدة', 'project_id' => Project::create(['name' => 'مشروع ب', 'status' => 'قيد التنفيذ', 'company_id' => $this->b->id])->id]);
        $free = Client::create(['name' => 'عميلٌ بلا مشروع', 'status' => 'نشط']);
        $this->actingAs($this->owner);
        session(['hub.company' => $this->a->id]);

        $this->assertSame((string) $this->b->id, (string) hub_audit('فعلٌ على مهمة', 'tasks', (string) $task->id, $task->title)->company_id);
        $this->assertNull(hub_audit('فعلٌ على عميل', 'clients', (string) $free->id, $free->name)->company_id, 'سجلٌّ بلا شركةٍ نُسب إلى الشركة المفتوحة');
    }

    /** وما ليس عن سجلٍّ يبقى كما كان: الشركةُ المفتوحة */
    public function test_an_act_about_no_record_keeps_the_open_company_and_a_written_one_wins(): void
    {
        $this->actingAs($this->owner);
        session(['hub.company' => $this->a->id]);
        $this->assertSame((string) $this->a->id, (string) hub_audit('تصدير', 'tasks')->company_id);
        $this->assertSame((string) $this->a->id, (string) hub_audit('تعديل إعدادات', 'settings', 'approval.rules')->company_id);

        $run = PayrollRun::create(['name' => 'مسيّر', 'month' => '2026-08', 'status' => 'مسودة', 'company_id' => $this->b->id]);
        $this->assertSame((string) $this->a->id, (string) hub_audit('فعل', 'payroll', (string) $run->id, null, ['company_id' => $this->a->id])->company_id);
    }

    private function account(string $name, array $companies, string $role = 'موظف'): User
    {
        return User::create(['name' => $name, 'email' => md5($name) . '@test.local', 'password' => 'Secret!2026x', 'role_id' => Role::where('name', $role)->sole()->id,
            'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies]);
    }

    /** والحسابُ شركتُه في قائمته: الواحدةُ هي، وعدّةٌ فالمفتوحةُ لمن كتب إن كانت منها، ومن يرى الشركاتِ كلَّها فلا شركةَ له */
    public function test_an_act_on_an_account_is_read_by_the_auditor_of_its_company(): void
    {
        [$one, $two, $all, $boss] = [$this->account('حساب ب', [$this->b->id]), $this->account('حساب أ وب', [$this->a->id, $this->b->id]), $this->account('حساب الكل', []), $this->account('مالك ثان', [$this->a->id], 'مالك')];
        $this->actingAs($this->owner);
        $of = fn (User $u) => hub_audit('فعلٌ على حساب', 'users', (string) $u->id, $u->name)->company_id;
        $third = (string) Company::create(['name_ar' => 'شركة ج', 'status' => 'نشطة'])->id;
        foreach (['' => null, $this->a->id => (string) $this->a->id, $this->b->id => (string) $this->b->id, $third => null] as $open => $shared) {
            session(['hub.company' => $open]);
            $this->assertSame([(string) $this->b->id, $shared, null, null], [$of($one), $of($two), $of($all), $of($boss)], 'والمفتوحة: ' . $open);
        }

        // وما يُكتب من تلقاء النموذج مثلُه: تعديلُ دورٍ يقرؤه مدقّقُ شركة صاحبه، لا مدقّقُ غيرها
        session(['hub.company' => $this->a->id]);
        $one->update(['role_id' => $this->viewer->role_id]);
        $read = fn (Company $c) => \App\Support\Platform\Audit::scopedQuery($this->auditor($c))->where('audits.module', 'users')->where('audits.record_id', $one->id)->pluck('audits.action')->unique()->sort()->values()->all();
        $this->assertSame([], $read($this->a));
        $this->assertSame(['إضافة', 'تعديل', 'فعلٌ على حساب'], $read($this->b));
    }

    /** ومحفظةُ العهدة والتتبّعُ الميدانيّ والقنواتُ ليست وحداتٍ في السجلّ، وقيدُها عن سجلٍّ له شركة */
    public function test_an_act_on_a_record_outside_the_registry_carries_its_company_too(): void
    {
        $emp = Employee::create(['name' => 'موظف ب', 'status' => 'نشط', 'company_id' => $this->b->id]);
        $this->actingAs($this->owner)->withSession(['hub.company' => $this->a->id, 'stepup.ok_until' => now()->addMinutes(10)->timestamp]);
        $this->post(route('custody.wallet.advance'), ['employee_id' => $emp->id, 'amount' => 250])->assertSessionHas('ok');
        $move = \App\Models\EmployeeCustodyMove::where('employee_id', $emp->id)->sole();
        $this->post(route('custody.wallet.reverse', $move->id), ['reason' => 'خطأ'])->assertSessionHas('ok');
        $this->assertSame([(string) $this->b->id], DB::table('audits')->where('module', 'custody')->pluck('company_id')->unique()->values()->all(), 'السلفةُ والعكس');
        $this->assertSame(2, DB::table('audits')->whereIn('action', ['سلفة عهدة', 'عكس حركة عهدة'])->count());

        session(['hub.company' => $this->a->id]);
        $track = \App\Models\TrackSession::create(['emp_id' => $emp->id, 'company_id' => $this->b->id, 'field_day' => now()->toDateString(), 'started_at' => now()]);
        $room = \App\Models\Conversation::create(['kind' => 'channel', 'title' => 'قناة ب', 'company_id' => $this->b->id, 'created_by' => $this->owner->id]);
        $free = \App\Models\Conversation::create(['kind' => 'channel', 'title' => 'قناة الجميع', 'created_by' => $this->owner->id]);
        // والموظّفُ الرقميُّ وإيقافُه: اسمُه وشركتُه في صفِّه
        DB::table('ai_deployments')->insert(['id' => $bot = (string) \Illuminate\Support\Str::uuid(), 'name' => 'محلّل ب', 'role_key' => 'analyst', 'company_id' => $this->b->id]);
        DB::table('ai_holds')->insert(['id' => $hold = (string) \Illuminate\Support\Str::uuid(), 'scope' => 'everything', 'company_id' => null, 'why' => 'صيانة']);
        DB::table('ai_holds')->insert(['id' => $held = (string) \Illuminate\Support\Str::uuid(), 'scope' => 'company', 'company_id' => $this->b->id, 'why' => 'مراجعة']);
        foreach ([['tracks', $track->id, $this->b->id], ['conversations', $room->id, $this->b->id], ['oversight', $room->id, $this->b->id], ['conversations', $free->id, null], ['custody', $this->a->id, null],
            ['ai_workforce', $bot, $this->b->id], ['ai_workforce', $hold, null], ['ai_workforce', $held, $this->b->id]] as [$module, $id, $co]) {
            $this->assertSame($co === null ? null : (string) $co, hub_audit('فعلٌ خارج السجلّ', $module, (string) $id)->company_id, $module);
        }
    }
}
