<?php

namespace Tests\Feature\Connect\Runs;

use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\Fabric\FabricRecord;
use App\Support\Connect\Adapters\Known;
use App\Support\Connect\Contracts\Call;
use App\Support\Connect\Contracts\MakesAReport;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\Reply;
use App\Support\Connect\Contracts\Wanted;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Runs\AccountState;
use App\Support\Connect\Runs\Due;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\Runner;
use App\Support\Connect\Runs\RunRefused;
use App\Support\Connect\Runs\Shift;
use App\Support\Connect\Runs\Stops;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/**
 * يريد كثيرون الشيءَ نفسَه معاً، وينقطع شيء، ويجيب مزوّدٌ بنصف جواب: ما الذي تحفظه القراءةُ في ذلك كلِّه.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Runs/AReadingKeepsItsPlaceAndItsTurnTest.php
 */
class AReadingKeepsItsPlaceAndItsTurnTest extends TestCase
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
    }

    #[Test]
    public function an_account_is_well_once_each_stream_that_was_chosen_came_to_an_end_and_not_before(): void
    {
        [$source, $orders] = $this->readFrom($this->ours);
        $this->theProviderGives(static fn (): array => [self::page([])]);
        $this->carry($this->ask($orders));
        self::assertSame([AccountState::HEALTHY, null, null], $this->health($source));

        // اختير الآن ولم يأتِ منه شيءٌ بعد: لا أحدَ يستطيع أن يقول كيف حالُه. ولا يُقال إنّ شيئاً لم يُقرأ قطّ: الطلباتُ قُرئت
        $returns = $this->streamOf($source, 'returns', ['mark_at' => null, 'on_since' => now()]);
        self::assertSame([AccountState::UNKNOWN, 'not_all_yet', 'wait'], $this->health($source));

        $this->theProviderGives(static fn (): array => throw self::refused(Refused::NOT_ALLOWED));
        $this->carry($this->ask($returns));
        self::assertSame([AccountState::DEGRADED, 'not_allowed', 'look_at_the_run'], $this->health($source));

        $this->theProviderGives(static fn (): array => [self::page([])]);
        $this->carry($this->ask($returns));
        self::assertSame([AccountState::HEALTHY, null, null], $this->health($source));

        // ما لم يُقرأ منذ هذه المدّة متأخّر، ولو لم يفشل شيءٌ قطّ
        $refunds = $this->streamOf($source, 'products', ['mark_at' => null, 'on_since' => now()->subHours(5)]);
        self::assertSame(ConnectStream::NEVER, $refunds->state);
        self::assertSame([AccountState::DEGRADED, 'late', 'read_now'], $this->health($source));
    }

    #[Test]
    public function a_mark_the_provider_does_not_know_any_more_is_replaced_by_reading_everything_once(): void
    {
        $stream = $this->streamOf($this->sourceOf([1 => $this->shopWith(['by' => ['kind' => 'cursor', 'next' => 'next']])]), as: ['mark_at' => null]);
        $knows = ['a'];
        $new = 'a';
        $this->theProviderGives(static function (Wanted $wanted) use (&$knows, &$new): array {
            return $wanted->mode === Taking::FULL || in_array($wanted->cursor['mark'] ?? null, $knows, true) ? [self::page([], true, ['mark' => $new])] : throw self::refused(Refused::GONE);
        });
        $this->carry($this->ask($stream, Taking::FULL));
        self::assertSame('a', $this->now($stream)->cursor['mark']);

        // بالساعة وحدَها
        $this->travel(2)->days();
        [$knows, $new] = [['b'], 'b'];
        self::assertSame([ConnectRun::FAILED, Refused::GONE], array_values($this->carry($this->ask($stream))->only(['state', 'why'])));
        self::assertSame([null, ConnectStream::FAILING], [$this->now($stream)->cursor, $this->now($stream)->state]);
        $this->travel(2)->hours();
        $this->minute();
        $this->carry(ConnectRun::query()->where('mode', Taking::FULL)->latest('id')->firstOrFail());
        self::assertSame(['b', ConnectStream::WELL], [$this->now($stream)->cursor['mark'], $this->now($stream)->state]);
        self::assertSame(ConnectRun::WHOLE, $this->carry($this->ask($stream))->state);

        // ولا الجديدةُ تُقبل: فليست علامةً قديمة، ولا يُقرأ كلُّ شيءٍ مرّةً بعد مرّة
        $knows = [];
        $this->carry($this->ask($stream));
        self::assertSame(ConnectStream::STANDS, $this->now($stream)->state);
        self::assertTrue($this->now($stream)->next_at?->greaterThan(now()->addHours(23)));

        // يطلب أحدُهم كلَّ شيء، ويمضي بالعلامة التي جاءت معه
        [$knows, $new] = [['c'], 'c'];
        $this->carry($this->ask($stream, Taking::FULL, by: true));
        self::assertSame(['c', ConnectStream::WELL], [$this->now($stream)->cursor['mark'], $this->now($stream)->state]);
        self::assertSame(ConnectRun::WHOLE, $this->carry($this->ask($stream))->state);
    }

    /** عددٌ لا يسعه عمود: يُقال إنّ الكلَّ لا يوافقه، ولا تسقط به صفحةٌ جاءت */
    #[Test]
    public function a_total_beyond_counting_breaks_no_page_and_is_no_whole(): void
    {
        [, $stream] = $this->readFrom($this->ours, dataset: 'returns', as: ['mark_at' => null]);
        $page = static fn (int ...$ids) => Http::response(['meta' => ['total' => 99_999_999_999, 'currency' => 'KWD'], 'orders' => [['id' => 1, 'returns' => array_map(static fn (int $id): array => ['id' => $id, 'stage' => 'open', 'at' => 1_798_000_000, 'amount' => 1], $ids)]]]);
        $this->provider($this->shape('shape_shop'), ['returns' => [$page(1, 2), $page(3), $page()]]);

        $run = $this->ask($stream, Taking::FULL);
        $this->slice($run);
        $run = $this->now($run);
        self::assertSame(['total_does_not_fit', 3, 4_294_967_295], [$run->detail, $run->rows_seen, $run->told_total]);
        self::assertNull($this->now($stream)->whole_at);
    }

    #[Test]
    public function a_page_for_people_between_two_pages_is_asked_past_at_the_same_place(): void
    {
        [, $stream] = $this->readFrom($this->ours, as: ['from_day' => '2026-11-01', 'mark_at' => now()]);
        $calls = 0;
        $this->theProviderGives(static function (Wanted $wanted) use (&$calls): Generator {
            for ($nth = (int) ($wanted->cursor['at'] ?? 0); $nth < 5; $nth++) {
                if (++$calls === 4) throw self::refused(Refused::NOT_AN_ANSWER, 'sign_in_page');
                yield self::page([self::order((string) $nth, '2026-12-01T00:00:00Z')], $nth === 4, ['at' => $nth + 1]);
            }
        });
        $run = $this->carry($this->ask($stream, Taking::FULL));
        self::assertSame([ConnectRun::WHOLE, 5, 5, 6], [$run->state, $run->pages, $run->rows_fresh, $calls]);
    }

    #[Test]
    public function a_long_history_that_broke_off_goes_on_from_the_page_it_broke_off_at(): void
    {
        [, $stream] = $this->readFrom($this->ours, as: ['from_day' => '2026-11-01', 'mark_at' => now(), 'next_at' => now()->addMonth(), 'every_minutes' => 44_640]);
        $isDown = true;
        $asked = [];
        $this->theProviderGives(static function (Wanted $wanted) use (&$isDown, &$asked): Generator {
            for ($nth = (int) ($wanted->cursor['at'] ?? 0); $nth < 5; $nth++) {
                $asked[] = $nth;
                if ($nth === 3 && $isDown) throw self::refused(Refused::NOT_AN_ANSWER, 'page');
                yield self::page([self::order((string) $nth, '2026-12-01T00:00:00Z')], $nth === 4, ['at' => $nth + 1]);
            }
        });
        $broken = $this->carry($this->ask($stream, Taking::FULL));
        self::assertSame([ConnectRun::PARTIAL, [0, 1, 2, 3, 3, 3, 3], []], [$broken->state, $asked, (array) $this->now($stream)->covers], 'يُسأل بضعَ مرّاتٍ ثم يُقال');

        $asked = [];
        $isDown = false;
        $this->travel(7)->hours();
        self::assertSame(1, $this->minute()['mended']);
        $next = $this->carry($this->last());
        self::assertSame([ConnectRun::WHOLE, (string) $broken->id, [3, 4]], [$next->state, $next->goes_on_from, $asked]);
        self::assertSame([['2026-10-31T21:00:00Z', $broken->began_at->toIso8601ZuluString()]], $this->now($stream)->covers, 'حتى بدأت الأولى منهما');
    }

    #[Test]
    public function a_place_that_is_not_known_any_more_is_given_up_and_the_question_is_asked_from_its_beginning(): void
    {
        [, $stream] = $this->readFrom($this->ours, as: ['from_day' => '2026-12-01', 'mark_at' => now(), 'next_at' => now()->addMonth(), 'every_minutes' => 44_640]);
        $breaks = Refused::THEIR_FAULT;
        $this->theProviderGives(static function (Wanted $wanted) use (&$breaks): Generator {
            if ($wanted->cursor === null) yield self::page([], false, ['at' => 'b']);

            throw self::refused($breaks);
        });
        $this->carry($this->ask($stream, Taking::FULL));
        $breaks = Refused::GONE;
        $this->travel(7)->hours();
        $this->minute();
        self::assertSame([ConnectRun::FAILED, Refused::GONE], array_values($this->carry($this->last())->only(['state', 'why'])));
        self::assertNotSame(ConnectStream::STANDS, $this->now($stream)->state);

        $this->travel(7)->hours();
        $this->minute();
        self::assertSame([Taking::BACKFILL, null, null, ConnectRun::QUEUED], array_values($this->last()->only(['mode', 'cursor', 'goes_on_from', 'state'])));
    }

    #[Test]
    public function a_report_that_never_is_ready_is_looked_at_ever_more_seldom_and_ends_after_the_time_one_waits(): void
    {
        $this->app->bind(Known::REPORT.'invented_reports', static fn (): MakesAReport => new class implements MakesAReport
        {
            public function order(string $dataset, Wanted $wanted, array $settings): Call
            {
                return new Call("{$dataset}.order", 'POST', "{$settings['shop']}.shape-shop.example", '/api/v2/reports', [], ['since' => $wanted->since?->utc()->toIso8601ZuluString()]);
            }

            public function look(string $dataset, Reply $ordered): Call
            {
                return new Call("{$dataset}.look", 'GET', 'my-shop.shape-shop.example', "/api/v2/reports/{$ordered->body['number']}.json");
            }

            public function take(string $dataset, Reply $looked): ?Call
            {
                return null;
            }

            public function rows(string $dataset, Reply $taken): iterable
            {
                return [];
            }
        });
        $told = $this->shopWith([]);
        unset($told['messages']);
        $told['datasets'] = ['orders' => [
            'report' => ['kind' => 'invented_reports', 'asks' => [
                'order' => ['method' => 'POST', 'path' => '/api/v2/reports', 'reading' => 'It writes a report and changes nothing: https://docs.shape-shop.example/reports', 'body' => ['since' => '{since}']],
                'look' => ['path' => '/api/v2/reports/{key}.json'], 'take' => ['path' => '/api/v2/files/{key}.csv', 'answer' => 'csv'],
            ]],
            'rows' => '', 'by' => ['kind' => 'changed'], 'zone' => 'Asia/Kuwait',
            'map' => ['key' => 'id', 'state' => ['is' => 'placed'], 'placed_at' => ['at', 'moment:Y-m-d H:i'], 'currency' => 'currency', 'total' => ['total', 'money']],
        ]];
        $stream = $this->streamOf($this->sourceOf([1 => $told]));
        $this->provider(Manifest::of($told), ['orders.order' => [Http::response(['number' => 'r1'])], 'orders.look' => [Http::response(['ready' => false])]]);
        $run = $this->ask($stream);
        $from = now();
        $run = $this->carry($run, 200);

        self::assertSame([ConnectRun::FAILED, Refused::TOO_FAST, 'report_not_ready', 0], [$run->state, $run->why, $run->detail, $run->pages]);
        self::assertEqualsWithDelta(36, $from->diffInHours(now(), true), 1.5);
        self::assertLessThan(80, count($this->sent));
        self::assertCount(1, array_filter($this->sent, static fn ($one): bool => $one->method() === 'POST'), 'طُلب مرّة');
    }

    #[Test]
    public function of_a_shop_with_few_orders_most_are_not_taken_for_gone_because_a_list_was_short(): void
    {
        [, $stream] = $this->readFrom($this->ours);
        $keys = range(1, 20);
        $this->theProviderGives(static function () use (&$keys): array {
            return [self::page(array_map(static fn (int $key): Row => self::order((string) $key, '2026-12-23T11:10:00Z'), $keys))];
        });
        $days = self::days('2026-12-10', '2026-12-23');
        $this->carry($this->ask($stream, Taking::BACKFILL, $days, true));
        $compare = function (array $there, bool $isBelieved = false) use (&$keys, $stream, $days): array {
            $keys = $there;
            $this->travel(1)->minutes();
            $run = $this->carry(app(RunDesk::class)->ask($this->now($stream), Taking::RECONCILE, $days, $this->insider, $isBelieved));

            return [$run->rows_gone, $run->why];
        };

        self::assertSame([0, 'missing_not_believed'], $compare([1]));
        // جديدٌ كثيرٌ لا يعوّض عمّا كان هنا
        self::assertSame([0, 'missing_not_believed'], $compare([1, ...range(100, 160)]));
        self::assertSame([3, null], $compare([...range(1, 17), ...range(100, 160)]));
        self::assertSame([74, null], $compare([1, 2, 3, 4], true));
    }

    #[Test]
    public function one_that_a_person_halts_stays_halted_whatever_the_clock_was_about_to_do(): void
    {
        [, $stream] = $this->readFrom($this->ours);
        $this->theProviderGives(static fn (): array => [self::page([])]);
        $run = $this->ask($stream);
        $stop = app(Stops::class)->stop((string) $this->ours->id, null, 'توقّف', null, $this->owner);
        $this->slice($run);
        app(Stops::class)->lift($stop, null, $this->owner);
        $this->onceTheDatabaseIsAsked('connect_sources', fn () => app(RunDesk::class)->stop($this->now($run), $this->insider));
        self::assertSame(0, $this->minute()['gone_on']);
        self::assertSame([ConnectRun::STOPPED, RunDesk::BY_A_PERSON, (string) $this->insider->id], array_values($this->now($run)->only(['state', 'why', 'stopped_by'])));
    }

    #[Test]
    public function a_worker_that_failed_lets_go_of_its_own_lease_and_of_no_other(): void
    {
        [, $stream] = $this->readFrom($this->ours);
        $run = $this->ask($stream);
        $dead = fake()->uuid();
        $run->update(['state' => ConnectRun::RUNNING, 'lease' => $dead, 'lease_until' => now()->addMinutes(4), 'began_at' => now()]);
        $this->travel(5)->minutes();
        $this->theProviderGives(static function () use ($dead, $run): Generator {
            // يقرأ الثاني، ويُقال الآن إنّ الأوّل مات
            self::assertNull(app(Runner::class)->brokeOff((string) $run->id, $dead));
            yield self::page([self::order('1', '2026-12-23T11:10:00Z')]);
        });
        self::assertSame(1, app(Shift::class)->work(5)['slices']);
        self::assertSame([ConnectRun::WHOLE, 1], array_values($this->now($run)->only(['state', 'pages'])));

        // وما انكسر حاملُه نفسُه يُعاد إلى الصفّ بعد حين، ولا يقف أمام غيره في الدقيقة نفسِها
        $this->travel(1)->hours();
        $run = $this->ask($stream);
        [, $second] = $this->readFrom($this->ownBooks);
        $other = $this->ask($second);
        $this->theProviderGives(static fn (Wanted $wanted, ConnectSource $asked): array => (string) $asked->company_id === (string) $run->company_id ? throw new \RuntimeException('انكسر') : [self::page([])]);
        $did = app(Shift::class)->work(10);
        self::assertSame([2, 1], [$did['slices'], $did['broke']]);
        self::assertSame([ConnectRun::QUEUED, 'the_worker_stopped', 1, null], array_values($this->now($run)->only(['state', 'why', 'tries', 'lease'])));
        self::assertTrue($this->now($run)->due_at?->isFuture());
        self::assertSame(ConnectRun::WHOLE, $this->now($other)->state);
    }

    #[Test]
    public function what_breaks_before_a_lease_is_taken_is_not_tried_over_and_over_in_one_minute(): void
    {
        [$source, $stream] = $this->readFrom($this->ours);
        $run = $this->ask($stream);
        DB::table('connect_sources')->where('id', $source->id)->delete();
        $did = app(Shift::class)->work(5);
        self::assertSame([1, 1], [$did['slices'], $did['broke']]);
        self::assertSame(ConnectRun::QUEUED, $this->now($run)->state);
    }

    #[Test]
    public function a_reading_that_stood_still_for_days_waits_for_the_provider_as_long_as_any_other(): void
    {
        [, $stream] = $this->readFrom($this->ours);
        $turn = 0;
        $this->theProviderGives(static function (Wanted $wanted) use (&$turn): Generator {
            if (++$turn === 1) yield self::page([self::order('1', '2026-12-23T11:10:00Z')], false, ['at' => 'b']);
            if ($turn <= 3) throw self::refused(Refused::TOO_FAST, after: 5);

            yield self::page([self::order('2', '2026-12-23T11:20:00Z')]);
        });
        $run = $this->ask($stream);
        $this->slice($run);
        $stop = app(Stops::class)->stop((string) $this->ours->id, null, 'توقّف', null, $this->owner);
        $this->travel(1)->hours();
        $this->slice($run);
        $this->travel(2)->days();
        app(Stops::class)->lift($stop, null, $this->owner);
        $this->minute();
        $this->slice($run);
        self::assertSame([ConnectRun::QUEUED, Refused::TOO_FAST], array_values($this->now($run)->only(['state', 'why'])));

        // وليس سكوتاً من المزوّد أنّ أحداً عندنا لم يأتِ يومين
        $this->travel(2)->days();
        $this->slice($run);
        self::assertSame(ConnectRun::QUEUED, $this->now($run)->state);
        $run = $this->carry($run);
        self::assertSame([ConnectRun::WHOLE, 2, 'b'], [$run->state, $run->rows_fresh, $this->wanted[3]->cursor['at']]);
    }

    #[Test]
    public function an_hour_of_minutes_asks_for_one_thing_once(): void
    {
        [, $stream] = $this->readFrom($this->ours, as: ['every_minutes' => 60, 'next_at' => now()->addMinutes(5)]);
        $this->theProviderGives(static fn (): array => [self::page([self::order('1', '2026-12-23T11:10:00Z')])]);

        for ($minute = 0; $minute < 60; $minute++) {
            $this->travel(1)->minutes();
            app(Shift::class)->work(5);
        }

        $runs = ConnectRun::query()->where('connect_stream_id', $stream->id)->get();
        self::assertLessThanOrEqual(2, $runs->count());
        self::assertSame([ConnectRun::WHOLE], $runs->pluck('state')->unique()->all());
        self::assertCount($runs->count(), $this->wanted);
        self::assertSame(1, FabricRecord::query()->count());
    }

    #[Test]
    public function holes_and_silence_of_one_company_are_seen_however_many_streams_of_another_stand_still(): void
    {
        [$account] = $this->connected($this->shape('shape_shop'), $this->theirs);
        [$sources, $streams] = [[], []];

        for ($nth = 0; $nth < Due::AT_ONCE; $nth++) {
            $id = fake()->uuid();
            $sources[] = ['id' => $id, 'connect_account_id' => $account->id, 'held_by' => $this->theirs->id, 'company_id' => $this->theirs->id, 'kind' => 'store', 'source_key' => 'x'.$nth, 'live_key' => 'x'.$nth, 'name' => 'مصدر مخترع', 'currency' => 'KWD', 'zone' => 'Asia/Kuwait', 'state' => ConnectSource::GIVEN];
            $streams[] = ['company_id' => $this->theirs->id, 'connect_source_id' => $id, 'dataset' => 'orders', 'is_on' => true, 'every_minutes' => 60, 'on_since' => now(), 'next_at' => now()->addHour(), 'from_day' => '2026-11-01', 'covers' => '[["2026-12-01T00:00:00Z","2026-12-20T12:00:00Z"]]', 'state' => 'well', 'whole_at' => now()->subDays(3)];
        }
        foreach (array_chunk($sources, 50) as $some) ConnectSource::query()->insert($some);
        foreach (array_chunk($streams, 50) as $some) ConnectStream::query()->insert($some);

        app(Stops::class)->stop((string) $this->theirs->id, null, 'توقّف', null, $this->owner);
        $this->travel(1)->minutes();
        $this->readFrom($this->ours, as: ['from_day' => '2026-12-01', 'covers' => [['2026-12-15T00:00:00Z', '2026-12-20T12:00:00Z']], 'state' => 'well', 'whole_at' => now()->subDays(3)]);
        $found = ['mended' => 0, 'late' => 0];

        for ($turn = 0; $turn < 2; $turn++) {
            $did = $this->minute();
            $found = ['mended' => $found['mended'] + $did['mended'], 'late' => $found['late'] + $did['late']];
            $this->travel(1)->minutes();
        }

        self::assertSame(['mended' => 1, 'late' => 1], $found);
    }

    #[Test]
    public function a_row_asked_for_beside_others_is_asked_for_too_or_it_is_said_that_it_cannot_be_now(): void
    {
        [, $stream] = $this->readFrom($this->ours);
        $desk = app(RunDesk::class);
        $isRefused = null;
        $this->theProviderGives(function (Wanted $wanted) use ($desk, $stream, &$isRefused): array {
            try {
                $isRefused ??= $desk->askForThese($stream, ['9'], $this->insider)->id;
            } catch (RunRefused $refused) {
                $isRefused = $refused->problem;
            }

            return [self::page([self::order((string) $wanted->key, '2026-12-23T11:10:00Z')])];
        });
        $run = $desk->askForThese($stream, ['7'], $this->insider);
        self::assertSame([$run->id, $run->id], [$desk->askForThese($stream, ['8', '7'], $this->insider)->id, $desk->askForThese($stream, ['7'], $this->insider)->id]);
        self::assertSame(['7', '8'], $this->now($run)->cursor['keys']);
        $this->carry($run);
        self::assertSame(['7', '8'], array_map(static fn (Wanted $one): ?string => $one->key, $this->wanted));
        self::assertSame('another_one_reads', $isRefused, 'وهي محمولة');

        // أن يصدّق شخصٌ ما غاب شيءٌ غيرُ المقارنة نفسِها قبل أن ينظر أحد
        $days = self::days('2026-12-10', '2026-12-23');
        $compares = $desk->ask($stream, Taking::RECONCILE, $days);
        self::assertSame([$compares->id, true], [$desk->ask($stream, Taking::RECONCILE, $days, $this->insider, isBelieved: true)->id, $this->now($compares)->is_believed]);
    }

    #[Test]
    public function a_day_that_is_missing_at_the_beginning_is_read_by_itself(): void
    {
        [, $stream] = $this->readFrom($this->ours, as: ['from_day' => '2026-12-13', 'covers' => [['2026-12-13T21:00:00Z', '2026-12-23T12:00:00Z']], 'state' => 'well', 'whole_at' => now()]);
        self::assertSame(1, $this->minute()['mended']);
        self::assertSame(['2026-12-13', '2026-12-13'], [$this->last()->from_day?->toDateString(), $this->last()->to_day?->toDateString()]);
        $this->theProviderGives(static fn (): array => [self::page([])]);
        $this->carry($this->last());
        self::assertSame([['2026-12-12T21:00:00Z', '2026-12-23T12:00:00Z']], $this->now($stream)->covers);
        $this->travel(7)->hours();
        self::assertSame(0, $this->minute()['mended']);
    }

    private function ask(ConnectStream $stream, string $mode = Taking::INCREMENTAL, ?Span $days = null, bool $by = false): ConnectRun
    {
        return app(RunDesk::class)->ask($this->now($stream), $mode, $days, $by ? $this->insider : null);
    }

    private function last(): ConnectRun
    {
        return ConnectRun::query()->where('lane', ConnectRun::PAST)->latest('id')->firstOrFail();
    }

    private static function days(string $from, string $to): Span
    {
        return new Span(CarbonImmutable::parse($from, 'UTC'), CarbonImmutable::parse($to, 'UTC'));
    }

    /** @return array{0: string, 1: ?string, 2: ?string} */
    private function health(ConnectSource $source): array
    {
        $its = $this->healthOf($source);

        return [$its->state, $its->why, $its->next];
    }

    /**
     * المتجرُ المخترعُ بقراءةٍ أخرى لطلباته.
     *
     * @param  array<string, mixed>  $orders
     * @return array<string, mixed>
     */
    private function shopWith(array $orders): array
    {
        $told = require base_path('tests/Fixtures/connect/_shape/shape_shop.php');
        $told['datasets']['orders'] = $orders + $told['datasets']['orders'];

        return $told;
    }

    /** @param  array<int, array<string, mixed>>  $versions */
    private function sourceOf(array $versions): ConnectSource
    {
        $this->theManifestsAre($versions);

        return $this->connected(Manifest::of($versions[1]), $this->ours)[1];
    }

    /** يقع شيءٌ بجانبه: مرّةً، بعد أن سُئلت القاعدةُ عن شيءٍ فيه هذه الكلمة */
    private function onceTheDatabaseIsAsked(string $word, \Closure $does): void
    {
        $isDone = false;
        DB::listen(static function ($query) use (&$isDone, $word, $does): void {
            if (! $isDone && str_starts_with($query->sql, 'select') && str_contains($query->sql, $word)) {
                $isDone = true;
                $does();
            }
        });
    }
}
