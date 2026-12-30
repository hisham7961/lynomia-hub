<?php

namespace Tests\Feature\Law;

use App\Models\Company;
use App\Models\LegalCase;
use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Models\Role;
use App\Models\User;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\LinkDesk;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** ثلاثُ شركات: المفعَّلةُ الأوليان، والثالثةُ مطفأة. واليومُ ثابت */
trait LawFixture
{
    protected const READ = ['v' => 1, 'lawView' => 1];

    protected const WRITE = ['v' => 1, 'lawView' => 1, 'lawEdit' => 1, 'lawPrivate' => 1];

    protected Company $co;

    protected Company $sister;

    protected Company $off;

    protected function bootLaw(string $now = '2027-03-10 09:00'): void
    {
        $this->travelTo(CarbonImmutable::parse($now, config('app.timezone')));
        $this->seedCore();
        Storage::fake('local');
        $this->co = Company::create(['name_ar' => 'متجرُ الواحة', 'country' => 'الكويت', 'type' => 'ذ.م.م', 'reg_no' => '448812', 'currency' => 'د.ك', 'status' => 'نشطة', 'founded' => '2019-05-01']);
        $this->sister = Company::create(['name_ar' => 'توصيلُ الواحة', 'country' => 'الكويت', 'reg_no' => '448812', 'status' => 'نشطة']);
        $this->off = Company::create(['name_ar' => 'مصنعُ التلّ', 'country' => 'الكويت', 'status' => 'نشطة']);
        foreach ([$this->co, $this->sister] as $c) CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $c->id, true, 'تجربة');
    }

    /** @param array<string, int> $companies مفاتيحُ `companies` @param list<string>|null $only شركاتُه @param array<string, mixed> $role */
    protected function person(array $companies = self::READ, ?array $only = null, array $role = []): User
    {
        $matrix = ($role['matrix'] ?? []) + ['companies' => $companies];
        $r = Role::create(['matrix' => $matrix] + $role + ['name' => 'دور ' . Str::random(6), 'scope' => 'all', 'flags' => []]);

        return User::create(['name' => 'شخص ' . Str::random(5), 'email' => Str::random(9) . '@example.test', 'password' => 'Secret!2026x', 'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $only ?? [$this->co->id]]);
    }

    /** @param array<string, mixed> $a */
    protected function entity(array $a = []): LegalEntity
    {
        return LegalEntity::query()->create($a + ['name_ar' => 'شركة الواحة للتجارة ذ.م.م', 'country' => 'KW', 'form' => 'ذ.م.م', 'registration_no' => '448812', 'currency' => 'KWD', 'formed_on' => '2019-05-01', 'status' => 'active']);
    }

    /** @param array<string, mixed> $a */
    protected function lawsuit(array $a = []): LegalCase
    {
        return LegalCase::query()->create($a + ['title' => 'نزاعُ توريدٍ مع المورّد', 'company_id' => $this->co->id, 'kind' => 'نزاع', 'opponent' => 'شركة التوريد', 'status' => 'قيد النظر']);
    }

    /** ربطٌ تُحقِّق منه */
    protected function linked(LegalEntity $e, Company $c): LegalEntityCompany
    {
        return LegalEntityCompany::query()->create(['legal_entity_id' => $e->id, 'company_id' => $c->id, 'state' => 'verified', 'verified_at' => now()]);
    }

    /** @param array<string, string> $value */
    protected function fact(LegalEntity|Company $of, string $key, array $value, string $from = '2024-01-01', ?string $to = null, string $grade = 'asserted'): \App\Models\LegalEntityFact
    {
        return FactBook::insert($of, $key, $value, $from, $to, ['provenance' => $grade, 'created_by' => $this->owner->id]);
    }

    protected function confirmed(User $u): static
    {
        return $this->actingAs($u)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
    }

    protected function seen(LegalEntityCompany $l): string
    {
        return LinkDesk::seen($l->fresh());
    }
}
