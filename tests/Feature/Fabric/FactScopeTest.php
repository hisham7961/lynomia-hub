<?php

namespace Tests\Feature\Fabric;

use App\Models\Company;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSource;
use App\Models\Role;
use App\Models\User;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\FactScope;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** من يقرأ حقائقَ المصادر، وفي أيِّ شركة، ومتى يُعدّ المصدرُ مسنَداً */
class FactScopeTest extends TestCase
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
        foreach ([$this->a, $this->b] as $c) CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $c->id, true, 'تجربة');
    }

    /** @param array<string, array<string, int>> $matrix @param array<string, mixed> $role */
    private function reader(array $matrix, array $companies = [], array $role = []): User
    {
        $r = Role::create($role + ['name' => 'دور ' . Str::random(6), 'scope' => 'all', 'flags' => [], 'matrix' => $matrix]);

        return User::create(['name' => 'قارئ', 'email' => Str::random(8) . '@example.test', 'password' => 'Secret!2026x', 'role_id' => $r->id,
            'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies]);
    }

    public function test_it_is_closed_until_the_owner_opens_it_for_each_company(): void
    {
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->b->id, false, 'إيقاف');

        $this->assertSame([(string) $this->a->id], FactScope::companies('selling', $this->owner));
        $this->assertSame([], FactScope::companies('selling', $this->owner, [(string) $this->b->id]));
    }

    public function test_each_area_needs_its_own_modules_on_top_of_the_company_figures(): void
    {
        $all = array_unique(array_merge(['fin'], ...array_values(array_column(FactScope::AREAS, 'modules'))));
        foreach (array_keys(FactScope::AREAS) as $area) {
            $full = $this->reader(array_fill_keys($all, ['v' => 1, 'fieldsec' => 1]));
            $this->assertNull(FactScope::denied($area, $full), $area);
            foreach (array_merge(['fin'], FactScope::AREAS[$area]['modules']) as $missing) {
                $less = $this->reader(array_fill_keys(array_diff($all, [$missing]), ['v' => 1, 'fieldsec' => 1]));
                $this->assertNotNull(FactScope::denied($area, $less), "{$area} بلا {$missing}");
                $this->assertSame([], FactScope::companies($area, $less));
            }
        }
    }

    public function test_every_dataset_belongs_to_a_known_area(): void
    {
        foreach (Datasets::all() as $key => $set) {
            $this->assertArrayHasKey($set->area, FactScope::AREAS, $key);
            $this->assertTrue($set->isStanding() || isset($set->fields[$set->moment]), "{$key}: لا حقلَ يقول متى");
            foreach ($set->children as $child) $this->assertSame($set->area, $child->area);
        }
        $this->assertSame(['about', 'other_side'], array_values(array_intersect(['about', 'other_side'], Datasets::get('movements')->withheld())));
    }

    public function test_a_reader_gets_only_the_companies_they_may_see_and_a_filter_never_widens(): void
    {
        $u = $this->reader(['fin' => ['v' => 1]], [(string) $this->a->id]);

        $this->assertSame([(string) $this->a->id], FactScope::companies('selling', $u));
        $this->assertSame([], FactScope::companies('selling', $u, [(string) $this->b->id]));
        $u->forceFill(['companies' => [(string) $this->b->id]])->save();
        $this->assertSame([(string) $this->b->id], FactScope::companies('selling', $u->fresh()), 'تغيّرُ الوصول يسري فوراً');
    }

    public function test_the_query_is_held_to_those_companies_and_to_what_still_stands(): void
    {
        $u = $this->reader(['fin' => ['v' => 1]], [(string) $this->a->id]);
        $q = FactScope::query('orders', $u);

        $this->assertContains((string) $this->a->id, $q->getBindings());
        $this->assertNotContains((string) $this->b->id, $q->getBindings());
        $this->assertStringContainsString('gone_at', $q->toSql());
        $this->assertStringContainsString('is_test', $q->toSql());
        // من لا شركةَ له لا يقع على شيء، ولا يصير الشرطُ «الكلّ»
        $this->assertStringContainsString('0 = 1', FactScope::query('movements', $u)->toSql());
    }

    public function test_a_hidden_balance_closes_the_bank_and_hidden_numbers_hide_its_words(): void
    {
        $bank = ['fin' => ['v' => 1], 'banks' => ['v' => 1, 'fieldsec' => 1]];
        $sees = $this->reader($bank);
        $noNumber = $this->reader($bank, [], ['field_rules' => ['banks' => ['iban' => 'hide']]]);
        $noBalance = $this->reader($bank, [], ['field_rules' => ['banks' => ['balance' => 'hide']]]);

        $this->assertTrue(FactScope::seesBankWords($sees));
        $this->assertNull(FactScope::denied('bank', $noNumber));
        $this->assertFalse(FactScope::seesBankWords($noNumber));
        $this->assertSame('الأرصدةُ محجوبةٌ عن دورك', FactScope::denied('bank', $noBalance));
    }

    public function test_one_thing_at_a_provider_stands_with_one_company_at_a_time(): void
    {
        $account = ConnectAccount::create(['company_id' => $this->a->id, 'provider' => 'shopify', 'name' => 'المتجر', 'state' => ConnectAccount::ACTIVE]);
        $row = fn (Company $c, string $state, ?string $live) => ConnectSource::create(['company_id' => $c->id, 'held_by' => $this->a->id, 'connect_account_id' => $account->id,
            'kind' => 'store', 'source_key' => 'Shop-1', 'live_key' => $live, 'name' => 'المتجر', 'state' => $state]);
        $row($this->a, ConnectSource::ENDED, null);
        $row($this->a, ConnectSource::ENDED, null);
        $now = $row($this->b, ConnectSource::GIVEN, 'Shop-1');
        // المفتاحُ حسّاسٌ لحالة الأحرف: «shop-1» شيءٌ آخر عند المزوّد
        $row($this->a, ConnectSource::FOUND, 'shop-1');

        $this->assertSame((string) $this->b->id, SourceScope::of($now)->company);
        $this->assertSame('shopify', SourceScope::of($now)->provider);

        $this->expectException(QueryException::class);
        $row($this->a, ConnectSource::GIVEN, 'Shop-1');
    }

    public function test_a_source_nobody_gave_is_no_scope(): void
    {
        $account = ConnectAccount::create(['company_id' => $this->a->id, 'provider' => 'shopify', 'name' => 'المتجر']);
        $found = ConnectSource::create(['company_id' => $this->a->id, 'held_by' => $this->a->id, 'connect_account_id' => $account->id, 'kind' => 'store', 'source_key' => '1', 'live_key' => '1', 'name' => 'متجر', 'state' => ConnectSource::FOUND]);

        $this->expectException(\LogicException::class);
        SourceScope::of($found);
    }
}
