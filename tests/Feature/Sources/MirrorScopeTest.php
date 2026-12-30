<?php

namespace Tests\Feature\Sources;

use App\Models\Company;
use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Models\Role;
use App\Models\User;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** من يقرأ مرآةَ أودو وأيَّ شركةٍ منها — حسابان لهما المعرّفُ نفسُه وشركتان */
class MirrorScopeTest extends TestCase
{
    use RefreshDatabase;

    private Company $a;
    private Company $b;
    

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة ألف']);
        $this->b = Company::create(['name_ar' => 'شركة باء']);
        foreach ([$this->a, $this->b] as $c) {
            $conn = OdooConnection::create(['name' => 'حساب ' . $c->name_ar, 'url' => 'https://odoo.example.test', 'db' => 'x', 'username' => 'r@example.test']);
            // المعرّفُ نفسُه في الحسابين عمداً
            OdooCompany::create(['connection_id' => $conn->id, 'odoo_id' => 1, 'name' => $c->name_ar, 'company_id' => $c->id]);
        }
        OdooCompany::create(['connection_id' => $conn->id, 'odoo_id' => 2, 'name' => 'غير مربوطة']);
    }

    private function user(array $companies = [], array $matrix = ['fin' => ['v' => 1]], array $extra = [], array $role = []): User
    {
        $r = Role::create($role + ['name' => 'دور ' . Str::random(6), 'scope' => 'all', 'flags' => [], 'matrix' => $matrix]);

        return User::create(['name' => 'قارئ', 'email' => Str::random(8) . '@example.test', 'password' => 'Secret!2026x', 'role_id' => $r->id,
            'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies] + $extra);
    }

    private function open(Company ...$cs): void
    {
        foreach ($cs as $c) CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $c->id, true, 'تجربة');
    }

    private function names(?User $u, ?array $only = null): array
    {
        return MirrorScope::sources($u, $only)->pluck('name')->sort()->values()->all();
    }

    public function test_closed_until_the_owner_opens_each_company(): void
    {
        $this->assertSame([], $this->names($this->owner));
        $this->open($this->a);
        $this->assertSame(['شركة ألف'], $this->names($this->owner));
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $this->a->id, false, 'إيقاف');
        $this->assertSame([], $this->names($this->owner));
        $this->assertSame(3, OdooCompany::count(), 'الإطفاءُ لا يمحو');
    }

    public function test_each_reader_gets_only_their_companies_and_a_filter_never_widens(): void
    {
        $this->open($this->a, $this->b);
        $this->assertSame(['شركة ألف', 'شركة باء'], $this->names($this->owner), 'غيرُ المربوطة خارج الأرقام حتى للمالك');
        $u = $this->user([$this->a->id]);
        $this->assertSame(['شركة ألف'], $this->names($u));
        $this->assertSame([], $this->names($u, [$this->b->id]));
        $u->forceFill(['companies' => [$this->b->id]])->save();
        $this->assertSame(['شركة باء'], $this->names($u->fresh()), 'تغيّرُ الوصول يسري فوراً');
    }

    public function test_permission_masks_and_narrow_accounts_close_it(): void
    {
        $this->open($this->a);
        $this->assertSame([], $this->names(null));
        $this->assertSame([], $this->names($this->user([], ['tasks' => ['v' => 1]])));
        $this->assertSame([], $this->names($this->user([], ['fin' => ['v' => 1]], [], ['field_rules' => ['fin' => ['total' => 'hide']]])));
        $this->assertSame([], $this->names($this->user([], ['fin' => ['v' => 1]], ['clients' => [(string) Str::uuid()]])));
        $this->assertSame([], $this->names($this->user([], ['fin' => ['v' => 1]], [], ['scope' => 'proj'])));
        $plain = $this->user();
        $this->assertSame(['شركة ألف'], $this->names($plain));
        $this->assertFalse(MirrorScope::seesCustomers($plain));
        $this->assertTrue(MirrorScope::seesCustomers($this->user([], ['fin' => ['v' => 1], 'clients' => ['v' => 1]])));
    }

    public function test_only_the_owner_switches_and_an_unknown_key_stays_shut(): void
    {
        $this->assertFalse(CompanyFeatures::on('no.such.feature', $this->a->id));
        $this->assertFalse(CompanyFeatures::on(MirrorScope::FEATURE, null));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        CompanyFeatures::set($this->user(), MirrorScope::FEATURE, $this->a->id, true, 'محاولة');
    }
}
