<?php

namespace Tests\Feature\Review14;

use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Support\Access\CompanyGrantDesk;
use App\Support\Access\CompanyGrants;
use Tests\TestCase;

/** مراجعةٌ مستقلّة للدفعة ١٤ — الشركةُ بموعد (D-013). كلُّ اختبارٍ هنا عيبٌ قائم، ويفشل حتى يُصلَح */
class CompanyGrantReviewTest extends TestCase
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

    private function person(string $mail, array $flags = [], array $companies = []): User
    {
        $all = collect(array_keys(config('hub.modules')))->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]])->all();
        $role = Role::create(['name' => 'دور ' . $mail, 'scope' => 'all', 'flags' => $flags, 'matrix' => $all]);

        return User::create(['name' => 'شخص ' . $mail, 'email' => $mail, 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies ?: null]);
    }

    public function test_تعديل_هاتف_من_انتهت_منحته_يعطيه_شركات_مدير_المستخدمين_المقيد_على_الدوام(): void
    {
        $manager = $this->person('half@test.local', ['users' => 1], [$this->a->id]);
        $u = $this->person('dated@test.local');
        $this->assertNull(CompanyGrantDesk::give($this->person('admin@test.local', ['users' => 1]), $u, [$this->b->id], null, now()->addDays(2), 'يغطّي زميلاً في إجازته', true));
        $this->travel(3)->days();
        $this->assertSame([], hub_company_ids($u->fresh()), 'المقدّمة: انتهت منحتُه فلا شركةَ له');

        $this->actingAs($manager)->put(route('users.update', $u), ['name' => $u->name, 'email' => $u->email, 'role_id' => $u->role_id,
            'status' => 'نشط', 'phone' => '55512345'])->assertSessionHasNoErrors();
        CompanyGrants::forget();
        $this->assertSame('55512345', $u->fresh()->phone);
        $this->assertSame([], hub_company_ids($u->fresh()), 'حفظُ الهاتف أعطاه شركةَ المدير بلا موعد');
    }
}
