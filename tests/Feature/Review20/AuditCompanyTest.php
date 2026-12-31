<?php

namespace Tests\Feature\Review20;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Support\Platform\Audit;
use Tests\TestCase;

/** مراجعةٌ مستقلّة للدفعة ٢٠ — شركةُ قيد التدقيق. كلُّ اختبارٍ هنا عيبٌ قائم، ويفشل حتى يُصلَح. */
class AuditCompanyTest extends TestCase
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

    private function person(string $name, array $flags): User
    {
        $all = collect(array_keys(config('hub.modules')))->mapWithKeys(fn ($m) => [$m => ['v' => 1]])->all();

        return User::create(['name' => $name, 'email' => md5($name) . '@test.local', 'password' => 'Secret!2026x', 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [$this->a->id],
            'role_id' => Role::create(['name' => 'دور ' . $name, 'scope' => 'all', 'flags' => $flags, 'matrix' => $all])->id]);
    }

    private function reads(User $auditor, string $action): array
    {
        return Audit::scopedQuery($auditor)->where('action', $action)->orderBy('id')->pluck('name')->all();
    }

    public function test_اطفاء_تحقق_حساب_في_الشركة_لا_يقرؤه_مدققها(): void
    {
        [$auditor, $admin, $staff] = [$this->person('مدقّق أ', ['audit' => 1]), $this->person('مدير حسابات أ', ['users' => 1]), $this->person('موظف أ', [])];
        $staff->forceFill(['totp_enabled' => true])->save();
        $this->actingAs($admin);
        $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])->post(route('users.twofa.off', $staff->id))->assertSessionHas('ok');
        $this->assertFalse((bool) $staff->fresh()->totp_enabled, 'التمهيد: أُطفئ تحقّقُه');

        $this->assertSame(['موظف أ'], $this->reads($auditor, 'إطفاء التحقق بخطوتين'),
            'مديرُ حسابات الشركة أطفأ تحقّقَ زميلٍ في الشركة نفسِها، ومدقّقُها لا يقرأ ذلك: القيدُ صار بلا شركة، لأن شركةَ الحساب في `users.companies` لا في عمودها القديم. وكان يقرؤه قبل 4a124aba');
    }

    public function test_سلفة_موظف_في_شركة_يقرا_اسمه_ومبلغها_مدقق_الشركة_المفتوحة_لمن_كتبها(): void
    {
        $emp = Employee::create(['name' => 'موظف ب', 'status' => 'نشط', 'company_id' => $this->b->id]);
        $auditor = $this->person('مدقّق أ', ['audit' => 1]);
        $this->actingAs($this->owner)->withSession(['hub.company' => $this->a->id])
            ->post(route('custody.wallet.advance'), ['employee_id' => $emp->id, 'amount' => 250])->assertSessionHas('ok');

        $this->assertSame([], $this->reads($auditor, 'سلفة عهدة'), 'سلفةُ موظفٍ في الشركة ب يقرؤها مدقّقُ الشركة أ باسمه ومبلغها: «العهدة» ليست وحدةً في السجلّ، فبقي قيدُها على الشركة المفتوحة');
    }
}
