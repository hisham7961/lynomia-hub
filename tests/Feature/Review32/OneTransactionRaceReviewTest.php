<?php

namespace Tests\Feature\Review32;

use App\Models\Company;
use App\Models\Contract;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * معاملةُ `callAction` تلفّ الطلبَ كلَّه لمن تحدّه شركاتُه. وقراءةُ MySQL داخلها ثابتةٌ على أوّل ما قُرئ (REPEATABLE READ): فما كتبه
 * اتصالٌ آخر بعدها لا يُرى، والترقيمُ الذي يعيد المحاولة يقرأ الرقمَ نفسَه كلَّ مرّة. باتصالين حقيقيّين، وللمحرّكين اللذين فيهما ذلك.
 */
class OneTransactionRaceReviewTest extends TestCase
{
    /** بلا غلافِ الاختبار: هو معاملةٌ تُخفي ما نقيس. والقاعدةُ تُبنى من جديد لمن بعدنا */
    protected $connectionsToTransact = [];

    private Company $a;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() === 'sqlite') $this->markTestSkipped('اتصالان على قاعدةٍ واحدة: MySQL وحدَه');
        config(['database.connections.rival' => config('database.connections.' . config('database.default'))]);
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    private function person(): User
    {
        $all = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1];
        $role = Role::create(['name' => 'دور', 'scope' => 'all', 'flags' => ['combine' => 1], 'matrix' => ['contracts' => $all]]);

        return User::create(['name' => 'شخص', 'email' => 'p@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط',
            'password_changed_at' => now(), 'companies' => [$this->a->id], 'company_reach' => 'listed']);
    }

    /** زميلٌ يسبقه من اتصالٍ آخر، بعد أن رُقّم سجلُّه وقبل أن يُكتب */
    private function overtaken(string $class, \Closure $row): void
    {
        $done = false;
        $class::creating(function (Model $m) use (&$done, $row) {
            if ($done) return;
            $done = true;
            DB::connection('rival')->table($m->getTable())->insert(['id' => (string) Str::uuid(), 'version' => 1, 'created_at' => now(), 'updated_at' => now()] + $row($m));
        });
    }

    private function contract(User $u): void
    {
        $this->overtaken(Contract::class, fn (Contract $m) => ['title' => 'سبق', 'type' => 'عقد عميل', 'status' => 'مسودة', 'company_id' => $this->a->id, 'doc_no' => $m->doc_no ?: Contract::nextDocNo()]);
        $r = $this->actingAs($u)->post(route('m.store', 'contracts'), ['title' => 'عقدي', 'type' => 'عقد عميل', 'status' => 'مسودة', 'companyId' => $this->a->id]);
        $this->assertSame(1, Contract::where('title', 'سبق')->count(), 'لم يقع التسابق: ' . $r->getStatusCode() . mb_substr((string) $r->exception?->getMessage(), 0, 300) . json_encode(session('errors')?->all(), JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, Contract::where('title', 'عقدي')->count(), 'ضاع عقدُه: ' . $r->getStatusCode() . ' ' . mb_substr((string) $r->exception?->getMessage(), 0, 160) . json_encode(session('errors')));
    }

    public function test_two_contracts_at_once_for_who_is_not_limited(): void
    {
        $this->contract($this->owner);
    }

    public function test_two_contracts_at_once_for_who_is_limited(): void
    {
        $this->contract($this->person());
    }
}
