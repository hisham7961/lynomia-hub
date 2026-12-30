<?php

namespace Tests\Feature\Connect;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectStorage;
use App\Support\Connect\Contracts\Page;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Fabric\Contracts\Row;
use Carbon\CarbonImmutable;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\TestCase;

/**
 * ما يخصّ الاثنتين اللتين تكتبان أيّامَ الإعلان في تقريرٍ أوّلاً: إعلاناتُ مايكروسوفت وإعلاناتُ أمازون. وكلُّ جوابٍ مخترع.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Connect/WhatAReportOfAdvertisingSaysTest.php
 */
class WhatAReportOfAdvertisingSaysTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 22:30:00', 'UTC'));
        $this->openTheWorld();
        $this->openTheWire(clockGoesOn: true);
    }

    #[Test]
    public function microsoft_is_asked_for_days_of_utc_and_in_the_name_of_customer_and_account(): void
    {
        $this->rowsOf('microsoft_ads', 'ad_days');
        $order = $this->asked('/GenerateReport/Submit')[0];
        $request = json_decode($order->body(), true)['ReportRequest'];

        self::assertSame(['Day' => 21, 'Month' => 11, 'Year' => 2026], $request['Time']['CustomDateRangeStart']);
        self::assertSame(['Day' => 23, 'Month' => 12, 'Year' => 2026], $request['Time']['CustomDateRangeEnd']);
        self::assertSame([['700100']], [$request['Scope']['AccountIds']]);
        self::assertTrue($request['ExcludeReportFooter'] && $request['ExcludeReportHeader'] && ! $request['ExcludeColumnHeaders']);

        $key = 'invented-developer-of-'.ConnectAccount::query()->sole()->id;

        foreach ([$order, ...$this->asked('/GenerateReport/Poll')] as $one) {
            self::assertSame([['555000123'], ['700100'], [$key]], [$one->header('CustomerId'), $one->header('CustomerAccountId'), $one->header('DeveloperToken')]);
        }
    }

    #[Test]
    public function what_a_platform_does_not_call_a_purchase_is_not_told_as_one_and_one_way_is_counted(): void
    {
        foreach (['microsoft_ads' => ['other'], 'amazon_ads' => ['purchase']] as $provider => $actions) {
            foreach ($this->rowsOf($provider, 'ad_days') as $day) {
                $claims = $day->children['ad_claims'];
                self::assertSame($actions, array_values(array_unique(array_column($claims, 'action'))), $provider);
                self::assertCount(1, array_filter($claims, static fn (array $one): bool => $one['is_counted']), $provider);
            }
        }
    }

    #[Test]
    public function a_campaign_in_several_markets_is_several_and_its_days_find_it(): void
    {
        $campaigns = array_map(static fn (Row $one): string => $one->key, $this->rowsOf('amazon_ads', 'campaigns'));
        self::assertNotContains('g-1', $campaigns, 'the number over all markets is that of no day');
        $this->openTheWire(clockGoesOn: true);
        $days = array_unique(array_map(static fn (Row $one): string => $one->values['campaign_key'], $this->rowsOf('amazon_ads', 'ad_days', 'other')));
        self::assertSame([], array_values(array_diff($days, $campaigns)));
    }

    #[Test]
    public function a_storage_of_a_big_cloud_is_asked_only_once_somebody_named_it_for_this_account(): void
    {
        foreach (['microsoft_ads', 'amazon_ads'] as $provider) {
            [$manifest, $expected] = $this->told($provider);
            $source = $this->connected($manifest, $this->ours, $expected['@settings'] ?? [], key: $expected['@key'], currency: $expected['@currency'])[1];
            $this->provider($manifest);
            $refused = $this->readOut($source, 'ad_days')['refused'];
            self::assertSame([Refused::NOT_ASKED, 'storage_not_approved'], [$refused?->why, $refused?->detail], $provider);
            self::assertSame($expected['@storages'][0], ConnectStorage::query()->where('connect_account_id', $source->connect_account_id)->sole()->host);
            self::assertSame([], $this->asked($expected['@storages'][0]));
        }
    }

    #[Test]
    public function what_went_wrong_is_taken_from_the_answer(): void
    {
        $fault = static fn (int $code): PromiseInterface => Http::response(['TrackingId' => 'x', 'Errors' => [['Code' => $code, 'Message' => 'Invented']]], 500);
        $partly = static fn (string $code): PromiseInterface => Http::response(['error' => [['index' => 0, 'errors' => [['code' => $code, 'message' => 'Invented']]]], 'success' => null], 207);

        foreach ([
            ['microsoft_ads', $fault(105), Refused::AUTHORITY_ENDED], ['microsoft_ads', $fault(106), Refused::NOT_ALLOWED], ['microsoft_ads', $fault(117), Refused::TOO_FAST], ['microsoft_ads', $fault(207), Refused::TOO_FAST],
            ['amazon_ads', $partly('TOO_MANY_REQUESTS'), Refused::TOO_FAST], ['amazon_ads', $partly('FORBIDDEN'), Refused::NOT_ALLOWED], ['amazon_ads', Http::response(['code' => '429', 'message' => 'Invented'], 429), Refused::TOO_FAST],
        ] as $nth => [$provider, $answer, $why]) {
            [$manifest, $expected] = $this->told($provider);
            $source = $this->connected($manifest, $this->ours, $expected['@settings'] ?? [], key: "k-{$nth}", currency: $expected['@currency'])[1];
            $this->provider($manifest, ['ad_days.asks' => [$answer]]);
            self::assertSame($why, $this->readOut($source, 'ad_days')['refused']?->why, "{$nth}");
        }
    }

    private function told(string $provider): array
    {
        return [Manifest::of(require resource_path("connect/{$provider}.php")), json_decode((string) file_get_contents(base_path("tests/Fixtures/connect/{$provider}/expected.json")), true)];
    }

    private function rowsOf(string $provider, string $dataset, ?string $key = null): array
    {
        [$manifest, $expected] = $this->told($provider);
        [$account, $source] = $this->connected($manifest, $this->ours, $expected['@settings'] ?? [], key: $key ?? $expected['@key'], currency: $expected['@currency']);
        ConnectStorage::query()->create(['company_id' => $this->ours->id, 'connect_account_id' => $account->id, 'host' => $expected['@storages'][0], 'state' => ConnectStorage::APPROVED, 'decided_by' => $this->owner->id, 'decided_at' => now()]);
        $this->provider($manifest);
        $read = $this->readOut($source, $dataset);
        self::assertNull($read['refused'], (string) $read['refused']?->detail);

        return array_merge(...array_map(static fn (Page $one): array => $one->rows, $read['pages']));
    }

    private function asked(string $part): array
    {
        return array_values(array_filter($this->sent, static fn (Request $one): bool => str_contains($one->url(), $part)));
    }
}
