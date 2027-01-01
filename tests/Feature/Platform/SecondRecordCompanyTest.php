<?php

namespace Tests\Feature\Platform;

use App\Models\Asset;
use App\Models\Company;
use App\Models\Contract;
use App\Models\ContractObligation;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Project;
use App\Models\Role;
use App\Models\StockItem;
use App\Models\Task;
use App\Models\User;
use App\Models\UserCompanyPermission;
use App\Models\WorkUpdate;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** سجلٌّ يُكتب من باب غيره: ساعاتٌ على مهمة، وحركةٌ على صنف، وإجازةٌ على رصيد. شركتُه تُسأل كما تُسأل شركةُ الباب */
class SecondRecordCompanyTest extends TestCase
{
    private Company $a;

    private Company $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة الصفصاف', 'status' => 'نشطة']);
    }

    /** @param array<string, array<string, int>> $matrix @param list<string> $companies */
    private function person(array $matrix, array $companies): User
    {
        $role = Role::create(['name' => 'دور', 'scope' => 'all', 'flags' => ['combine' => 1], 'matrix' => $matrix]);

        return User::create(['name' => 'شخص', 'email' => 'p@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط',
            'password_changed_at' => now(), 'companies' => $companies, 'company_reach' => 'listed']);
    }

    /** @param list<string> $ops */
    private function allow(User $u, string $module, array $ops): void
    {
        UserCompanyPermission::create(['user_id' => $u->id, 'company_id' => $this->a->id, 'module' => $module, 'ops' => $ops, 'starts_at' => now(), 'reason' => 'سبب', 'granted_by' => $this->owner->id]);
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>}> */
    public static function doors(): array
    {
        return [
            'تقرير على مهمة' => ['updates', 'taskId', ['done' => 'عمل', 'hours' => 7]],
            'صيانة على أصل' => ['assetlog', 'assetId', ['title' => 'صيانة', 'kind' => 'فحص', 'cost' => 5]],
            'حركة على صنف' => ['stockmv', 'itemId', ['kind' => 'استلام', 'qty' => 5, 'status' => 'مسودة', 'toWh' => 'الرئيسي']],
            'إجازة على موظف' => ['leaves', 'empId', ['type' => 'إجازة سنوية', 'days' => 2, 'status' => 'مقدّم']],
            'أمر تغيير على مشروع' => ['changeorders', 'projectId', ['title' => 'أمر', 'valueDelta' => 5, 'costDelta' => 1, 'timelineDays' => 1, 'status' => 'مسودة']],
        ];
    }

    private function second(string $module, Company $c, array $more = []): object
    {
        return match ($module) {
            'updates' => Task::create(['title' => 'مهمة', 'company_id' => $c->id, 'status' => 'جديدة', 'act_h' => 1]),
            'assetlog' => Asset::create(['name' => 'أصل', 'company_id' => $c->id]),
            'stockmv' => StockItem::create(['name' => 'صنف', 'company_id' => $c->id, 'qty' => 10]),
            'leaves' => Employee::create($more + ['name' => 'موظف', 'company_id' => $c->id, 'status' => 'نشط']),
            'changeorders' => Project::create(['name' => 'مشروع', 'company_id' => $c->id]),
        };
    }

    /** من حُصر بشركاته من دوره وحدَه كانت له الثغرةُ نفسُها: القائمةُ تعرض شركتَه، والخادمُ يقبل معرّفَ غيرها */
    #[\PHPUnit\Framework\Attributes\DataProvider('doors')]
    public function test_a_person_kept_to_one_company_does_not_write_on_a_record_of_another(string $module, string $key, array $form): void
    {
        $all = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1];
        $u = $this->person([$module => $all, 'tasks' => $all, 'assets' => $all, 'stock' => $all, 'hr' => $all, 'projects' => $all], [$this->a->id]);
        [$mine, $theirs] = [$this->second($module, $this->a), $this->second($module, $this->b)];
        $was = $theirs->fresh()->getAttributes();
        $table = config("hub.modules.$module.table");
        $form += ['companyId' => $this->a->id, 'date' => now()->toDateString(), 'workDate' => now()->toDateString(), 'from' => now()->toDateString(), 'to' => now()->addDay()->toDateString()];

        // يُردّ كما يُردّ معرّفٌ لا وجودَ له، فلا يُعرف أنّه موجود
        $this->actingAs($u)->post(route('m.store', $module), [$key => (string) \Illuminate\Support\Str::uuid()] + $form)->assertSessionHasErrors($key);
        $none = session('errors')->get($key);
        $this->post(route('m.store', $module), [$key => $theirs->id] + $form)->assertSessionHasErrors($key);
        $this->assertSame($none, session('errors')->get($key));
        $this->assertSame(0, DB::table($table)->count());
        $this->assertEquals($was, $theirs->fresh()->getAttributes());

        $this->post(route('m.store', $module), [$key => $mine->id] + $form)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table($table)->count());
    }

    /** تعديلُ التقرير وحذفُه: صفحتُه مغلقةٌ أصلاً على من تحصره شركة، والنموذجُ يردّ ولو كُتب من غيرها */
    public function test_hours_on_the_other_companys_task_are_not_moved_by_editing(): void
    {
        $u = $this->person(['updates' => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]], [$this->a->id]);
        $task = $this->second('updates', $this->b);
        $report = WorkUpdate::create(['work_date' => now()->toDateString(), 'task_id' => $task->id, 'done' => 'عمل', 'hours' => 3]);
        $was = (float) $task->fresh()->act_h;
        $this->actingAs($u)->put(route('m.update', ['updates', $report->id]), ['workDate' => now()->toDateString(), 'taskId' => $task->id, 'done' => 'عمل', 'hours' => 9])->assertNotFound();
        try {
            $report->update(['hours' => 9]);
            $this->fail('كُتبت الساعات');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame([$was, 3.0], [(float) $task->fresh()->act_h, (float) $report->fresh()->hours]);
    }

    public function test_a_contract_deleted_by_a_grant_does_not_close_an_obligation_of_another_company(): void
    {
        $u = $this->person(['contracts' => ['v' => 1], 'obligations' => ['v' => 1]], [$this->a->id, $this->b->id]);
        $this->allow($u, 'contracts', ['e', 'd']);
        $c = Contract::create(['title' => 'عقد', 'type' => 'خدمات', 'status' => 'مسودة', 'company_id' => $this->a->id]);
        $o = ContractObligation::create(['title' => 'التزام', 'contract_id' => $c->id, 'company_id' => $this->b->id, 'status' => 'قائم', 'due' => now()->addDay()->toDateString()]);
        $was = $o->fresh()->status;
        $this->actingAs($u)->delete(route('m.destroy', ['contracts', $c->id]))->assertForbidden();
        $this->assertSame($was, $o->fresh()->status);
        $this->assertNull($c->fresh()->deleted_at);
    }

    /** ملفُّه هو في شركةٍ خارج نطاقه: إجازتُه له كما كانت */
    public function test_a_person_still_asks_for_their_own_leave(): void
    {
        $u = $this->person(['leaves' => ['v' => 1, 'a' => 1]], [$this->a->id]);
        $me = $this->second('leaves', $this->b, ['user_id' => $u->id]);
        $this->actingAs($u);
        LeaveRequest::create(['emp_id' => $me->id, 'type' => 'إجازة سنوية', 'date_from' => now()->toDateString(), 'date_to' => now()->toDateString(), 'days' => 1, 'status' => 'مقدّم']);
        $this->assertSame(1, LeaveRequest::where('emp_id', $me->id)->count());
    }
}
