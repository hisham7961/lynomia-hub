<?php

namespace Tests\Feature\Connect;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Contracts\SaysWhetherItMayCost;
use App\Support\Connect\Life\AccountDesk;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\RunRefused;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/**
 * ما تقوله السحابُ والنماذجُ والمستودعات، يُقرأ مرّةً بعد مرّة: المالُ نفسُه والشيءُ نفسُه يقف مرّةً واحدة، وما قيل يبقى ما
 * دام صحيحاً.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Connect/WhatSystemsSaidStandsOnceTest.php
 */
class WhatSystemsSaidStandsOnceTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use PlaysReadings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00:00', 'UTC'));
        $this->openTheWorld();
        $this->openTheWire(clockGoesOn: true);
        $this->app->instance(SaysWhetherItMayCost::class, new class implements SaysWhetherItMayCost
        {
            public function mayAsk(ConnectAccount $account): bool
            {
                return true;
            }
        });
    }

    #[Test]
    public function a_cost_that_is_told_anew_under_another_service_stands_once_and_is_an_estimate_while_its_month_is_open(): void
    {
        $stream = $this->stream($azure = $this->shipped('azure'), 'cost_lines', '00000000-0000-4000-8000-000000000002');
        $columns = array_map(static fn (string $name): array => ['name' => $name, 'type' => 'String'], ['Cost', 'UsageDate', 'ServiceName', 'ChargeType', 'Currency']);
        $table = static fn (array ...$rows): mixed => Http::response(['properties' => ['nextLink' => null, 'columns' => $columns, 'rows' => $rows]]);
        $told = fn (string $service): string => $this->reads($stream, $azure, ['cost_lines' => [$table([100, 20261201, $service, 'Usage', 'USD']), $table()]]);

        self::assertSame(['whole', 'whole'], [$told(''), $told('Virtual Machines')]);
        self::assertSame([['Virtual Machines', '100.000000', true]], $this->stands($stream, ['service', 'amount', 'is_estimate']));

        foreach (['2027-01-09 12:00:00' => true, '2027-01-10 12:00:00' => false] as $on => $isEstimate) {
            $this->travelTo(CarbonImmutable::parse($on, 'UTC'));
            $this->reads($stream, $azure, ['cost_lines' => [$table([100, 20261201, 'Virtual Machines', 'Usage', 'USD']), $table()]]);
            self::assertSame([['Virtual Machines', '100.000000', $isEstimate]], $this->stands($stream, ['service', 'amount', 'is_estimate']), $on);
        }
    }

    #[Test]
    public function a_credit_that_was_taken_back_is_not_deducted_any_more(): void
    {
        $stream = $this->stream($ocean = $this->shipped('digitalocean'), 'cost_lines', 'team-1');
        $told = function (string $credit) use ($stream, $ocean): string {
            $day = ['periods' => [['period_start' => '2026-12-01', 'period_end' => '2026-12-01', 'items' => [['name' => 'Droplets', 'gross' => '10.00', 'discount' => '0.00', 'credit' => $credit, 'net' => '0']]]]];
            $this->reads($stream, $ocean, ['cost_lines' => [Http::response($day), Http::response(['periods' => []])]]);

            return implode(' ', array_column($this->stands($stream, ['amount']), 0));
        };

        self::assertSame(['10.000000 -10.000000', '10.000000'], [$told('-10.00'), $told('0.00')]);
    }

    #[Test]
    public function a_plan_that_ended_was_charged_and_stays_beside_what_is_metered(): void
    {
        $stream = $this->stream($cloudflare = $this->shipped('cloudflare'), 'cost_lines', '0a1b2c3d4e5f60718293a4b5c6d7e8f9');
        $metered = static fn (string $what): array => ['ChargePeriodStart' => '2026-12-05T00:00:00Z', 'ServiceName' => $what, 'ServiceFamilyName' => 'Workers', 'ConsumedQuantity' => 1, 'ConsumedUnit' => 'x', 'ContractedCost' => 3, 'BillingCurrency' => 'USD'];
        $plan = static fn (string $from, string $to): array => ['id' => 'sub', 'state' => 'Paid', 'price' => 20, 'currency' => 'USD', 'current_period_start' => $from, 'current_period_end' => $to, 'rate_plan' => ['id' => 'pro', 'public_name' => 'Pro']];
        $told = function (string $what, array $plans, string $mode = Taking::INCREMENTAL, ?Span $days = null) use ($stream, $cloudflare, $metered): array {
            $of = static fn (array $rows): mixed => Http::response(['success' => true, 'errors' => [], 'result' => $rows]);
            self::assertSame('whole', $this->reads($stream, $cloudflare, ['cost_lines' => [$of([$metered($what)])], 'cost_lines.plans' => [$of($plans)]], $mode, $days));

            return array_column($this->stands($stream, ['service']), 0);
        };
        $december = $plan('2026-12-10T00:00:00Z', '2027-01-10T00:00:00Z');

        self::assertSame(['Requests', 'Pro'], $told('Requests', [$december]));
        self::assertSame(['Pro', 'Requests of workers'], $told('Requests of workers', []));
        self::assertSame(['Pro', 'Requests of workers'], $told('Requests of workers', [], Taking::RECONCILE, self::days('2026-11-20', '2026-12-23')));
    }

    #[Test]
    public function a_day_a_prometheus_has_forgotten_stays_as_it_was_told(): void
    {
        $stream = $this->stream($own = $this->shipped('own_telemetry'), 'service_checks', 'metrics.my-company.example');
        $day = static fn (Request $asked, array $of): mixed => Http::response(['status' => 'success', 'data' => ['resultType' => 'vector', 'result' => in_array(gmdate('Y-m-d', (int) $asked->data()['time']), $of, true)
            ? array_map(static fn (string $what): array => ['metric' => ['job' => 'till', 'instance' => 'till.example', 'told' => $what], 'value' => [(int) $asked->data()['time'], '1440']], ['watched', 'up']) : []]]);
        $told = fn (array $of, string $from): string => $this->reads($stream, $own, ['service_checks' => array_fill(0, 40, static fn (Request $asked) => $day($asked, $of))], Taking::RECONCILE, self::days($from, '2026-12-22'));

        self::assertSame('whole', $told(['2026-12-01', '2026-12-21', '2026-12-22'], '2026-12-01'));
        self::assertSame('whole', $told(['2026-12-21', '2026-12-22'], '2026-12-01'));
        self::assertSame([['2026-12-01'], ['2026-12-21'], ['2026-12-22']], $this->stands($stream, ['on_day']));
    }

    #[Test]
    public function a_run_is_gone_only_where_the_day_it_was_made_was_asked_for(): void
    {
        $stream = $this->stream($github = $this->shipped('github'), 'work_items', 'till');
        $made = static fn (int $id, string $at): array => ['id' => $id, 'node_id' => "RUN_{$id}", 'name' => 'Build', 'run_number' => $id, 'status' => 'completed', 'conclusion' => 'success', 'created_at' => $at, 'updated_at' => '2026-12-01T08:00:00Z', 'url' => "https://api.github.com/repos/invented-company/till/actions/runs/{$id}"];
        $told = function (array $runs, string $mode, string $from, string $to) use ($stream, $github): string {
            return $this->reads($stream, $github, ['work_items' => [Http::response([])], 'work_items.milestones' => [Http::response([])], 'work_items.releases' => [Http::response([])], 'work_items.runs' => [static function (Request $asked) use ($runs): mixed {
                [$from, $to] = explode('..', $asked->data()['created']);
                $these = array_values(array_filter($runs, static fn (array $one): bool => $one['created_at'] >= $from && $one['created_at'] <= $to));

                return Http::response(['total_count' => count($these), 'workflow_runs' => $these]);
            }]], $mode, self::days($from, $to));
        };
        $all = [$made(7, '2026-11-10T08:00:00Z'), $made(8, '2026-11-20T08:00:00Z'), $made(9, '2026-11-21T08:00:00Z'), $made(10, '2026-11-22T08:00:00Z')];

        self::assertSame('whole', $told($all, Taking::BACKFILL, '2026-11-08', '2026-11-23'));
        self::assertSame('whole', $told([$all[0], $all[2], $all[3]], Taking::RECONCILE, '2026-11-18', '2026-12-23'));
        self::assertSame([['RUN_7'], ['RUN_9'], ['RUN_10']], $this->stands($stream, ['key']));

        $this->expectException(RunRefused::class);
        $told($all, Taking::BACKFILL, '2025-06-01', '2025-06-02');
    }

    #[Test]
    public function a_repository_of_another_owner_waits_until_a_person_gives_it_to_a_company(): void
    {
        [$account, $source] = $this->connected($github = $this->shipped('github'), $this->ours, ['owner' => 'invented-company'], to: $this->ownBooks, key: 'till');
        $desk = app(AccountDesk::class);
        $now = static fn (): ConnectAccount => ConnectAccount::query()->findOrFail($account->id);
        $desk->change($now(), null, ['owner' => 'other-owner'], $now()->lock_version, $this->owner);
        $desk->giveSecrets($now(), ['token' => 'github_pat_invented_of_another'], null, $now()->lock_version, $this->owner);
        $this->provider($github, ['sources' => [Http::response(['total_count' => 1, 'incomplete_results' => false, 'items' => [['name' => 'till', 'full_name' => 'other-owner/till']]])]]);
        $desk->findSources($now(), $this->owner);

        self::assertSame(ConnectSource::WHOSE_NOT_TOLD, DB::table('connect_sources')->where('id', $source->id)->value('held_back_why'));
        $this->provider($github);
        self::assertSame(['source_held_back', []], [$this->readOut($source, 'resources')['refused']?->detail, $this->sent]);
    }

    private function shipped(string $key): Manifest
    {
        return Manifest::of(require resource_path("connect/{$key}.php"));
    }

    private function stream(Manifest $manifest, string $dataset, string $key): ConnectStream
    {
        [, $source] = $this->connected($manifest, $this->ours, to: $this->ownBooks, key: $key, currency: 'USD');

        return $this->streamOf($source, $dataset, ['mark_at' => now()->subHours(2)]);
    }

    private function reads(ConnectStream $stream, Manifest $manifest, array $answers, string $mode = Taking::INCREMENTAL, ?Span $days = null): string
    {
        $this->provider($manifest, $answers);
        $run = $this->carry(app(RunDesk::class)->ask($this->now($stream), $mode, $days), 300);
        $this->travel(1)->hours();

        return $run->state;
    }

    private function stands(ConnectStream $stream, array $fields): array
    {
        return DB::table("fabric_{$stream->dataset}")->where('company_id', $stream->company_id)->where('connect_source_id', $stream->connect_source_id)->whereNull('gone_at')->orderBy('id')->get($fields)
            ->map(static fn (object $one): array => array_map(static fn (string $field): mixed => match ($field) {
                'amount' => self::amount($one->{$field}), 'is_estimate' => (bool) $one->{$field}, 'on_day' => substr((string) $one->{$field}, 0, 10), default => $one->{$field},
            }, $fields))->all();
    }

    private static function days(string $from, string $to): Span
    {
        return new Span(CarbonImmutable::parse($from, 'UTC'), CarbonImmutable::parse($to, 'UTC'));
    }
}
