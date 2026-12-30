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
}
