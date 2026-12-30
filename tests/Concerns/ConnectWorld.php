<?php

namespace Tests\Concerns;

use App\Models\Company;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSource;
use App\Models\Role;
use App\Models\User;
use App\Support\Connect\Contracts\NamesAPerson;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\Taken;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\FactScope;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * شركاتٌ مخترعةٌ يُجرَّب عليها المحرّك.
 *
 * مفعَّلةٌ فيها القدرة: `$ours` و`$ownBooks` و`$theirs`. ومطفأة: `$twoBooks`.
 * الناس: `$owner` المالك؛ و`$insider` يحمل مفتاحَ `connect` في شركاتنا الثلاث؛ و`$ofOne` في `$ours` وحدها؛
 * و`$stranger` في `$theirs` وحدها.
 */
trait ConnectWorld
{
    protected Company $ours;

    protected Company $ownBooks;

    protected Company $theirs;

    protected Company $twoBooks;

    protected User $insider;

    protected User $ofOne;

    protected User $stranger;

    /** حتى يُدمج بابُ الحقائق، وnull بعده */
    protected ?StandInForTheFacts $facts = null;

    protected function openTheWorld(): void
    {
        $this->seedCore();
        if (! $this->app->bound(TakesFactsIn::class)) {
            $this->facts = new StandInForTheFacts;
            $this->app->instance(TakesFactsIn::class, $this->facts);
            $this->app->instance(NamesAPerson::class, $this->facts);
        }
        [$this->ours, $this->ownBooks, $this->theirs, $this->twoBooks] = array_map(static fn (string $name): Company => Company::create(['name_ar' => $name]), ['شركتنا المخترعة', 'دفاترنا وحدها', 'شركة غيرنا', 'شركتنا المطفأة']);
        foreach ([$this->ours, $this->ownBooks, $this->theirs] as $company) $this->turn($company, true);
        $this->insider = $this->personWith(['v' => 1, 'connect' => 1], [$this->ours, $this->ownBooks, $this->twoBooks]);
        $this->ofOne = $this->personWith(['v' => 1, 'connect' => 1], [$this->ours]);
        $this->stranger = $this->personWith(['v' => 1, 'connect' => 1], [$this->theirs]);
    }

    /** ما يُقرأ من جداول الحقائق نفسِها ينتظرها */
    protected function needsTheFacts(): void
    {
        Schema::hasTable('fabric_records') || $this->markTestSkipped('ينتظر جداولَ الحقائق (فريق «الحقائق ٧»)');
    }

    protected function turn(Company $company, bool $on): void
    {
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $company->id, $on, 'تجربة');
    }

    /**
     * @param  array<string, int>  $apis  ما يحمله على وحدة `apis`
     * @param  list<Company>  $companies
     * @param  array<string, array<string, int>>  $more
     */
    protected function personWith(array $apis, array $companies, array $more = []): User
    {
        $role = Role::create(['name' => 'دور '.Str::random(8), 'scope' => 'all', 'flags' => [], 'matrix' => ['apis' => $apis] + $more]);

        return User::create([
            'name' => 'شخص مخترع '.Str::random(4), 'email' => Str::lower(Str::random(10)).'@example.test', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط',
            'password_changed_at' => now(), 'companies' => array_map(static fn (Company $one): string => (string) $one->id, $companies),
        ]);
    }

    /** @param  array<string, mixed>  $as */
    protected function accountOf(Company $company, string $provider = 'shape_shop', array $as = []): ConnectAccount
    {
        return ConnectAccount::query()->create($as + [
            'company_id' => $company->id, 'provider' => $provider, 'name' => 'حساب مخترع '.$provider, 'state' => ConnectAccount::ACTIVE, 'manifest_version' => 1,
            'created_by' => $this->owner->id, 'state_by' => $this->owner->id,
        ])->refresh();
    }

    /** ما في حسابٍ أسنده شخصٌ إلى شركة: التي تملك الحساب أو غيرها @param  array<string, mixed>  $as */
    protected function giveSource(ConnectAccount $account, Company $to, string $kind = 'store', string $key = 'store-1', array $as = []): ConnectSource
    {
        $state = $as['state'] ?? ConnectSource::GIVEN;

        return ConnectSource::query()->create($as + [
            'connect_account_id' => $account->id, 'held_by' => $account->company_id, 'company_id' => $to->id, 'kind' => $kind, 'source_key' => $key, 'live_key' => $state === ConnectSource::ENDED ? null : $key,
            'name' => 'مصدر مخترع '.$key, 'currency' => 'KWD', 'zone' => 'Asia/Kuwait', 'is_tax_inside' => false, 'state' => $state, 'given_at' => now(), 'given_by' => $this->owner->id,
        ])->refresh();
    }

    /**
     * صفوفُ نوعٍ من الباب الوحيد الذي تدخل منه حقيقة.
     *
     * @param  list<Row|array<string, mixed>>  $rows
     */
    protected function takeIn(ConnectSource $source, string $dataset, array $rows, ?Taking $how = null): Taken
    {
        return app(TakesFactsIn::class)->take(SourceScope::of($source), $dataset, array_map(static fn (Row|array $row): Row => $row instanceof Row ? $row : new Row(
            key: (string) $row['key'],
            seenAt: isset($row['seen_at']) ? CarbonImmutable::parse($row['seen_at'], 'UTC')->utc() : null,
            values: array_diff_key($row, array_flip(['key', 'seen_at', 'is_gone', 'children'])),
            children: $row['children'] ?? [],
            isGone: $row['is_gone'] ?? false,
        ), $rows), $how ?? new Taking(Taking::INCREMENTAL, 'invented', 1));
    }
}
