<?php

namespace Tests\Feature\Review32;

use App\Models\Asset;
use App\Models\ChangeOrder;
use App\Models\Company;
use App\Models\Contract;
use App\Models\ContractObligation;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Project;
use App\Models\Role;
use App\Models\StockItem;
use App\Models\StockMove;
use App\Models\User;
use App\Models\UserCompanyPermission;
use App\Support\Access\Recovery\Recoveries;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** مراجعةٌ مستقلّةٌ لإصلاحات الوصول: سجلٌّ سمّى سجلَّ شركةٍ أخرى قبل اليوم، ثم يُكتب عليه بلا أن يُسمّى ثانيةً */
class AccessFixesReviewTest extends TestCase
{
    private const ALL = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1, 'approve' => 1];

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
        $role = Role::create(['name' => 'دور', 'scope' => 'all', 'flags' => ['combine' => 1, 'approve' => 1], 'matrix' => $matrix]);

        return User::create(['name' => 'شخص', 'email' => 'p@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط',
            'password_changed_at' => now(), 'companies' => $companies, 'company_reach' => 'listed']);
    }

    public function test_posting_a_move_does_not_move_stock_of_another_company(): void
    {
        $u = $this->person(['stockmv' => self::ALL, 'stock' => self::ALL], [$this->a->id]);
        $item = StockItem::create(['name' => 'صنف', 'company_id' => $this->b->id, 'qty' => 10]);
        // يكتبها اليومَ زميلٌ له الشركتان: حركةٌ في الأولى على صنف الثانية
        $both = User::create(['name' => 'زميل', 'email' => 'both@test.local', 'password' => 'Secret!2026x', 'role_id' => $u->role_id, 'status' => 'نشط',
            'password_changed_at' => now(), 'companies' => [$this->a->id, $this->b->id], 'company_reach' => 'listed']);
        $this->actingAs($both)->post(route('m.store', 'stockmv'), ['itemId' => $item->id, 'companyId' => $this->a->id, 'kind' => 'استلام', 'qty' => 5, 'status' => 'مسودة', 'toWh' => 'الرئيسي', 'date' => now()->toDateString()])->assertSessionHasNoErrors();
        $mv = StockMove::sole();
        $this->assertSame($this->a->id, $mv->company_id);
        $this->actingAs($u)->post(route('stockmv.act', $mv->id), ['do' => 'confirm']);
        $this->assertSame(10.0, (float) $item->fresh()->qty, 'تحرّك رصيدُ شركةٍ خارج نطاقه');
    }

    public function test_applying_a_change_order_does_not_change_a_project_of_another_company(): void
    {
        $u = $this->person(['changeorders' => self::ALL, 'projects' => self::ALL], [$this->a->id]);
        $p = Project::create(['name' => 'مشروع', 'company_id' => $this->b->id, 'budget' => 100]);
        $co = ChangeOrder::create(['title' => 'أمر', 'project_id' => $p->id, 'company_id' => $this->a->id, 'status' => 'معتمد', 'value_delta' => 5, 'cost_delta' => 7, 'timeline_days' => 1]);
        $this->actingAs($u)->post(route('changeorders.apply', $co->id));
        $this->assertSame(100.0, (float) $p->fresh()->budget, 'تغيّرت موازنةُ مشروعِ شركةٍ خارج نطاقه');
    }

    public function test_approving_a_leave_does_not_take_from_a_balance_of_another_company(): void
    {
        $u = $this->person(['leaves' => self::ALL, 'hr' => self::ALL], [$this->a->id]);
        $e = Employee::create(['name' => 'موظف', 'company_id' => $this->b->id, 'status' => 'نشط', 'leave_bal' => 20]);
        $l = LeaveRequest::create(['emp_id' => $e->id, 'company_id' => $this->a->id, 'type' => 'إجازة سنوية', 'date_from' => now()->toDateString(), 'date_to' => now()->addDay()->toDateString(), 'days' => 2, 'status' => 'مقدّم']);
        $this->actingAs($u)->post(route('leaves.decide', $l->id), ['decision' => 'approve', 'do' => 'approve']);
        $this->assertSame(20.0, (float) $e->fresh()->leave_bal, 'خُصم من رصيد موظفِ شركةٍ خارج نطاقه');
    }

    public function test_a_contract_deleted_by_role_does_not_cancel_an_obligation_of_another_company(): void
    {
        $u = $this->person(['contracts' => self::ALL, 'obligations' => self::ALL], [$this->a->id]);
        [$c, $o] = $this->contract();
        $this->actingAs($u)->delete(route('m.destroy', ['contracts', $c->id]));
        $this->assertSame('قائم', $o->fresh()->status);
    }

    public function test_a_contract_restored_by_a_grant_does_not_revive_an_obligation_of_another_company(): void
    {
        $u = $this->person(['contracts' => ['v' => 1], 'obligations' => ['v' => 1]], [$this->a->id, $this->b->id]);
        [$c, $o] = $this->contract();
        $c->delete();
        $this->assertSame('ملغي', $o->fresh()->status);
        UserCompanyPermission::create(['user_id' => $u->id, 'company_id' => $this->a->id, 'module' => 'contracts', 'ops' => ['e', 'd'], 'starts_at' => now(), 'reason' => 'سبب المنح هنا', 'granted_by' => $this->owner->id]);
        $this->actingAs($u)->post(route('m.restore', ['contracts', $c->id]));
        $this->assertSame('ملغي', $o->fresh()->status);
    }

    /** @return array{Contract, ContractObligation} */
    private function contract(): array
    {
        $c = Contract::create(['title' => 'عقد', 'type' => 'خدمات', 'status' => 'مسودة', 'company_id' => $this->a->id]);

        return [$c, ContractObligation::create(['title' => 'التزام', 'contract_id' => $c->id, 'company_id' => $this->b->id, 'status' => 'قائم', 'due' => now()->addDay()->toDateString()])];
    }

    /** ما لا شركةَ له يبقى يُكتب عليه كما كان */
    public function test_a_limited_person_still_works_on_what_belongs_to_no_company(): void
    {
        $u = $this->person(array_fill_keys(['stockmv', 'stock', 'updates', 'tasks', 'assetlog', 'assets', 'changeorders', 'projects', 'leaves', 'hr'], self::ALL), [$this->a->id]);
        $d = now()->toDateString();
        $base = ['companyId' => $this->a->id, 'date' => $d, 'workDate' => $d, 'from' => $d, 'to' => $d];
        foreach ([
            ['stockmv', 'itemId', StockItem::create(['name' => 'صنفٌ مشترك', 'qty' => 10]), ['kind' => 'استلام', 'qty' => 5, 'status' => 'مسودة', 'toWh' => 'الرئيسي']],
            ['updates', 'taskId', \App\Models\Task::create(['title' => 'مهمة', 'status' => 'جديدة', 'act_h' => 1]), ['done' => 'عمل', 'hours' => 2]],
            ['assetlog', 'assetId', Asset::create(['name' => 'أصل']), ['title' => 'صيانة', 'kind' => 'فحص', 'cost' => 5]],
            ['changeorders', 'projectId', Project::create(['name' => 'مشروعٌ مشترك']), ['title' => 'أمر', 'valueDelta' => 5, 'costDelta' => 1, 'timelineDays' => 1, 'status' => 'مسودة']],
            ['leaves', 'empId', Employee::create(['name' => 'موظف', 'status' => 'نشط']), ['type' => 'إجازة سنوية', 'days' => 1, 'status' => 'مقدّم']],
        ] as [$m, $key, $to, $form]) {
            $this->actingAs($u)->post(route('m.store', $m), [$key => $to->id] + $form + $base)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame(1, DB::table(config("hub.modules.$m.table"))->count(), $m);
        }
    }

    /** صيانةٌ قديمة على أصل الأخرى: تبديلُ حالها يبدّل حالَ الأصل */
    public function test_moving_a_repair_does_not_change_an_asset_of_another_company(): void
    {
        $u = $this->person(['assetlog' => self::ALL, 'assets' => self::ALL], [$this->a->id]);
        $asset = Asset::create(['name' => 'أصل', 'company_id' => $this->b->id, 'status' => 'قيد الاستخدام']);
        $log = \App\Models\AssetMaintenance::create(['title' => 'صيانة', 'asset_id' => $asset->id, 'company_id' => $this->a->id, 'kind' => 'فحص', 'status' => 'مجدولة', 'date' => now()->toDateString()]);
        $this->actingAs($u)->post(route('m.status', ['assetlog', $log->id]), ['status' => 'قيد التنفيذ', 'value' => 'قيد التنفيذ']);
        $this->assertSame('قيد الاستخدام', $asset->fresh()->status);
    }

    /** نموذجُ الحساب يُرسل كاملاً، والشركاتُ بترتيبٍ آخر: لا ينتهي فعلٌ قائم. ومن يرى الكلَّ مثلُه */
    public function test_an_ordinary_save_of_the_account_keeps_its_acts(): void
    {
        foreach ([[$this->a->id, $this->b->id], []] as $i => $companies) {
            $role = Role::create(['name' => 'دور ' . $i, 'scope' => 'all', 'flags' => ['combine' => 1], 'matrix' => ['fin' => ['v' => 1]]]);
            $u = User::create(['name' => 'شخص', 'email' => "k{$i}@test.local", 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(),
                'companies' => $companies, 'company_reach' => $companies ? 'listed' : 'all']);
            UserCompanyPermission::create(['user_id' => $u->id, 'company_id' => $this->a->id, 'module' => 'fin', 'ops' => ['e'], 'starts_at' => now(), 'reason' => 'سبب المنح هنا', 'granted_by' => $this->owner->id]);
            $this->actingAs($this->owner)->identityConfirmed()->put(route('users.update', $u), ['name' => 'اسمٌ آخر', 'email' => $u->email, 'role_id' => $role->id, 'status' => 'نشط',
                'companies' => array_reverse($companies), 'company_reach' => $companies ? 'listed' : 'all'])->assertSessionHasNoErrors();
            $this->assertSame('اسمٌ آخر', $u->fresh()->name);
            $this->assertNull(UserCompanyPermission::where('user_id', $u->id)->sole()->revoked_at);
        }
    }

    /** مالكٌ واحدٌ أنشأ كلَّ المديرين: يفتح لأحدهم ويوافق الآخر */
    public function test_an_owner_who_made_every_admin_still_has_a_second_person(): void
    {
        $this->hubSetting('security.recovery_two', '1');
        config(['mail.default' => 'smtp']);
        $role = Role::create(['name' => 'مدير', 'scope' => 'all', 'flags' => ['users' => 1], 'matrix' => ['fin' => ['v' => 1]]]);
        $this->actingAs($this->owner);
        [$x, $y] = array_map(fn ($n) => User::create(['name' => $n, 'email' => "$n@test.local", 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'company_reach' => 'all']), ['x', 'y']);
        $this->assertSame($this->owner->id, $y->fresh()->made_by);
        foreach ([$x, $y] as $u) DB::table('users')->where('id', $u->id)->update(['password_set_by' => null, 'totp_enabled' => $u->is($x), 'totp_secret_cipher' => 'x']);
        $this->assertNull(Recoveries::cannotOpen($this->owner, $x->fresh()));
        $this->assertNull(Recoveries::open($this->owner, $x->fresh(), 'ضاع هاتفه في السفر', 'كلّمته على رقمه'));
        $this->assertNull(Recoveries::cannotApprove($y->fresh(), Recoveries::live($x->fresh())));
    }

    /** @return array<string, array{string, string, string}> */
    public static function looser(): array
    {
        return ['تأكيدُ التصدير الكبير' => ['security.export_stepup_rows', '1000', '0'], 'نقلُ الملفات خارج الدوام' => ['sec.strict_files', '1', '0'], 'عتبةُ الحظر الآليّ' => ['security.autoblock_threshold', '10', '999999']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('looser')]
    public function test_every_way_to_loosen_a_protection_asks_who_it_is(string $key, string $was, string $to): void
    {
        $this->hubSetting($key, $was);
        $this->flushSession();
        $in = str_replace('.', '_', $key);
        $this->actingAs($this->owner)->post(route('settings.update'), [$in . '__sent' => '1'] + ($to === '0' && $was === '1' ? [] : [$in => $to]));
        $this->assertSame($was, (string) setting($key), 'أُرخي بلا تأكيد هوية');
    }
}
