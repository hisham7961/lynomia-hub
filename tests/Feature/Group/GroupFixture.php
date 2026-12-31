<?php

namespace Tests\Feature\Group;

use App\Models\Company;
use App\Models\Group\CompanyGroup;
use App\Models\Group\CompanyGroupMember;
use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Models\Role;
use App\Models\User;
use App\Support\Group\Groups;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactBook;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** أمٌّ وابنةٌ في مجموعةٍ منذ أوّل ٢٠٢٦، وغريبةٌ خارجها. واليومُ ثابت */
trait GroupFixture
{
    use InteractsWithMobileAuth, MirrorFixture;

    protected const DOES = ['v' => 1, 'a' => 1, 'e' => 1];

    protected Company $head;

    protected Company $sub;

    protected Company $stranger;

    protected CompanyGroup $group;

    protected function bootGroup(string $now = '2026-07-15 09:00'): void
    {
        $this->travelTo(CarbonImmutable::parse($now, config('app.timezone')));
        $this->bootMirror();
        $this->head = $this->co;
        $this->head->update(['name_ar' => 'القابضة']);
        $this->sub = $this->company('المصنع');
        $this->stranger = $this->company('الغريبة');
        foreach ([$this->head, $this->sub, $this->stranger] as $c) foreach ([Groups::FEATURE, EntityScope::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, (string) $c->id, true, 'تجربة');
        $this->group = $this->grouped('مجموعة الواحة', $this->head, [$this->sub]);
    }

    /** @param list<Company> $others */
    protected function grouped(string $name, Company $head, array $others, string $from = '2026-01-01'): CompanyGroup
    {
        $g = CompanyGroup::query()->create(['name' => $name, 'created_by' => $this->owner->id]);
        $this->joined($g, $head, $from, null, true);
        foreach ($others as $c) $this->joined($g, $c, $from);

        return $g;
    }

    protected function joined(CompanyGroup $g, Company $c, string $from, ?string $to = null, bool $head = false): CompanyGroupMember
    {
        return CompanyGroupMember::query()->create(['group_id' => $g->id, 'company_id' => $c->id, 'is_head' => $head, 'from_day' => $from, 'to_day' => $to, 'basis' => $head ? null : 'أغلبُ الأصوات', 'added_by' => $this->owner->id]);
    }

    /** يقرأ المجموعةَ ودفاترَ أعضائها كلَّها، ويكتب القيود @return array<string, array<string, int>> */
    protected static function groupMatrix(): array
    {
        return ['companies' => ['v' => 1, 'groupView' => 1, 'lawView' => 1, 'lawEdit' => 1, 'lawPrivate' => 1], 'fin' => ['v' => 1, 'fieldsec' => 1], 'entries' => self::DOES, 'accounts2' => ['v' => 1], 'clients' => ['v' => 1], 'banks' => ['v' => 1, 'fieldsec' => 1], 'files' => ['v' => 1]];
    }

    /** @param list<Company>|null $companies @param array<string, array<string, int>> $matrix يغلب ما في المصفوفة @param array<string, mixed> $role */
    protected function member(?array $companies = null, array $matrix = [], array $role = []): User
    {
        $r = Role::query()->create($role + ['name' => 'دور ' . Str::random(6), 'scope' => 'all', 'flags' => [], 'matrix' => $matrix + self::groupMatrix()]);

        return User::query()->create(['name' => 'شخص ' . Str::random(5), 'email' => Str::random(9) . '@example.test', 'password' => 'Secret!2026x', 'password_set_by' => null, 'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now(),
            'companies' => array_map(fn (Company $c) => (string) $c->id, $companies ?? [$this->head, $this->sub])]);
    }

    protected function entityOf(Company $c, string $name): LegalEntity
    {
        $e = LegalEntity::query()->create(['name_ar' => $name, 'country' => 'KW', 'form' => 'ذ.م.م', 'currency' => 'KWD', 'status' => 'active']);
        LegalEntityCompany::query()->create(['legal_entity_id' => $e->id, 'company_id' => $c->id, 'state' => 'verified', 'verified_at' => now()]);

        return $e;
    }

    /** @param array<string, string> $more */
    protected function owns(LegalEntity $of, string $name, string $percent, ?LegalEntity $holder = null, array $more = [], string $from = '2025-01-01', ?string $to = null): void
    {
        FactBook::insert($of, 'shareholder', ['name' => $name, 'percentage' => $percent] + ($holder ? ['holder_entity_id' => (string) $holder->id] : []) + $more, $from, $to, ['provenance' => 'asserted', 'created_by' => $this->owner->id]);
    }
}
