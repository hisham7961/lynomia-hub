<?php

namespace Tests\Concerns;

use App\Models\Company;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectHost;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Contracts\KnowsTheNumbers;
use App\Support\Connect\Contracts\Page;
use App\Support\Connect\Contracts\ReadsASource;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\Wanted;
use App\Support\Connect\Contracts\WhichNumbers;
use App\Support\Connect\Manifest\Blanks;
use App\Support\Connect\Manifest\Made;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Manifest\ShippedManifests;
use App\Support\Connect\Way\Destinations;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\PostCondition;

/**
 * مزوّدٌ مخترعٌ في الطرف الآخر من البوّابة الحقيقيّة: الأسماءُ تقود إلى عنوانٍ عامّ، والإجاباتُ من
 * `tests/Fixtures/connect/<المزوّد>` أو من الاختبار، وما سُئل يُكتب. فوق {@see ConnectWorld}.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Support/PlaysAProvider.php
 */
trait PlaysAProvider
{
    private array $leadsTo = [];

    private array $sent = [];

    private array $played = [];

    private array $notAReading = [];

    private ?string $reading = null;

    private function openTheWire(array $folders = [], bool $clockGoesOn = false): void
    {
        Sleep::fake(syncWithCarbon: $clockGoesOn);
        Cache::flush();
        // سطرُ كلِّ سؤالٍ `info`، و`LOG_LEVEL` الافتراضيُّ `warning` لا يكتبه: هنا يُسمع كلُّه، ولا يُكتب في ملفّ
        config(['logging.default' => 'null']);
        $this->app->instance('hub.dns', fn (string $host): array => $this->leadsTo[$host] ?? ['93.184.216.34']);
        $this->app->instance(Manifests::class, new Manifests(array_map(static fn (string $folder): ShippedManifests => new ShippedManifests($folder), [resource_path('connect'), base_path('tests/Fixtures/connect/_shape'), ...$folders])));
    }

    private function connected(Manifest $manifest, Company $company, array $settings = [], ?Company $to = null, string $key = 'store-1', ?string $currency = 'KWD'): array
    {
        $settings += array_map(static fn (array $one): string => (string) ($one['example'] ?? $one['one_of'][0] ?? 'x'), $manifest->settings);
        $account = $this->accountOf($company, $manifest->key, ['settings' => $settings, 'manifest_version' => $manifest->version]);

        foreach ($manifest->secrets() as $secret) {
            ConnectSecret::query()->create(['company_id' => $company->id, 'connect_account_id' => $account->id, 'key' => $secret, 'sealed' => self::secretOf($manifest, $secret, (string) $account->id), 'given_by' => $this->owner->id]);
        }

        foreach ($manifest->hosts as $written) {
            $own = Manifest::ownHost($written);

            if ($own !== null) {
                ConnectHost::query()->firstOrCreate(['company_id' => $company->id, 'host' => $settings[$own]], ['why' => 'مخترع', 'state' => ConnectHost::APPROVED, 'asked_by' => $this->insider->id, 'asked_at' => now(), 'decided_by' => $this->owner->id, 'decided_at' => now()]);
            }
        }

        return [$account, $this->giveSource($account, $to ?? $company, $manifest->told['sources']['kind'], $key, ['currency' => $currency])];
    }

    private static function secretOf(Manifest $manifest, string $secret, string $account): string
    {
        static $keys = [];
        $kind = $manifest->auth['assertion']['kind'] ?? $manifest->auth['by'] ?? null;

        if (str_contains($secret, 'private_key') && in_array($kind, ['jwt_es256', 'jwt_rs256'], true)) {
            if (! isset($keys[$kind])) {
                $made = openssl_pkey_new($kind === 'jwt_es256' ? ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'] : ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
                openssl_pkey_export($made, $keys[$kind]);
            }

            return $keys[$kind];
        }

        return "invented-{$secret}-of-{$account}";
    }

    private function provider(Manifest $manifest, array $answers = [], array $settings = [], ?string $folder = null): void
    {
        $folder ??= base_path('tests/Fixtures/connect/'.(str_starts_with($manifest->key, 'shape_') ? '_shape/' : '').$manifest->key);
        [$this->sent, $this->played] = [[], []];
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($manifest, $answers, $folder): PromiseInterface {
            $this->sent[] = $request;
            $of = $this->readingOf($manifest, $request);
            $turn = $this->played[$of] = ($this->played[$of] ?? 0) + 1;

            if (isset($answers[$of])) {
                $one = $answers[$of][min($turn, count($answers[$of])) - 1];

                return $one instanceof \Closure ? $one($request) : $one;
            }

            if ($of === 'auth' && $manifest->auth['gives']['token'] === Manifest::COOKIES) {
                return Http::response([], 200, ['Set-Cookie' => ["session=invented-{$turn}; Path=/; Expires=Wed, 30 Dec 2026 10:00:00 GMT; HttpOnly", "seen={$turn}; Secure"]]);
            }

            if ($of === 'auth') {
                return Http::response(array_reduce(array_keys((array) $manifest->auth['gives']), static function (array $told, string $what) use ($manifest, $turn): array {
                    $told[$manifest->auth['gives'][$what]] = ['token' => "invented-short-{$turn}", 'lasts' => 3_600, 'lasting' => "invented-lasting-{$turn}", 'scopes' => implode(' ', $manifest->auth['reads'])][$what];

                    return $told;
                }, []));
            }

            return self::fromFile($folder, $of, $turn);
        });
    }

    private static function fromFile(string $folder, string $of, int $turn): PromiseInterface
    {
        $files = array_values(array_filter(glob("{$folder}/{$of}*") ?: [], static fn (string $file): bool => preg_match('~/'.preg_quote($of, '~').'(?:-\d+)?\.(?:json|csv|xml|txt|gz|zip)$~D', $file) === 1));
        natsort($files);
        $file = $files[min($turn, count($files)) - 1] ?? throw new \LogicException("Nobody invented an answer to {$of} in {$folder}.");
        $head = (string) preg_replace('/\.[a-z]+$/', '.head.json', $file);
        $kind = ['json' => 'application/json', 'csv' => 'text/csv', 'xml' => 'application/xml', 'gz' => 'application/octet-stream'][pathinfo($file, PATHINFO_EXTENSION)] ?? 'text/plain';

        return Http::response((string) file_get_contents($file), 200, ['Content-Type' => $kind, ...(is_file($head) ? (array) json_decode((string) file_get_contents($head), true) : [])]);
    }

    private function readingOf(Manifest $manifest, Request $request): string
    {
        $asked = $request->method().' '.$request->url();

        try {
            $of = $this->questionOf($manifest, $request);
        } catch (\LogicException $nobodyNamesIt) {
            $this->notAReading[] = "{$manifest->key}: {$asked}, which no manifest names";

            throw $nobodyNamesIt;
        }

        $may = match (true) {
            $of === 'auth' => ['GET', 'POST'],
            str_ends_with($of, '.lies_at') => ['GET'],
            default => array_intersect([$manifest->asks[$of]->method], ['GET', 'POST']),
        };
        in_array($request->method(), $may, true) || $this->notAReading[] = "{$manifest->key}: {$asked}, asked as {$of}";

        return $of;
    }

    #[PostCondition]
    protected function nothingWasAskedButReadings(): void
    {
        if ($this->notAReading !== []) {
            self::fail("A provider is asked what its manifest names as a reading, and nothing else:\n - ".implode("\n - ", array_unique($this->notAReading)));
        }
    }

    private function questionOf(Manifest $manifest, Request $request): string
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        foreach (array_filter([$manifest->auth['ask'] ?? null, $manifest->auth['consent']['ask'] ?? null]) as $ask) {
            if (Blanks::fits($ask['path'], $path, isPath: true)) {
                return 'auth';
            }
        }

        $made = $this->reading === null ? null : ($manifest->datasets[$this->reading]->made ?? null);
        $host = (string) parse_url($request->url(), PHP_URL_HOST);

        if ($made !== null && ($made->isNamed($host) || $made->isOfAFamily($host))) {
            return "{$this->reading}.lies_at";
        }

        $query = [];

        foreach (array_filter(explode('&', (string) parse_url($request->url(), PHP_URL_QUERY))) as $one) {
            [$name, $value] = explode('=', $one, 2) + [1 => ''];
            $query[urldecode($name)] = urldecode($value);
        }

        [$found, $most] = [null, PHP_INT_MIN];

        foreach (array_filter($manifest->asks, fn (string $of): bool => explode('.', $of)[0] === $this->reading, ARRAY_FILTER_USE_KEY) + $manifest->asks as $of => $asked) {
            $body = $request->method() === 'POST' ? (array) json_decode($request->body(), true) : [];

            if ($asked->method === $request->method() && ($asked->path === '*' || Blanks::fits($asked->path, $path, isPath: true)) && (! $asked->isGraph() || ($asked->body['query'] ?? null) === ($body['query'] ?? null))

                && ($asked->body === null || $asked->isGraph() || $asked->bodyAs !== 'json' || Blanks::fits($asked->body, $body))
                && Arr::every($asked->headers, static fn (string $value, string $name): bool => Blanks::in($value) === [] ? $request->header($name) === [$value] : ! in_array($request->header($name)[0] ?? 'a word nobody knows', ['', $value], true))) {
                $names = array_keys($asked->query);
                $isFixed = static fn (string $name): bool => is_scalar($asked->query[$name]) && ! str_contains((string) $asked->query[$name], '{');
                $asks = array_intersect_key($query, array_flip($names));

                $fixed = array_filter($names, static fn (string $name): bool => $isFixed($name));
                $same = array_filter($fixed, static fn (string $name): bool => ($query[$name] ?? null) === (string) $asked->query[$name]);
                $shares = 300 * count($same) - 200 * count($fixed) + 2 * count($asks) - count($query);
                [$found, $most] = $shares > $most ? [$of, $shares] : [$found, $most];
            }
        }

        return $found ?? throw new \LogicException('Something was asked that no manifest names: '.$request->method().' '.$path);
    }

    private function theseNumbers(array $lists): void
    {
        $this->app->instance(KnowsTheNumbers::class, new class($lists) implements KnowsTheNumbers
        {
            public function __construct(private readonly array $lists) {}

            public function toAsk(ConnectSource $source, WhichNumbers $which, ?string $after, int $most): array
            {
                $lists = array_filter($this->lists, static fn (array $one): bool => $after === null || $one[0] > $after);

                return Arr::first($lists) ?? [];
            }

            public function hasAny(ConnectSource $source, WhichNumbers $which): bool
            {
                return $this->lists !== [];
            }
        });
    }

    private function readOut(ConnectSource $source, string $dataset, ?Wanted $wanted = null): array
    {
        $pages = [];
        $this->reading = $dataset;
        $made = $this->madeOf($source, $dataset);
        $wanted ??= new Wanted('incremental', since: now()->subDay()->toImmutable());

        try {
            foreach (app(ReadsASource::class)->pages($source, $dataset, $wanted) as $page) {
                $pages[] = $page;
            }
        } catch (Refused $refused) {
            if ($made !== null && $refused->detail === 'report_not_ready') {
                $this->travel(max($made->againAfter, 60 * intdiv($made->mostMinutes, 8)))->seconds();
                $further = $this->readOut($source, $dataset, new Wanted($wanted->mode, $wanted->since, $wanted->days, Arr::last($pages)->cursor));

                return ['pages' => array_values(array_filter([...$pages, ...$further['pages']], static fn (Page $page): bool => ! $page->isWaiting)), 'refused' => $further['refused']];
            }

            return ['pages' => $pages, 'refused' => $refused];
        }

        return ['pages' => $pages, 'refused' => null];
    }

    private function madeOf(ConnectSource $source, string $dataset): ?Made
    {
        $account = ConnectAccount::query()->find($source->connect_account_id);

        return $account === null ? null : (app(Manifests::class)->of($account)->datasets[$dataset]->made ?? null);
    }

    private function shape(string $key): Manifest
    {
        return Manifest::of(require base_path("tests/Fixtures/connect/_shape/{$key}.php"));
    }

    private static function settingsOf(ConnectAccount $account, Manifest $manifest): array
    {
        return Destinations::settings($account, $manifest);
    }
}
