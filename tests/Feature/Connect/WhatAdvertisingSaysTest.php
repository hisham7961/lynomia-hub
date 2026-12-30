<?php

namespace Tests\Feature\Connect;

use App\Support\Connect\Adapters\Shapes\AppleAds;
use App\Support\Connect\Adapters\Shapes\Landing;
use App\Support\Connect\Contracts\Page;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Manifest\ManifestCheck;
use App\Support\Fabric\Contracts\Row;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\TestCase;

/**
 * ما يقوله الإعلانُ والموقعُ والبحثُ على طريقته، وما لا يُطلب ولا يُجمع أبداً.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Connect/WhatAdvertisingSaysTest.php
 */
class WhatAdvertisingSaysTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use RefreshDatabase;

    private const PROVIDERS = ['meta_ads', 'google_ads', 'snapchat_ads', 'ga4', 'search_console', 'apple_ads', 'microsoft_ads', 'amazon_ads', 'own_marketing'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00:00', 'UTC'));
        $this->openTheWorld();
        $this->openTheWire(clockGoesOn: true);
    }

    public static function providers(): iterable
    {
        foreach (self::PROVIDERS as $one) {
            yield $one => [$one];
        }
    }

    #[Test]
    #[DataProvider('providers')]
    public function no_right_to_change_a_campaign_is_asked_for_in_silence(string $provider): void
    {
        $auth = $this->manifest($provider)->auth;
        $wide = array_filter($auth['reads'], static fn (string $one): bool => ! preg_match('/read|analytics\.readonly|webmasters\.readonly/', $one));

        self::assertTrue($wide === [] || trim(($auth['wide']['en'] ?? '')) !== '' && trim($auth['wide']['ar'] ?? '') !== '', $provider.' asks for '.implode(', ', $wide));
        self::assertSame([], array_intersect($auth['reads'], $auth['refuses'] ?? []));
    }

    #[Test]
    #[DataProvider('providers')]
    public function nobody_is_asked_for_by_name(string $provider): void
    {
        $told = $this->manifest($provider)->told;
        $asked = strtolower((string) json_encode(array_map(static fn (array $one): array => array_intersect_key($one, array_flip(['ask', 'map', 'with', 'parts', 'beside'])), $told['datasets'])));

        foreach (['custom_audience', 'customaudience', 'targeting', 'user_list', 'userid', 'user_id', 'clientid', 'recipient', 'email_address', 'subscriber'] as $word) {
            self::assertStringNotContainsString($word, $asked, "{$provider} asks for {$word}");
        }
    }

    #[Test]
    public function a_click_is_counted_before_a_view_and_never_with_it(): void
    {
        foreach (['meta_ads' => ['7d_click', '1d_view'], 'apple_ads' => ['tap', 'view']] as $provider => $ways) {
            $of = $provider === 'meta_ads' ? 'window' : 'model';
            $claims = array_merge(...array_map(static fn (Row $one): array => $one->children['ad_claims'] ?? [], $this->rowsOf($provider, 'ad_days', $provider === 'apple_ads' ? '555123456' : null)));
            $seen = array_values(array_unique(array_filter(array_map(static fn (array $one): ?string => $one[$of] ?? null, $claims))));
            self::assertSame($ways, $seen, $provider);
            self::assertSame([$ways[0]], array_values(array_unique(array_column(array_filter($claims, static fn (array $one): bool => $one['is_counted']), $of))), $provider);
        }
    }

    #[Test]
    public function a_day_begins_at_midnight_of_the_account(): void
    {
        $this->rowsOf('snapchat_ads', 'ad_days');
        $asked = array_values(array_filter(array_map(static fn (Request $one): string => $one->url(), $this->sent), static fn (string $one): bool => str_contains($one, '/stats?')));
        parse_str((string) parse_url($asked[0], PHP_URL_QUERY), $query);
        self::assertStringEndsWith('T00:00:00.000+03:00', $query['start_time']);
        self::assertSame('2026-12-24T00:00:00.000+03:00', $query['end_time'], 'the end is the first moment that does not belong to it any more');
    }

    #[Test]
    public function a_campaign_without_its_days_goes_on_to_be_refused(): void
    {
        $told = ['metadata' => ['id' => 71], 'totalMetrics' => ['taps' => 4]];
        self::assertSame([$told], (new AppleAds)->shape('ad_days', $told));
        self::assertSame([], (new AppleAds)->shape('ad_days', ['metadata' => ['id' => 71], 'granularMetrics' => []]));
    }

    #[Test]
    public function of_an_address_only_the_way_is_kept(): void
    {
        self::assertSame('/winter/oud', Landing::path('https://shop.example/winter/oud?fbclid=IwAR0x&email=somebody%40invented.example#top'));
        self::assertSame('/', Landing::path('https://shop.example'));
        self::assertNull(Landing::path('javascript:alert(1)'));
        self::assertNull(Landing::path(['https://shop.example/a']));
    }

    #[Test]
    public function the_page_about_marketing_of_ones_own_shows_what_is_read(): void
    {
        preg_match_all('/```json\n(.*?)\n```/s', (string) file_get_contents(base_path('docs/connect/OWN_MARKETING.md')), $shown);
        [$who, $campaigns, $days, $visits] = array_map(static fn (string $one): array => json_decode($one, true, flags: JSON_THROW_ON_ERROR), $shown[1]);
        $file = static fn (string $one): array => json_decode((string) file_get_contents(base_path("tests/Fixtures/connect/own_marketing/{$one}.json")), true);
        $day = array_diff_key($file('ad_days-2')['days'][0], ['recipients' => null]);

        self::assertSame([$file('probe'), $file('campaigns-1'), $file('web_days-1')], [$who, $campaigns, $visits]);
        self::assertSame([...$file('ad_days-1')['days'], $day], $days['days']);

        $told = require resource_path('connect/own_marketing.php');
        self::assertSame($told, json_decode((string) json_encode($told), true), 'data and nothing but data');
        self::assertSame([], ManifestCheck::problems($told));
    }

    #[Test]
    public function people_in_an_answer_are_not_taken(): void
    {
        $rows = $this->rowsOf('own_marketing', 'ad_days');
        self::assertCount(2, $rows);
        self::assertStringNotContainsString('nobody@', serialize($rows));
    }

    private function manifest(string $provider): Manifest
    {
        return Manifest::of(require resource_path("connect/{$provider}.php"));
    }

    private function rowsOf(string $provider, string $dataset, ?string $key = null): array
    {
        $manifest = $this->manifest($provider);
        $expected = json_decode((string) file_get_contents(base_path("tests/Fixtures/connect/{$provider}/expected.json")), true);
        $source = $this->connected($manifest, $this->ours, $expected['@settings'] ?? [], key: $key ?? $expected['@key'], currency: $expected['@currency'])[1];
        $source->forceFill(['zone' => $expected['@zone']])->save();
        $this->provider($manifest);
        $read = $this->readOut($source, $dataset);
        self::assertNull($read['refused'], (string) $read['refused']?->detail);

        return array_merge(...array_map(static fn (Page $one): array => $one->rows, $read['pages']));
    }
}
