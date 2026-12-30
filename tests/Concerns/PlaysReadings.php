<?php

namespace Tests\Concerns;

use App\Models\Company;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Contracts\GivesManifests;
use App\Support\Connect\Contracts\Page;
use App\Support\Connect\Contracts\ReadsASource;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\Wanted;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Runs\AccountState;
use App\Support\Connect\Runs\Due;
use App\Support\Connect\Runs\AccountHealth;
use App\Support\Connect\Runs\Runner;
use App\Support\Fabric\Contracts\Covered;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\TellsHowFarASourceGoes;
use App\Support\Fabric\FactScope;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Closure;
use Generator;

/**
 * قراءاتٌ مزوّدُها نصٌّ مكتوب: أيُّ صفحاتٍ تأتي، وما الذي ينكسر بينها. البياناتُ مخترعة، وكلُّ ما وراء القارئ هو الحقيقيّ.
 * فوق {@see ConnectWorld} و{@see PlaysAProvider}.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Support/PlaysReadings.php
 */
trait PlaysReadings
{
    /** @var list<Wanted> ما سُئل عنه المزوّد، بالدور */
    private array $wanted = [];

    private function openTheReadings(): void
    {
        $this->openTheWorld();
        $this->openTheWire();
    }

    /**
     * مصدرٌ من متجرٍ يُقرأ، ونوعٌ منه. لم يُقرأ شيءٌ بعد، والجديدُ يبدأ الآن.
     *
     * @param  array<string, mixed>  $as  أعمدةُ النوع
     * @return array{0: ConnectSource, 1: ConnectStream}
     */
    private function readFrom(Company $company, string $shape = 'shape_shop', string $dataset = 'orders', array $as = [], string $key = 'store-1'): array
    {
        [, $source] = $this->connected($this->shape($shape), $company, key: $key);

        return [$source, $this->streamOf($source, $dataset, $as)];
    }

    /** @param  array<string, mixed>  $as */
    private function streamOf(ConnectSource $source, string $dataset = 'orders', array $as = []): ConnectStream
    {
        return ConnectStream::query()->create($as + [
            'company_id' => $source->company_id, 'connect_source_id' => $source->id, 'dataset' => $dataset, 'is_on' => true, 'every_minutes' => 60, 'on_since' => now(), 'mark_at' => now()->subHour(), 'next_at' => now()->addHour(),
        ])->refresh();
    }

    /**
     * ما يعطيه المزوّدُ لأيِّ قراءةٍ من الآن.
     *
     * @param  Closure(Wanted, ConnectSource): iterable<Page>  $script
     */
    private function theProviderGives(Closure $script): void
    {
        $this->wanted = [];
        $this->app->instance(ReadsASource::class, new class(function (Wanted $wanted, ConnectSource $source) use ($script): iterable {
            $this->wanted[] = $wanted;

            return $script($wanted, $source);
        }) implements ReadsASource
        {
            public function __construct(private readonly Closure $script) {}

            public function pages(ConnectSource $source, string $dataset, Wanted $wanted): Generator
            {
                yield from ($this->script)($wanted, $source);
            }
        });
    }

    /** طلبٌ من متجرٍ مخترع */
    private static function order(string $key, string $seenAt, string $total = '10.500', string $placedAt = '2026-12-20T09:00:00Z'): Row
    {
        return new Row($key, CarbonImmutable::parse($seenAt, 'UTC'), ['number' => '#'.$key, 'placed_at' => CarbonImmutable::parse($placedAt, 'UTC'), 'state' => 'placed', 'currency' => 'KWD', 'total' => $total]);
    }

    /**
     * @param  list<Row>  $rows
     * @param  array<string, mixed>|null  $cursor
     * @param  list<array{key: ?string, why: string, field: ?string, given?: ?string}>  $refused
     */
    private static function page(array $rows, bool $isLast = true, ?array $cursor = null, array $refused = []): Page
    {
        return new Page($rows, $refused, $cursor, $isLast);
    }

    /** شريحةٌ واحدةٌ منها */
    private function slice(ConnectRun $run, int $pages = Runner::SLICE_PAGES): ?int
    {
        return app(Runner::class)->take((string) $run->id, pages: $pages);
    }

    /** شريحةٌ بعد شريحةٍ حتى لا يلزم أن يعود أحد، والساعةُ تمضي بقدر ما تنتظر كلٌّ منها */
    private function carry(ConnectRun $run, int $most = 60): ConnectRun
    {
        while ($most-- > 0 && ($seconds = $this->slice($run)) !== null) {
            if ($seconds > 0) $this->travel($seconds + 1)->seconds();
        }

        return $this->now($run);
    }

    /**
     * @template T of ConnectRun|ConnectStream
     *
     * @param  T  $one
     * @return T
     */
    private function now(ConnectRun|ConnectStream $one): ConnectRun|ConnectStream
    {
        return $one::query()->findOrFail($one->id);
    }

    /** ما يفعله كلَّ دقيقةٍ مَن ينظر فيما حان @return array{gone_on: int, asked: int, mended: int, late: int} */
    private function minute(): array
    {
        return app(Due::class)->work(CompanyFeatures::onlyEnabled(FactScope::FEATURE));
    }

    private function covered(ConnectSource $source, string $dataset = 'orders'): Covered
    {
        return app(TellsHowFarASourceGoes::class)->of((string) $source->company_id, [(string) $source->id], $dataset)[(string) $source->id];
    }

    private function healthOf(ConnectAccount|ConnectSource $of, ?Company $company = null): AccountState
    {
        $account = ConnectAccount::query()->findOrFail($of instanceof ConnectSource ? $of->connect_account_id : $of->id);

        return app(AccountHealth::class)->of($account, [(string) ($company->id ?? $of->company_id)]);
    }

    /** البياناتُ من الاختبار نفسِه، بنسخها @param  array<int, array<string, mixed>>  $versions */
    private function theManifestsAre(array $versions, string $provider = 'shape_shop'): void
    {
        $this->app->instance(Manifests::class, new Manifests([new class($versions, $provider) implements GivesManifests
        {
            /** @param  array<int, array<string, mixed>>  $versions */
            public function __construct(private readonly array $versions, private readonly string $provider) {}

            public function origin(): string
            {
                return ConnectAccount::SHIPPED;
            }

            public function all(?string $company = null): array
            {
                return [$this->versions[array_key_last($this->versions)]];
            }

            public function find(string $provider, ?int $version, string $company): ?array
            {
                return $provider === $this->provider ? $this->versions[$version ?? array_key_last($this->versions)] ?? null : null;
            }
        }]));
    }

    private static function refused(string $why, ?string $detail = null, ?int $after = null): Refused
    {
        return new Refused($why, $detail, againAfter: $after);
    }
}
