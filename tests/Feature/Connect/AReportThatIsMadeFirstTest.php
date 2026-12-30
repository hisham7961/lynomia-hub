<?php

namespace Tests\Feature\Connect;

use App\Models\AuditEntry;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStorage;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Contracts\Page;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\Wanted;
use App\Support\Connect\Life\NotSo;
use App\Support\Connect\Life\Proof;
use App\Support\Connect\Life\StorageDesk;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Manifest\ManifestCheck;
use App\Support\Connect\Reading\Making;
use App\Support\Connect\Runs\AccountState;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Said;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\LivesWithAnAccount;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/**
 * مزوّدٌ يصنع تقريراً قبل أن يجيب: يُطلب مرّة، ويُنتظر بلا عاملٍ واقف، ويُجلب من مكانٍ سُمّي، ويؤخذ كلُّه أو لا يؤخذ.
 * المزوّدُ وكلُّ ما يقوله مخترع.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Connect/AReportThatIsMadeFirstTest.php
 */
class AReportThatIsMadeFirstTest extends TestCase
{
    use ConnectWorld;
    use LivesWithAnAccount;
    use PlaysAProvider;
    use PlaysReadings;
    use RefreshDatabase;

    private const CLOUD = 'bucket-7.shape-cloud.example';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00:00', 'UTC'));
        $this->openTheReadings();
    }

    #[Test]
    public function it_is_ordered_once_its_number_is_kept_at_once_and_nobody_waits_beside_it(): void
    {
        $stream = $this->reads('campaigns', approved: true);
        $this->provider($this->reports(), ['campaigns.waits' => [Http::response(['report' => ['state' => 'writing']]), Http::response(['report' => ['state' => 'writing']]), self::fromFile($this->folder(), 'campaigns.waits', 1)]]);
        $run = $this->ask($stream);
        $waits = $this->slice($run);

        $run = $this->now($run);
        self::assertSame([ConnectRun::QUEUED, 'report_not_ready', 'rep-2', null], [$run->state, $run->detail, $run->cursor['at']['made']['number'], $run->lease]);
        self::assertCount(1, $this->sent, 'لا يُنظر في تقريرٍ طُلب هذه اللحظة');
        self::assertGreaterThanOrEqual(60, $waits);
        self::assertLessThan(120, $waits);

        $run = $this->carry($run);
        self::assertSame('whole  2', $run->state.' '.$run->detail.' '.$this->campaigns());
        self::assertCount(1, $this->posts(), 'لا تُطلب القائمةُ نفسُها مرّتين وهي تُصنع');
        self::assertCount(1, array_filter($this->sent, static fn (Request $one): bool => str_contains($one->url(), self::CLOUD)));
        self::assertSame(['store-1'], $this->sent[0]->header('Account'), 'يقف المصدرُ في الترويسة التي يُسأل عنه فيها');
    }

    #[Test]
    public function where_nobody_has_said_yes_to_the_storage_it_stands_still_and_the_account_shows_the_whole_name(): void
    {
        $logged = $this->logged();
        $stream = $this->reads('campaigns');
        $account = ConnectAccount::query()->sole();
        $this->provider($this->reports());
        $run = $this->carry($this->ask($stream));
        self::assertSame([ConnectRun::STOPPED, 'storage_not_approved'], [$run->state, $run->why]);
        self::assertSame([], array_filter($this->sent, static fn (Request $one): bool => str_contains($one->url(), 'shape-cloud')), 'لم يُسأل هناك عن شيء');

        ConnectStream::query()->update(['next_at' => now()->addDay()]);

        $asked = count($this->sent);
        $this->travel(20)->minutes();
        $this->minute();
        self::assertSame([ConnectRun::STOPPED, $asked], [$this->now($run)->state, count($this->sent)]);

        $its = ConnectStorage::query()->sole();
        self::assertSame([self::CLOUD, ConnectStorage::ASKED, (string) $account->id], [$its->host, $its->state, (string) $its->connect_account_id]);
        $this->assertNotSo('look_again', fn () => $this->decide($its, true, 'bucket-8.shape-cloud.example'));
        [$other] = $this->connected($this->shape('shape_shop'), $this->ours, key: 'store-2');
        try {
            app(StorageDesk::class)->decide($other, $its->id, true, self::CLOUD, $this->owner);
            self::fail('سؤالُ حسابٍ يُجاب من حسابٍ آخر');
        } catch (ModelNotFoundException) {
            self::assertSame(ConnectStorage::ASKED, $its->refresh()->state);
        }

        $this->decide($its, true);
        self::assertSame(ConnectStorage::APPROVED, $its->refresh()->state);
        $this->assertNotSo('decided_like_this', fn () => $this->decide($its, true));
        self::assertContains('storage_approved', $this->linesOf($account));
        $trail = AuditEntry::query()->where('module', 'apis')->where('company_id', $this->ours->id)->where('user_id', $this->owner->id)->get();
        self::assertCount(1, $trail->filter(static fn (AuditEntry $one): bool => ($one->after['what'] ?? null) === Said::of('changes', 'storage_approved') && ($one->after['host'] ?? null) === self::CLOUD));
        $this->minute();
        $run = $this->carry($run);
        self::assertSame('whole  2', $run->state.' '.$run->detail.' '.$this->campaigns());
        self::assertCount(1, $this->posts(), 'وما زال التقريرَ الأوّل');

        $this->decide($its, false);
        self::assertSame(ConnectStorage::TAKEN_BACK, $its->refresh()->state);
        self::assertSame('storage_not_approved', $this->readOut(ConnectSource::query()->findOrFail($run->connect_source_id), 'campaigns')['refused']?->detail);

        $kept = json_encode([DB::table('connect_runs')->get(), DB::table('connect_storages')->get(), DB::table('connect_changes')->get(), DB::table('audits')->get(), $logged]);
        self::assertStringNotContainsString('signature', (string) $kept);
        self::assertStringNotContainsString('/made/', (string) $kept);
    }

    #[Test]
    public function a_provider_that_names_another_storage_each_time_leaves_one_question_and_no_heap(): void
    {
        $stream = $this->reads('campaigns');
        $source = ConnectSource::query()->find($stream->connect_source_id);

        foreach ([1, 2, 3] as $nth) {
            $this->provider($this->reports(), ['campaigns.waits' => [Http::response(['report' => ['state' => 'done', 'parts' => [['address' => "https://bucket-{$nth}.shape-cloud.example/x"]]]])]]);
            self::assertSame('storage_not_approved', $this->readOut($source, 'campaigns')['refused']?->detail);
        }

        self::assertSame('bucket-3.shape-cloud.example', ConnectStorage::query()->sole()->host);
    }

    #[Test]
    public function whoever_says_yes_to_a_name_that_changed_meanwhile_is_told_to_look_again(): void
    {
        $source = $this->sourceOf('campaigns');
        $met = function (string $host) use ($source): void {
            $this->provider($this->reports(), ['campaigns.waits' => [Http::response(['report' => ['state' => 'done', 'parts' => [['address' => "https://{$host}/x"]]]])]]);
            $this->readOut($source, 'campaigns');
        };
        $met('bucket-1.shape-cloud.example');
        $seen = ConnectStorage::query()->sole();
        $this->travel(1)->hours();
        $met('bucket-2.shape-cloud.example');

        $this->assertNotSo('look_again', fn () => $this->decide($seen, true));
        $now = ConnectStorage::query()->sole();
        self::assertSame(['bucket-2.shape-cloud.example', ConnectStorage::ASKED], [$now->host, $now->state]);
        self::assertFalse($seen->seen_at->equalTo($now->seen_at), 'متى رُئي يُقال عن الاسم الواقف هناك');
        $this->decide($now, true);

        $met('bucket-3.shape-cloud.example');
        $stand = ConnectStorage::query()->orderBy('host')->get();
        self::assertSame([['bucket-2.shape-cloud.example', 'approved'], ['bucket-3.shape-cloud.example', 'asked']], $stand->map(static fn (ConnectStorage $one): array => [$one->host, $one->state])->all());
    }

    #[Test]
    public function an_account_that_waits_for_a_yes_to_a_storage_says_so_and_names_the_step(): void
    {
        $asks = [AccountState::DEGRADED, 'storage_not_approved', 'decide_storage'];
        $stream = $this->reads('campaigns');
        $account = ConnectAccount::query()->sole();
        $does = function () use ($account): array {
            $its = $this->healthOf($account);

            return [$its->state, $its->why, $its->next];
        };
        $this->provider($this->reports());
        $run = $this->carry($this->ask($stream));
        self::assertSame($asks, $does());
        self::assertStringContainsString('مخزن', $this->healthOf($account)->said()['next']);

        $this->travel(1)->minutes();
        $this->decide(ConnectStorage::query()->sole(), false);
        self::assertSame($asks, $does());
        $this->decide(ConnectStorage::query()->sole(), true);
        self::assertSame([AccountState::UNKNOWN, 'never', 'wait'], $does());
        $this->minute();
        self::assertSame(ConnectRun::WHOLE, $this->carry($run)->state);
        self::assertSame([AccountState::HEALTHY, null, null], $does());

        $this->provider($this->reports(), ['campaigns.waits' => [Http::response(['report' => ['state' => 'done', 'parts' => [['address' => 'https://moved.shape-cloud.example/x']]]])]]);
        $this->carry($this->ask($stream));

        foreach ([0, 30] as $hours) {
            $this->travel($hours)->hours();
            self::assertSame($asks, $does(), "بعد {$hours} ساعة");
        }

        $other = $this->sourceOf('campaigns', approved: true, key: 'store-2');
        self::assertSame('never', $this->healthOf($other)->why);
    }

    #[Test]
    public function one_that_failed_or_was_forgotten_is_ordered_once_more_and_then_it_is_said_why_it_stands(): void
    {
        foreach (['failed' => Http::response(['report' => ['state' => 'broken']]), 'forgotten' => Http::response(['message' => 'no such report'], 404)] as $how => $answer) {
            $stream = $this->reads('campaigns', approved: true, key: "store-{$how}");
            $this->provider($this->reports(), ['campaigns.waits' => [$answer]]);
            $run = $this->carry($this->ask($stream));
            self::assertSame([ConnectRun::FAILED, Refused::GONE, 'report_failed_twice'], [$run->state, $run->why, $run->detail], $how);
            self::assertSame(ConnectStream::STANDS, $this->now($stream)->state, $how);
            self::assertCount(2, $this->posts(), $how);

            $second = $this->reads('campaigns', approved: true, key: "store-{$how}-2");
            $this->provider($this->reports(), ['campaigns.asks' => [Http::response(['report' => ['number' => 'rep-8']]), Http::response(['report' => ['number' => 'rep-9']])], 'campaigns.waits' => [$answer, self::fromFile($this->folder(), 'campaigns.waits', 1)]]);
            self::assertSame(ConnectRun::WHOLE, $this->carry($this->ask($second))->state, $how);
            self::assertStringContainsString('/reports/rep-9', array_values(array_filter($this->sent, static fn (Request $one): bool => str_contains($one->url(), '/reports/rep')))[1]->url(), $how);
        }
    }

    #[Test]
    public function one_that_is_never_ready_ends_after_the_time_its_manifest_gives_it(): void
    {
        $stream = $this->reads('campaigns', approved: true);
        $this->provider($this->reports(), ['campaigns.waits' => [Http::response(['report' => ['state' => 'queued']])]]);
        $from = now();
        $run = $this->carry($this->ask($stream), 300);
        self::assertSame([Refused::GONE, 'report_never_ready'], [$run->why, $run->detail]);
        self::assertEqualsWithDelta(4, $from->diffInHours(now(), true), 0.5);
        self::assertCount(1, $this->posts());
    }

    #[Test]
    public function a_reading_that_broke_off_keeps_the_report_it_waited_for(): void
    {
        $place = ['from' => '2026-12-01T00:00:00Z', 'at' => ['made' => ['number' => 'rep-1', 'since' => 1, 'again' => false, 'done' => 5]], 'pages' => 1];
        self::assertSame(['number' => 'rep-1', 'since' => now()->getTimestamp(), 'again' => false, 'done' => 5], self::sorted(Making::goneOnFrom($place)['at']['made']));
        $place['at']['made']['again'] = true;
        self::assertSame(['from' => '2026-12-01T00:00:00Z'], Making::goneOnFrom($place));

        $stream = $this->reads('campaigns', approved: true);
        $this->provider($this->reports(), ['campaigns.waits' => [Http::response('oops', 500)]]);
        $run = $this->carry($this->ask($stream));
        self::assertSame([ConnectRun::FAILED, Refused::THEIR_FAULT], [$run->state, $run->why]);
        self::assertSame('rep-2', $run->cursor['at']['made']['number']);
        $this->provider($this->reports());
        $on = app(RunDesk::class)->goOnWhereItBroke($this->now($stream), $run->lane);
        self::assertNotNull($on);
        $this->travel(2)->hours();
        self::assertSame(ConnectRun::WHOLE, $this->carry($on)->state);
        self::assertSame([], $this->posts(), 'لم يُطلب من جديد');
    }

    #[Test]
    public function whoever_tries_an_account_twice_orders_no_second_report(): void
    {
        $this->reads('campaigns', approved: true);
        $account = ConnectAccount::query()->sole();
        $this->provider($this->reports());
        self::assertSame('report_not_ready', $this->tried($account));
        self::assertSame(2, $this->tried($account));
        self::assertCount(1, $this->posts());
    }

    #[Test]
    public function whoever_tries_an_account_again_after_the_yes_to_its_storage_gets_the_report_that_was_ordered_first(): void
    {
        $this->reads('campaigns');
        $account = ConnectAccount::query()->sole();
        $this->provider($this->reports());
        self::assertSame(['report_not_ready', 'storage_not_approved', 'storage_not_approved'], [$this->tried($account), $this->tried($account), $this->tried($account)]);
        $this->decide(ConnectStorage::query()->sole(), true);
        self::assertSame(2, $this->tried($account));
        self::assertCount(1, $this->posts());
    }

    public static function tables(): array
    {
        $head = "Day,Campaign,Name,Spend,Shown,Clicks\n";
        $row = "2026-12-21,c-1,Winter,1.000,10,1\n";

        return [
            'as it was asked for' => [$head.$row, null],
            'without a row' => [$head, null],
            'with its sums under it' => [$head.$row."Total,,,1.000,10,1\n", null],
            'with nothing under its headings but its sums' => [$head."Total,,,0.000,0,0\n", null],
            'with its days in another form' => [$head.str_repeat("12/21/2026,c-1,Winter,900.000,10,1\n", 2), 'other_shape'],
            'with the hour in its days' => [$head."2026-12-21T00:00:00Z,c-1,Winter,900.000,10,1\n", 'other_shape'],
            'with a row that does not say its day' => [$head.$row.",c-2,Summer,50.000,10,1\n", 'other_shape'],
            'with one day in another form under the others' => [$head.$row."12/22/2026,c-1,Winter,900.000,10,1\n", 'other_shape'],
            'with a last line nobody described' => [$head.$row."Average,,,1.000,10,1\n", 'other_shape'],
            'with nothing in it, not even a heading' => ['', 'other_shape'],
            'with a column more' => ["Day,Campaign,Name,Spend,Shown,Clicks,New\n2026-12-21,c-1,Winter,1.000,10,1,x\n", null],
            'with a column less' => ["Day,Campaign,Name,Spend,Shown\n2026-12-21,c-1,Winter,1.000,10\n", 'other_columns'],
            'of a day before' => [$head.$row."2026-12-19,c-1,Winter,1.000,10,1\n", 'other_days'],
            'of a day to come' => [$head."2026-12-24,c-1,Winter,1.000,10,1\n".$row, 'other_days'],
            'with another table under its sums' => [$head.$row."Total,,,1.000,10,1\n".$row, 'other_shape'],
            'with a quotation mark that is never closed' => [$head."2026-12-21,c-1,\"Winter,1.000,10,1\n".$row, 'other_shape'],
        ];
    }

    #[Test]
    #[DataProvider('tables')]
    public function it_is_the_report_that_was_asked_for_or_none_of_it_is_taken(string $table, ?string $why): void
    {
        $source = $this->sourceOf('ad_days');
        $this->provider($this->reports(), ['ad_days.waits' => [self::fromFile($this->folder(), 'ad_days.waits', 2)], 'ad_days.lies_at' => [Http::response(self::zip(['report.csv' => $table]))]]);
        $read = $this->readOut($source, 'ad_days');
        self::assertSame($why, $read['refused']?->detail);
        $rows = array_sum(array_map(static fn (Page $page): int => count($page->rows), $read['pages']));
        self::assertSame($why === null ? substr_count($table, '2026-12-21') : 0, $rows);
    }

    #[Test]
    public function a_list_of_amazon_tells_the_day_of_each_row_and_one_with_nothing_in_it_is_still_a_list(): void
    {
        $manifest = Manifest::of(require resource_path('connect/amazon_ads.php'));
        $expected = json_decode((string) file_get_contents(base_path('tests/Fixtures/connect/amazon_ads/expected.json')), true);
        $source = $this->connected($manifest, $this->ours, [], key: $expected['@key'], currency: $expected['@currency'])[1];
        ConnectStorage::query()->create(['company_id' => $this->ours->id, 'connect_account_id' => $source->connect_account_id, 'host' => $expected['@storages'][0], 'state' => ConnectStorage::APPROVED, 'decided_by' => $this->owner->id, 'decided_at' => now()]);
        $rows = json_decode((string) gzdecode((string) file_get_contents(base_path('tests/Fixtures/connect/amazon_ads/ad_days.lies_at.gz'))), true);
        $day = static fn (mixed $told): string => (string) json_encode([['date.value' => $told] + $rows[0], $rows[0]]);

        foreach (['as it came' => [json_encode($rows), null], 'an empty list' => ['[]', null], 'nothing' => ['', 'empty'], 'spaces' => [" \n", 'empty'], 'no day' => [$day(null), 'other_shape'], 'another form' => [$day('20261222'), 'other_shape']] as $how => [$text, $why]) {
            $this->provider($manifest, ['ad_days.lies_at' => [Http::response(gzencode((string) $text))]]);
            $read = $this->readOut($source, 'ad_days');
            self::assertSame($why, $read['refused']?->detail, $how);
            self::assertSame($why === null ? 1 : 0, count($read['pages']), $how);
        }
    }

    #[Test]
    public function the_days_are_put_into_the_question_and_one_that_is_ready_without_an_address_told_nothing(): void
    {
        $source = $this->sourceOf('ad_days');
        $this->provider($this->reports(), ['ad_days.waits' => [Http::response(['report' => ['state' => 'done', 'address' => null]])]]);
        $read = $this->readOut($source, 'ad_days');
        self::assertNull($read['refused']);
        self::assertSame([[]], array_map(static fn (Page $page): array => $page->rows, $read['pages']));
        self::assertSame(['of' => 'days', 'from' => ['y' => 2026, 'm' => 12, 'd' => 20], 'to' => '2026-12-23'], json_decode($this->sent[0]->body(), true));

        $source = $this->sourceOf('campaigns');

        foreach ([[], [['address' => 'https://'.self::CLOUD.'/1'], ['address' => 'https://'.self::CLOUD.'/2']]] as $parts) {
            $this->provider($this->reports(), ['campaigns.waits' => [Http::response(['report' => ['state' => 'done', 'parts' => $parts]])]]);
            self::assertSame('other_shape', $this->readOut($source, 'campaigns')['refused']?->detail);
        }
    }

    #[Test]
    public function a_place_that_leads_inside_is_not_asked_and_a_packed_file_holds_one_report(): void
    {
        $source = $this->sourceOf('ad_days');
        $ready = ['ad_days.waits' => [self::fromFile($this->folder(), 'ad_days.waits', 2)]];
        $this->leadsTo['files.shape-reports.example'] = ['93.184.216.34', '10.0.0.8'];
        $this->provider($this->reports(), $ready);
        $refused = $this->readOut($source, 'ad_days')['refused'];
        self::assertSame(Refused::NOT_ASKED, $refused?->why);
        self::assertSame([], array_filter($this->sent, static fn (Request $one): bool => str_contains($one->url(), 'files.')));

        $this->leadsTo = [];
        $this->provider($this->reports(), $ready + ['ad_days.lies_at' => [Http::response(self::zip(['one.csv' => 'a', 'two.csv' => 'b']))]]);
        self::assertSame('other_shape', $this->readOut($source, 'ad_days')['refused']?->detail);
    }

    #[Test]
    public function a_long_report_is_told_in_parts_and_goes_on_behind_what_was_told(): void
    {
        $source = $this->sourceOf('campaigns', approved: true);
        $rows = array_map(static fn (int $nth): array => ['campaign.id' => "c-{$nth}", 'campaign.name' => 'A name with } and " and \\ '.str_repeat('ا', $nth % 40), 'state' => 'active', 'more' => ['in' => [$nth]]], range(1, 2_500));

        foreach (['one on each line' => implode("\n", array_map(json_encode(...), $rows)), 'a list' => json_encode($rows, JSON_PRETTY_PRINT)] as $how => $text) {
            $this->provider($this->reports(), ['campaigns.lies_at' => [Http::response(gzencode((string) $text))]]);
            $pages = $this->readOut($source, 'campaigns')['pages'];
            self::assertSame([1_000, 1_000, 500], array_map(static fn (Page $page): int => count($page->rows), $pages), $how);
            self::assertSame($rows[2_499]['campaign.name'], $pages[2]->rows[499]->values['name'], $how);

            $on = $this->readOut($source, 'campaigns', new Wanted('incremental', cursor: $pages[0]->cursor))['pages'];
            self::assertSame([1_000, 500], array_map(static fn (Page $page): int => count($page->rows), $on), $how);
            self::assertSame('c-1001', $on[0]->rows[0]->key, $how);
        }

        $this->provider($this->reports(), ['campaigns.lies_at' => [Http::response(gzencode(substr((string) json_encode($rows), 0, -1)))]]);
        self::assertSame(['cut_off', []], [($read = $this->readOut($source, 'campaigns'))['refused']?->detail, $read['pages']]);
    }

    #[Test]
    public function a_manifest_says_all_three_steps_and_names_no_pattern_for_a_storage(): void
    {
        $told = require base_path('tests/Fixtures/connect/_shape/shape_reports.php');
        self::assertSame([], ManifestCheck::problems($told));
        $with = static function (string $place, mixed $value) use ($told): array {
            data_set($told, "datasets.ad_days.{$place}", $value);

            return array_column(ManifestCheck::problems($told), 'why');
        };
        $lies = $told['datasets']['ad_days']['made']['lies_at'];

        foreach ([
            'made.asks.ask.reading' => ['It is fine.', 'post_without_proof'], 'made.asks.number' => [null, 'not_a_place'], 'made.waits.ask.path' => ['/v1/reports/last', 'report_nowhere'],
            'made.waits.failed' => [[], 'missing'], 'made.waits.works' => [['done'], 'unknown_word'], 'made.waits.again_after' => [1, 'out_of_bounds'], 'made.waits.most_minutes' => [100_000, 'out_of_bounds'],
            'made.lies_at' => [['storage' => ['*.shape-reports.example' => 'https://docs.shape-reports.example/reports']] + $lies, 'not_a_host'],
            'made.lies_at.storage' => [['files.shape-reports.example' => 'somebody said so'], 'storage_without_proof'], 'made.lies_at.columns' => [[], 'missing'], 'made.lies_at.day' => ['Date', 'unknown_field'], 'made.lies_at.below' => [['12/'], 'out_of_bounds'],
            'made.lies_at.most_times' => [1_000, 'out_of_bounds'], 'made.lies_at.packed' => ['rar', 'unknown_word'], 'made.more' => [1, 'unknown_word'], 'pages' => [['kind' => 'none'], 'not_with_a_report'],
        ] as $place => [$value, $why]) {
            self::assertContains($why, $with($place, $value), $place);
        }
    }

    private function reports(): Manifest
    {
        return $this->shape('shape_reports');
    }

    private function folder(): string
    {
        return base_path('tests/Fixtures/connect/_shape/shape_reports');
    }

    private function sourceOf(string $dataset, bool $approved = false, string $key = 'store-1'): ConnectSource
    {
        return ConnectSource::query()->findOrFail($this->reads($dataset, $approved, $key)->connect_source_id);
    }

    private function reads(string $dataset, bool $approved = false, string $key = 'store-1'): ConnectStream
    {
        $this->reading = $dataset;
        [$source, $stream] = $this->readFrom($this->ours, 'shape_reports', $dataset, key: $key);
        $approved && ConnectStorage::query()->create(['company_id' => $this->ours->id, 'connect_account_id' => $source->connect_account_id, 'host' => self::CLOUD, 'state' => ConnectStorage::APPROVED, 'decided_by' => $this->owner->id, 'decided_at' => now()]);

        return $stream;
    }

    private function ask(ConnectStream $stream): ConnectRun
    {
        return app(RunDesk::class)->ask($this->now($stream), Taking::INCREMENTAL);
    }

    private function decide(ConnectStorage $storage, bool $isApproved, ?string $host = null): void
    {
        app(StorageDesk::class)->decide(ConnectAccount::query()->findOrFail($storage->connect_account_id), $storage->id, $isApproved, $host ?? $storage->host, $this->owner);
    }

    /** شخصٌ يجرّب الحساب: كم صفّاً أُخذ، أو لماذا لا */
    private function tried(ConnectAccount $account): int|string
    {
        $this->reading = 'campaigns';
        try {
            return app(Proof::class)->onePage($this->again($account), null, 'campaigns')['taken'];
        } catch (NotSo $not) {
            return $not->problems[0];
        } catch (Refused $refused) {
            return $refused->detail ?? $refused->why;
        }
    }

    private function campaigns(): int
    {
        return DB::table('fabric_campaigns')->where('company_id', $this->ours->id)->count();
    }

    private function posts(): array
    {
        return array_values(array_filter($this->sent, static fn (Request $one): bool => $one->method() === 'POST'));
    }

    private function logged(): \ArrayObject
    {
        $all = new \ArrayObject;
        Log::listen(static fn ($line) => $all->append((string) json_encode([$line->message, $line->context])));

        return $all;
    }

    private static function zip(array $files): string
    {
        $at = (string) tempnam(sys_get_temp_dir(), 'made');
        $zip = new \ZipArchive;
        $zip->open($at, \ZipArchive::OVERWRITE);
        array_walk($files, static fn (string $text, string $name) => $zip->addFromString($name, $text));
        $zip->close();

        return tap((string) file_get_contents($at), static fn () => unlink($at));
    }

    private static function sorted(array $stands): array
    {
        return array_replace(['number' => null, 'since' => null, 'again' => null, 'done' => null], $stands);
    }
}
