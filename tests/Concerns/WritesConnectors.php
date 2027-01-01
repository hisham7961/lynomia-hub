<?php

namespace Tests\Concerns;

use App\Models\Company;
use App\Models\Connect\ConnectManifest;
use App\Models\Connect\ConnectProposal;
use App\Models\User;
use App\Support\Connect\Build\Builder;
use App\Support\Connect\Build\NotBuilt;
use App\Support\Connect\Build\VersionDesk;
use App\Support\Connect\Build\WrittenManifests;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Manifest\ShippedManifests;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * اثنان يكتبان موصلاتٍ لشركتنا وثالثٌ يعتمدها. وكلُّ نظامٍ فيها مخترع. فوق {@see ConnectWorld} و{@see PlaysAProvider}.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Support/WritesConnectors.php
 */
trait WritesConnectors
{
    protected User $approver;

    protected User $second;

    protected function openTheBuilder(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00:00', 'UTC'));
        $this->openTheWorld();
        $this->openTheWire();
        $this->app->instance(Manifests::class, new Manifests([new ShippedManifests(resource_path('connect')), new WrittenManifests]));
        foreach ([$this->ours, $this->ownBooks, $this->theirs] as $company) $this->mayBuild($company, true);
        $this->approver = $this->personWith(['v' => 1, 'connect' => 1], [$this->ours]);
        $this->second = $this->personWith(['v' => 1, 'connect' => 1], [$this->ours]);
    }

    protected function mayBuild(Company $company, bool $on): void
    {
        CompanyFeatures::set($this->owner, WrittenManifests::FEATURE, (string) $company->id, $on, 'تجربة');
    }

    /** نظامٌ صغيرٌ مخترعٌ يقول طلباتِه @return array<string, mixed> */
    protected static function small(): array
    {
        return [
            'names' => ['en' => 'Invented desk', 'ar' => 'مكتب مخترع'], 'area' => 'own', 'api' => ['version' => '1', 'read_on' => '2026-12-22', 'documents' => ['of' => 'https://desk.example/docs']],
            'settings' => [], 'hosts' => ['api.desk.example'],
            'auth' => ['kind' => 'bearer', 'secrets' => [['key' => 'token', 'names' => ['en' => 'Reading key', 'ar' => 'مفتاح القراءة']]], 'reads' => ['orders.read'], 'how' => ['en' => 'Ask whoever looks after the desk for a key that only reads.', 'ar' => 'اطلب من المسؤول عن المكتب مفتاحاً للقراءة فقط.']],
            'probe' => ['path' => '/v1/me', 'must' => ['id'], 'name' => 'name'], 'sources' => ['kind' => 'store', 'one' => ['key' => 'id', 'name' => 'name', 'currency' => 'currency', 'zone' => 'zone']],
            'limits' => ['every_ms' => 100, 'again_after' => 'Retry-After'],
            'datasets' => ['orders' => [
                'ask' => ['path' => '/v1/orders', 'query' => ['cursor' => '{cursor}', 'since' => '{since}', 'limit' => '{size}'], 'size' => 50], 'rows' => 'orders',
                'pages' => ['kind' => 'cursor', 'param' => 'cursor', 'next' => 'next'], 'by' => ['kind' => 'changed', 'overlap_minutes' => 10, 'as' => 'iso'], 'days' => ['back' => 30], 'every_minutes' => ['least' => 15, 'usual' => 60],
                'map' => ['key' => 'id', 'seen_at' => 'changed_at', 'number' => 'number', 'placed_at' => 'placed_at', 'state' => ['state', 'one_of' => ['open' => 'placed', 'sent' => 'shipped']], 'currency' => 'currency', 'total' => ['total', 'money']],
            ]],
        ];
    }

    /** جوابٌ منه @param array<string, mixed> ...$as */
    protected static function answer(array ...$as): string
    {
        $row = static fn (int $nth, array $one): array => $one + ['id' => "o-{$nth}", 'number' => (string) (1000 + $nth), 'changed_at' => '2026-12-23T10:00:00Z', 'placed_at' => '2026-12-23T09:00:00Z', 'state' => 'open', 'currency' => 'KWD', 'total' => '12.500'];

        return (string) json_encode(['orders' => array_map($row, range(1, max(1, count($as))), $as ?: [[]]), 'next' => null]);
    }

    /** @param  array<string, mixed>|null  $told */
    protected function begun(string $name = 'desk', ?array $told = null, ?User $by = null, ?Company $company = null): ConnectProposal
    {
        $told ??= self::small();
        $one = $this->builder()->begin((string) ($company ?? $this->ours)->id, $name, $told['names'], $by ?? $this->insider);
        $one->update(['told' => ['key' => $one->key, 'version' => 1] + $told]);

        return $one->refresh();
    }

    protected function handedIn(ConnectProposal $one, ?User $by = null): ConnectManifest
    {
        $one->refresh();

        return $this->builder()->handIn($one, 'سبب مخترع', $one->lock_version, $by ?? $this->insider);
    }

    protected function approved(ConnectManifest $one, ?User $by = null): ConnectManifest
    {
        return VersionDesk::approve($one, VersionDesk::seen($one, VersionDesk::before($one)), $by ?? $this->approver);
    }

    /** @param  array<string, mixed>|null  $told */
    protected function inForce(string $name = 'desk', ?array $told = null): ConnectManifest
    {
        return $this->approved($this->handedIn($this->begun($name, $told)));
    }

    /** النسخةُ التالية وقد سُلِّمت @param array<string, mixed> $changed ما يتبدّل من خطوة */
    protected function nextOf(ConnectManifest $version, string $step, array $changed): ConnectManifest
    {
        $next = $this->builder()->goOnFrom($version, $this->insider);

        return $this->handedIn($this->builder()->put($next, $step, $changed, $next->lock_version, $this->insider));
    }

    protected function builder(): Builder
    {
        return app(Builder::class);
    }

    /** أكّد هويّتَه قبل قليل */
    protected function confirmed(): static
    {
        return $this->withSession(['stepup.ok_until' => now()->addHour()->timestamp]);
    }

    /** ما كُتب في القاعدة من خلف الباب @param array<string, mixed> $as */
    protected static function behindTheDoor(ConnectManifest $one, array $as): void
    {
        DB::table('connect_manifests')->where('id', $one->id)->update($as);
    }

    protected function assertNotBuilt(string $why, Closure $does): NotBuilt
    {
        try {
            $does();
        } catch (NotBuilt $not) {
            self::assertSame([$why], $not->problems);

            return $not;
        }
        self::fail("لم يُمنع: {$why}");
    }
}
