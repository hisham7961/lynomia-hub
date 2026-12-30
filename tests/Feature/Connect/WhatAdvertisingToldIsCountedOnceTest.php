<?php

namespace Tests\Feature\Connect;

use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Manifest\ManifestCheck;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/**
 * قراءةٌ بعد قراءة: ما أُنفق وما بيع ومن زار يقف مرّةً واحدة، ولا يضيع منه شيء.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Connect/WhatAdvertisingToldIsCountedOnceTest.php
 */
class WhatAdvertisingToldIsCountedOnceTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use PlaysReadings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00:00', 'UTC'));
        $this->openTheReadings();
        Sleep::fake(syncWithCarbon: true);
    }

    #[Test]
    public function what_was_spent_on_an_advertisement_stays_when_it_is_deleted(): void
    {
        [$manifest, , $stream] = $this->of('meta_ads', 'ad_days', '5550001');
        $all = [['ad_id' => '1', 'spend' => '10'], ['ad_id' => '2', 'spend' => '40'], ['ad_id' => '3', 'spend' => '5']];
        $this->provider($manifest, ['ad_days' => [self::meta($all)]]);
        $this->goes($stream);

        $asked = array_values(array_filter(array_map(static fn (Request $one): string => $one->url(), $this->sent), static fn (string $one): bool => str_contains($one, '/insights?')));
        parse_str((string) parse_url($asked[0], PHP_URL_QUERY), $query);
        $filter = json_decode($query['filtering'], true)[0];
        self::assertSame(['ad.effective_status', 'IN'], [$filter['field'], $filter['operator']]);
        self::assertSame([], array_diff(['ACTIVE', 'PAUSED', 'ARCHIVED', 'DELETED'], $filter['value']));

        $this->travel(7)->hours();
        $this->provider($manifest, ['ad_days' => [self::meta([$all[0], $all[2]])]]);
        self::assertSame(ConnectRun::WHOLE, $this->goes($stream, Taking::RECONCILE, ['2026-12-18', '2026-12-22'])->state);
        self::assertSame('55.000', $this->spent());
    }

    #[Test]
    public function campaigns_that_were_archived_are_asked_for(): void
    {
        $told = $this->real('meta_ads')->told['datasets']['campaigns'];

        foreach ([$told, ...array_values($told['parts'])] as $one) {
            $states = json_decode($one['ask']['query']['effective_status'], true);
            self::assertContains('ARCHIVED', $states);
            self::assertNotContains('DELETED', $states);
        }
    }

    #[Test]
    public function figures_are_made_of_clicks_whichever_claim_came_first(): void
    {
        [$manifest, , $stream] = $this->of('meta_ads', 'ad_days', '5550001');
        $this->provider($manifest, ['ad_days' => [self::meta([['ad_id' => '1', 'spend' => '10'] + self::bought(null, '1', null, '99.000')])]]);
        $this->goes($stream);
        self::assertSame(['0', '0.000'], $this->claimed());

        $this->travel(7)->hours();
        $this->provider($manifest, ['ad_days' => [self::meta([['ad_id' => '1', 'spend' => '10'] + self::bought('2', '1', '20.000', '99.000')])]]);
        $this->goes($stream);
        self::assertSame([['2', '20.000'], '10.000'], [$this->claimed(), $this->spent()]);
        self::assertSame(['1d_view', '7d_click'], DB::table('fabric_ad_claims')->where('company_id', $this->ours->id)->orderBy('id')->pluck('window')->all(), 'والمشاهدةُ تقف بجانبها');
    }

    #[Test]
    public function every_connector_that_tells_a_way_of_counting_says_which_one_counts(): void
    {
        $told = 0;

        foreach (glob(resource_path('connect/*.php')) as $file) {
            $claims = (static fn (): array => require $file)()['datasets']['ad_days']['with']['ad_claims'] ?? null;

            foreach ($claims === null ? [] : $claims['each'] ?? [$claims['map']] as $one) {
                $told += isset($one['window']) || isset($one['model']) ? 1 : 0;
                self::assertSame(isset($one['window']) || isset($one['model']), isset($one['is_counted']), basename($file));
            }
        }

        self::assertGreaterThan(4, $told);
    }

    #[Test]
    public function a_page_with_a_long_arabic_name_is_read_and_nothing_behind_its_question_mark_is_kept(): void
    {
        [$manifest, , $stream] = $this->of('search_console', 'search_days', 'sc-domain:shop.example', zone: 'America/Los_Angeles');
        $page = 'https://shop.example/ar/products/'.rawurlencode('عطر-العود-الكمبودي-الفاخر-للرجال');
        $row = static fn (string $page, int $clicks): array => ['keys' => ['2026-12-20', $page, 'عطر العود'], 'clicks' => $clicks, 'impressions' => 300, 'position' => 2.5];
        $answer = fn (): PromiseInterface => Http::response(['rows' => [$row($page, 14), $row('https://shop.example/w?name=Fatma', 3), $row('https://shop.example/w', 2), $row('https://shop.example/w?email=somebody%40invented.example&token=abc', 1)], 'responseAggregationType' => 'byPage']);
        self::assertGreaterThan(191, strlen($page));

        foreach ([1, 2] as $time) {
            $this->provider($manifest, ['search_days' => [$answer()]]);
            self::assertArrayNotHasKey('no_number', $this->goes($stream)->told ?? []);
            $stands = DB::table('fabric_search_days')->where('company_id', $this->ours->id)->whereNull('gone_at')->orderByDesc('clicks')->get(['page', 'clicks', 'key']);
            self::assertSame([[$page, 14], ['https://shop.example/w', 3], ['https://shop.example/w', 2], ['https://shop.example/w', 1]], $stands->map(static fn (object $one): array => [$one->page, $one->clicks])->all(), "reading {$time}");
            self::assertStringNotContainsString('Fatma', (string) json_encode($stands));
            $this->travel(1)->days();
        }
    }

    #[Test]
    public function a_limit_of_one_business_is_waited_for(): void
    {
        [$manifest, $source] = $this->of('meta_ads', 'ad_days', '5550001');

        foreach ([80_000, 80_004, 4] as $code) {
            $this->provider($manifest, ['ad_days' => [Http::response(['error' => ['message' => 'There have been too many calls', 'code' => $code, 'error_subcode' => 2446079]], 400)]]);
            self::assertSame('too_fast', $this->readOut($source, 'ad_days')['refused']?->why, (string) $code);
        }
    }

    #[Test]
    public function a_visit_that_is_told_from_elsewhere_later_stands_once(): void
    {
        [$manifest, , $stream] = $this->of('ga4', 'web_days', '555000123', ['property' => '555000123']);
        $this->provider($manifest, ['web_days' => [self::visits([['(not set)', '100', '4', '80'], ['organic', '20', '1', '10']])]]);
        $this->goes($stream);
        self::assertSame([[false, 120, 5, 90.0]], $this->visited());

        $this->travel(13)->hours();
        $this->provider($manifest, ['web_days' => [self::visits([['cpc', '100', '4', '80'], ['organic', '20', '1', '10']], ['samplingMetadatas' => [['samplesReadCount' => '10', 'samplingSpaceSize' => '1000']]])]]);
        $this->goes($stream);
        self::assertSame([[true, 120, 5, 90.0]], $this->visited());

        foreach ([['subjectToThresholding' => true], ['dataLossFromOtherRow' => true]] as $said) {
            $this->travel(13)->hours();
            $this->provider($manifest, ['web_days' => [self::visits([['cpc', '100', '4', '80'], ['organic', '20', '1', '10']], $said + ['currencyCode' => 'KWD'])]]);
            $this->goes($stream);
            self::assertSame([[true, 120, 5, 90.0]], $this->visited(), (string) json_encode($said));
        }
    }

    #[Test]
    public function what_a_programme_brought_is_in_the_currency_of_its_day(): void
    {
        [$manifest, $source] = $this->of('own_marketing', 'ad_days', 'programmes', ['server' => 'marketing.invented.example']);
        $this->provider($manifest, ['ad_days' => [Http::response(['days' => [['day' => '2026-12-22', 'campaign' => 'a', 'currency' => 'USD', 'spend' => '10', 'brought' => [['action' => 'purchase', 'window' => '30d_click', 'number' => '1', 'value' => '30']]]], 'more' => false, 'next' => null])]]);
        $row = $this->readOut($source, 'ad_days')['pages'][0]->rows[0];
        self::assertSame(['USD', 'USD', '30'], [$row->values['currency'], $row->children['ad_claims'][0]['currency'], $row->children['ad_claims'][0]['value']]);
    }

    #[Test]
    public function a_manifest_says_of_days_only_that_they_stay(): void
    {
        $told = require resource_path('connect/meta_ads.php');
        self::assertSame([], ManifestCheck::problems($told));

        $wrong = array_replace_recursive($told, ['datasets' => ['ad_days' => ['whole' => true], 'creatives' => ['keeps' => true]]]);
        self::assertSame(['datasets.ad_days.keeps not_whole', 'datasets.creatives.keeps not_whole'], array_values(array_filter(array_map(static fn (mixed $one): string => is_array($one) ? implode(' ', array_slice(array_values($one), 0, 2)) : (string) $one, ManifestCheck::problems($wrong)), static fn (string $one): bool => str_contains($one, 'keeps'))));
    }

    private function real(string $provider): Manifest
    {
        return Manifest::of(require resource_path("connect/{$provider}.php"));
    }

    private function of(string $provider, string $dataset, string $key, array $settings = [], string $zone = 'Asia/Kuwait'): array
    {
        $manifest = $this->real($provider);
        [, $source] = $this->connected($manifest, $this->ours, $settings, key: $key, currency: 'KWD');
        $source->forceFill(['zone' => $zone])->save();

        return [$manifest, $source, $this->streamOf($source, $dataset, ['every_minutes' => 360, 'next_at' => now(), 'from_day' => '2026-12-01'])];
    }

    private function goes(ConnectStream $stream, string $mode = Taking::INCREMENTAL, ?array $days = null): ConnectRun
    {
        return $this->carry(app(RunDesk::class)->ask($stream->refresh(), $mode, $days === null ? null : new Span(CarbonImmutable::parse($days[0], 'UTC'), CarbonImmutable::parse($days[1], 'UTC'))));
    }

    /** ما يُجمع منه رقمٌ لشركتنا، كما يجمعه من يقرأ الحقائق */
    private function spent(): string
    {
        return self::amount(DB::table('fabric_ad_days')->where('company_id', $this->ours->id)->where('gone_at', null)->sum('spend'), 3);
    }

    /** @return array{0: string, 1: string} كم شراءً يُعدّ، وبكم */
    private function claimed(): array
    {
        $counted = DB::table('fabric_ad_claims')->where('company_id', $this->ours->id)->where('is_counted', true);

        return [self::amount((clone $counted)->sum('number'), 0), self::amount($counted->sum('value'), 3)];
    }

    private function visited(): array
    {
        return DB::table('fabric_web_days')->where('company_id', $this->ours->id)->whereNull('gone_at')->groupBy('is_sampled')->selectRaw('is_sampled, sum(visits) as visits, sum(purchases) as purchases, sum(value) as value')->get()
            ->map(static fn (object $one): array => [(bool) $one->is_sampled, (int) $one->visits, (int) $one->purchases, (float) $one->value])->all();
    }

    private static function meta(array $rows): PromiseInterface
    {
        $usual = ['campaign_id' => '7001', 'adset_id' => '7101', 'account_currency' => 'KWD', 'date_start' => '2026-12-20', 'impressions' => '100', 'clicks' => '5', 'inline_link_clicks' => '4', 'reach' => '90'];

        return Http::response(['data' => array_map(static fn (array $one): array => $one + $usual, $rows), 'paging' => ['cursors' => ['before' => 'x', 'after' => null]]]);
    }

    private static function bought(?string $clicked, ?string $seen, ?string $worth, ?string $worthSeen): array
    {
        $kind = ['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => '1'];

        return ['actions' => [$kind + array_filter(['7d_click' => $clicked, '1d_view' => $seen])], 'action_values' => [$kind + array_filter(['7d_click' => $worth, '1d_view' => $worthSeen])]];
    }

    private static function visits(array $rows, array $said = ['currencyCode' => 'KWD']): PromiseInterface
    {
        $values = static fn (array $of): array => array_map(static fn (string $one): array => ['value' => $one], $of);

        return Http::response(['metricHeaders' => [['name' => 'sessions']], 'rowCount' => count($rows), 'kind' => 'analyticsData#runReport', 'metadata' => $said, 'rows' => array_map(static fn (array $one): array => [
            'dimensionValues' => $values(['20261222', 'google', $one[0], '(not set)', 'x', 'KW', 'mobile']), 'metricValues' => $values([$one[1], $one[1], '1', '0', '0', '0', $one[2], $one[3]]),
        ], $rows)]);
    }
}
