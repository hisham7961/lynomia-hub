<?php

namespace Tests\Feature\Connect\Runs;

use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\Fabric\FabricRecord;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\Wanted;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\Runner;
use App\Support\Connect\Runs\RunRefused;
use App\Support\Connect\Runs\Shift;
use App\Support\Fabric\Contracts\Covered;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/**
 * قُتل حاملُها، أو أخذها غيرُه، أو طُلبت مرّتين، أو قيل لها «انتظر»، أو انقطعت: لا يضيع شيء، ولا يدخل شيءٌ مرّتين، ولا
 * يُقال عن جزءٍ إنّه كلُّ شيء.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Runs/AReadingGoesOnWhereItWasTest.php
 */
class AReadingGoesOnWhereItWasTest extends TestCase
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
    public function what_came_is_kept_with_how_far_it_came_and_the_next_one_begins_where_it_began(): void
    {
        [$source, $stream] = $this->readFrom($this->ours);
        $this->theProviderGives(static fn (): array => [self::page([self::order('1', '2026-12-23T11:10:00Z'), self::order('2', '2026-12-23T11:20:00Z')], false, ['at' => 'b']), self::page([self::order('3', '2026-12-23T11:30:00Z')])]);

        $run = $this->ask($stream);
        self::assertSame($run->id, $this->ask($stream)->id, 'المطلوبةُ مرّتين واحدة');
        self::assertSame(1, ConnectRun::query()->count());
        $run = $this->carry($run);

        self::assertSame([ConnectRun::WHOLE, 2, 3, 3, 0, null], [$run->state, $run->pages, $run->rows_seen, $run->rows_fresh, $run->rows_refused, $run->lease]);
        self::assertSame('2026-12-23T11:00:00Z', $this->wanted[0]->since?->toIso8601ZuluString());
        $stream = $this->now($stream);
        self::assertSame('2026-12-23T12:00:00Z', $stream->mark_at?->toIso8601ZuluString());
        self::assertSame('2026-12-23T11:30:00Z', $stream->told_at?->toIso8601ZuluString(), 'أحدثُ لحظةٍ عند المصدر غيرُ لحظتنا');

        // الشيءُ نفسُه مع القراءة التالية، كما يأتي به التداخل
        $this->travelTo(CarbonImmutable::parse('2026-12-23 13:00:00', 'UTC'));
        $run = $this->carry($this->ask($stream));
        self::assertSame('2026-12-23T12:00:00Z', $this->wanted[1]->since?->toIso8601ZuluString());
        self::assertSame([0, 3], [$run->rows_fresh, $run->rows_same]);
        self::assertSame(3, FabricRecord::query()->count(), 'قراءةٌ ثانيةٌ لا تضيف شيئاً');
        $covered = $this->covered($source);
        self::assertSame([Covered::WHOLE, '2026-12-23T11:00:00Z', '2026-12-23T13:00:00Z', 0], [$covered->state, $covered->from?->toIso8601ZuluString(), $covered->to?->toIso8601ZuluString(), $covered->lag]);
    }

    #[Test]
    public function a_worker_that_is_killed_leaves_nothing_half_done_and_another_goes_on_from_the_last_page(): void
    {
        [, $stream] = $this->readFrom($this->ours);
        $this->theProviderGives(static function (Wanted $wanted): Generator {
            if ($wanted->cursor === null) {
                yield self::page([self::order('1', '2026-12-23T11:10:00Z')], false, ['at' => 'b']);

                throw new \RuntimeException('انطفأ الجهاز');
            }

            yield self::page([self::order('2', '2026-12-23T11:20:00Z')]);
        });
        $run = $this->ask($stream);

        try {
            $this->slice($run);
            self::fail('لم يُقتل');
        } catch (\RuntimeException) {
        }

        $now = $this->now($run);
        self::assertSame([ConnectRun::RUNNING, 'b', 1], [$now->state, $now->cursor['at'] ?? null, $now->pages]);
        // ما دام الإيجارُ قائماً لا يأخذها غيرُه، ومتى انقضى أخذها من يأتي بعده
        self::assertNull($this->slice($run));
        self::assertSame(0, app(Shift::class)->work(5)['slices']);
        self::assertCount(1, $this->wanted);
        $this->travel(5)->minutes();
        self::assertSame(1, app(Shift::class)->work(5)['slices']);
        $run = $this->now($run);

        self::assertSame([ConnectRun::WHOLE, 2, 2], [$run->state, $run->pages, $run->rows_fresh]);
        self::assertSame('b', $this->wanted[1]->cursor['at'] ?? null);
    }

    #[Test]
    public function a_page_that_broke_while_it_was_taken_in_is_asked_for_again_and_changes_nothing_twice(): void
    {
        [, $stream] = $this->readFrom($this->ours);
        $breaks = true;
        DB::listen(static function ($query) use (&$breaks): void {
            // دخلت الصفحة، ويوشك أن يُكتب إلى أين بلغت
            if ($breaks && preg_match('/^update .connect_runs. set .*rows_seen/', $query->sql) === 1) {
                $breaks = false;

                throw new \RuntimeException('قُتل بين الصفحة ومؤشّرها');
            }
        });
        $this->theProviderGives(static fn (Wanted $wanted): array => $wanted->cursor === null
            ? [self::page([self::order('1', '2026-12-23T11:10:00Z')], false, ['at' => 'b']), self::page([self::order('2', '2026-12-23T11:20:00Z')])] : [self::page([self::order('2', '2026-12-23T11:20:00Z')])]);
        $run = $this->ask($stream);

        try {
            $this->slice($run);
        } catch (\RuntimeException) {
        }

        self::assertFalse($breaks);
        self::assertSame([0, 0, null], [FabricRecord::query()->count(), $this->now($run)->pages, $this->now($run)->cursor]);
        $seconds = app(Runner::class)->brokeOff((string) $run->id, (string) $this->now($run)->lease);
        self::assertGreaterThanOrEqual(60, $seconds);
        $this->travel($seconds + 1)->seconds();
        $run = $this->carry($run);
        self::assertSame([ConnectRun::WHOLE, 2, 2], [$run->state, $run->rows_fresh, FabricRecord::query()->count()]);
    }

    #[Test]
    public function of_two_workers_the_one_that_was_taken_for_dead_writes_nothing_when_it_comes_back(): void
    {
        [, $stream] = $this->readFrom($this->ours);
        $run = $this->ask($stream);
        $isFirst = true;
        $this->theProviderGives(function () use (&$isFirst, $run): Generator {
            if ($isFirst) {
                $isFirst = false;
                // سكت أطولَ من إيجاره، وقرأ غيرُه كلَّ شيءٍ في هذه الأثناء
                $this->travel(5)->minutes();
                self::assertNull($this->slice($run));
                self::assertSame(ConnectRun::WHOLE, $this->now($run)->state);
            }

            yield self::page([self::order('1', '2026-12-23T11:10:00Z')]);
        });

        self::assertNull($this->slice($run));
        $run = $this->now($run);
        self::assertSame([ConnectRun::WHOLE, 1, 1], [$run->state, $run->pages, $run->rows_seen]);
    }

    #[Test]
    public function a_provider_that_says_too_fast_for_an_hour_is_waited_for_and_not_asked_meanwhile(): void
    {
        [, $stream] = $this->readFrom($this->ours);
        $until = now()->addHour();
        $this->theProviderGives(static fn (): array => now()->lessThan($until) ? throw self::refused(Refused::TOO_FAST, after: 600) : [self::page([self::order('1', '2026-12-23T11:10:00Z')])]);
        $run = $this->ask($stream);
        $wait = $this->slice($run);

        self::assertGreaterThanOrEqual(600, $wait);
        self::assertLessThanOrEqual(751, $wait, 'بعد الآخرين بقليل، لا بضعف ما طلب');
        self::assertSame([ConnectRun::QUEUED, Refused::TOO_FAST], [$this->now($run)->state, $this->now($run)->why]);
        self::assertGreaterThan(0, $this->slice($run), 'قبل وقتها لا تسمع إلا متى تعود');
        self::assertSame(0, app(Shift::class)->work(5)['slices']);
        self::assertCount(1, $this->wanted);
        $run = $this->carry($run);
        self::assertSame([ConnectRun::WHOLE, 1], [$run->state, $run->rows_fresh]);
        self::assertLessThanOrEqual(7, count($this->wanted));
    }

    #[Test]
    public function a_provider_that_stays_down_is_asked_so_often_and_each_time_later_and_then_it_is_told(): void
    {
        [$source, $stream] = $this->readFrom($this->ours);
        $this->theProviderGives(static fn (): array => throw self::refused(Refused::THEIR_FAULT));
        $run = $this->ask($stream);
        $waits = [];

        while (($wait = $this->slice($run)) !== null) {
            $waits[] = $wait;
            $this->travel($wait + 1)->seconds();
        }

        self::assertCount(7, $waits);
        self::assertCount(8, $this->wanted);
        self::assertGreaterThanOrEqual(1_920, $waits[5]);
        self::assertSame([ConnectRun::FAILED, Refused::THEIR_FAULT], [$this->now($run)->state, $this->now($run)->why]);
        self::assertSame([ConnectStream::FAILING, null], [$this->now($stream)->state, $this->now($stream)->whole_at]);
        self::assertSame(Covered::NEVER, $this->covered($source)->state);
    }

    #[Test]
    public function what_breaks_off_is_partial_the_spans_before_it_count_and_its_hole_is_told_and_read_again(): void
    {
        [$source, $stream] = $this->readFrom($this->ours, 'shape_ads', 'ad_days', ['from_day' => '2026-12-01', 'mark_at' => CarbonImmutable::parse('2026-12-22 21:00:00', 'UTC')]);
        $this->theProviderGives(static function (Wanted $wanted): Generator {
            if ($wanted->mode !== Taking::FULL) {
                yield self::page([]);

                return;
            }

            // بلغت مدّتان آخرَهما، وانقطعت في الثالثة
            yield self::page([], false, ['from' => '2026-12-07T21:00:00Z', 'until' => '2026-12-23T12:00:00Z']);
            yield self::page([], false, ['from' => '2026-12-14T21:00:00Z', 'until' => '2026-12-23T12:00:00Z', 'at' => 'x']);
            throw self::refused(Refused::NOT_AN_ANSWER, 'too_many_pages');
        });
        $run = $this->carry(app(RunDesk::class)->ask($stream, Taking::FULL));
        self::assertSame([ConnectRun::PARTIAL, Refused::NOT_AN_ANSWER, 'too_many_pages'], [$run->state, $run->why, $run->detail]);
        $this->carry($this->ask($stream));

        $covered = $this->covered($source, 'ad_days');
        self::assertSame(Covered::HOLES, $covered->state);
        self::assertSame([['2026-12-14T21:00:00Z', '2026-12-22T20:59:59Z']], array_map(static fn (array $one): array => [$one['from']->toIso8601ZuluString(), $one['to']->toIso8601ZuluString()], $covered->holes));
        self::assertFalse($covered->has(CarbonImmutable::parse('2026-12-10', 'UTC'), CarbonImmutable::parse('2026-12-20', 'UTC')));
        self::assertTrue($covered->has(CarbonImmutable::parse('2026-12-02', 'UTC'), CarbonImmutable::parse('2026-12-10', 'UTC')));

        // لا يلزم أن يطلب أحدٌ ما ينقص: يُقرأ وحدَه بعد حين، وكذا مرّةً لا أكثر
        self::assertSame(0, $this->minute()['mended']);
        $this->travel(7)->hours();
        self::assertSame(1, $this->minute()['mended']);
        $mends = ConnectRun::query()->where('mode', Taking::BACKFILL)->sole();
        self::assertSame(['2026-12-15', '2026-12-22'], [$mends->from_day?->toDateString(), $mends->to_day?->toDateString()]);
        // وحان الجديدُ كذلك، ويسبقه
        $this->carry(ConnectRun::query()->where('mode', Taking::INCREMENTAL)->where('state', ConnectRun::QUEUED)->sole());
        self::assertSame(ConnectRun::WHOLE, $this->carry($mends)->state);
        self::assertSame([], $this->covered($source, 'ad_days')->holes);
    }

    #[Test]
    public function the_first_history_goes_back_into_the_line_after_each_slice_and_another_company_gets_on(): void
    {
        [$source, $stream] = $this->readFrom($this->ours);
        [$another, $other] = $this->readFrom($this->ownBooks);
        $turns = [];
        $this->theProviderGives(static function (Wanted $wanted, ConnectSource $asked) use (&$turns, $source): Generator {
            $turns[] = $asked->id === $source->id ? 'long' : 'short';
            $most = $asked->id === $source->id ? 100 : 2;
            for ($page = (int) ($wanted->cursor['at'] ?? 0) + 1; $page <= $most; $page++) yield self::page([self::order("{$page}", '2026-12-22T10:00:00Z')], $page === $most, ['at' => $page]);
        });
        $long = app(RunDesk::class)->ask($stream, Taking::FULL);

        self::assertSame(0, $this->slice($long, 3), 'إلى الصفّ حالاً، خلف من ينتظر فيه');
        self::assertSame([ConnectRun::QUEUED, 3, 3], [$this->now($long)->state, $this->now($long)->pages, $this->now($long)->cursor['at']]);

        // سجلٌّ طويلٌ لشركة، والأخرى تأخذ دورَها بين شريحتين منه
        $its = app(RunDesk::class)->ask($other, Taking::FULL);
        $turns = [];
        $did = app(Shift::class)->work(30);
        self::assertSame([4, ['long', 'short', 'long', 'long']], [$did['slices'], $turns]);
        self::assertSame([ConnectRun::WHOLE, 100, ConnectRun::WHOLE, 2], [$this->now($long)->state, $this->now($long)->pages, $this->now($its)->state, $this->now($its)->pages]);
        self::assertSame([100, 2], [FabricRecord::query()->where('connect_source_id', $source->id)->count(), FabricRecord::query()->where('connect_source_id', $another->id)->count()]);
    }

    #[Test]
    public function an_account_is_asked_by_one_reading_at_a_time_and_what_is_new_goes_first(): void
    {
        [$source, $stream] = $this->readFrom($this->ours);
        $this->theProviderGives(static fn (): array => [self::page([])]);
        $past = app(RunDesk::class)->ask($stream, Taking::BACKFILL, self::days('2026-12-01', '2026-12-02'), $this->insider);
        $news = $this->ask($stream);

        self::assertGreaterThan(0, $this->slice($past), 'ما مضى ينتظر');
        self::assertCount(0, $this->wanted);
        self::assertNull($this->slice($news));
        $this->travel(1)->minutes();
        self::assertNull($this->slice($past));
        self::assertSame([ConnectRun::WHOLE, ConnectRun::WHOLE], [$this->now($past)->state, $this->now($news)->state]);
        self::assertSame(['2026-12-01', '2026-12-02'], [$this->wanted[1]->days?->from->toDateString(), $this->wanted[1]->days?->to->toDateString()]);
        self::assertSame(1, ConnectRun::query()->where('lane', ConnectRun::PAST)->where('connect_source_id', $source->id)->count());

        // ومن يحملها الآن لا يسأل معه أحدٌ الحسابَ نفسَه
        $first = $this->ask($stream);
        $second = app(RunDesk::class)->ask($stream, Taking::BACKFILL, self::days('2026-12-03', '2026-12-04'), $this->insider);
        $first->update(['state' => ConnectRun::RUNNING, 'lease' => fake()->uuid(), 'lease_until' => now()->addMinute()]);
        self::assertGreaterThanOrEqual(10, $this->slice($second));
        self::assertCount(2, $this->wanted);
    }

    #[Test]
    public function what_a_provider_does_not_have_or_what_makes_no_sense_is_refused_before_anything_begins(): void
    {
        [, $stream] = $this->readFrom($this->ours);
        [, $all] = $this->readFrom($this->ownBooks, dataset: 'returns');

        foreach ([
            'before_its_history' => fn () => app(RunDesk::class)->ask($stream, Taking::BACKFILL, self::days('2016-01-01', '2016-02-01'), $this->insider),
            'days_to_come' => fn () => app(RunDesk::class)->ask($stream, Taking::BACKFILL, self::days('2026-12-20', '2027-01-01'), $this->insider),
            'days_are_needed' => fn () => app(RunDesk::class)->ask($stream, Taking::BACKFILL, null, $this->insider),
            'not_by_days' => fn () => app(RunDesk::class)->ask($all, Taking::BACKFILL, self::days('2026-12-01', '2026-12-02'), $this->insider),
            'compared_with_every_reading' => fn () => app(RunDesk::class)->ask($all, Taking::RECONCILE, self::days('2026-12-01', '2026-12-02'), $this->insider),
            'unknown_mode' => fn () => app(RunDesk::class)->ask($stream, Taking::REPLAY, null, $this->insider),
        ] as $problem => $ask) {
            try {
                $ask();
                self::fail($problem);
            } catch (RunRefused $refused) {
                self::assertSame($problem, $refused->problem);
                self::assertDoesNotMatchRegularExpression('/[:_a-z]{4,}/', $refused->getMessage());
            }
        }

        self::assertSame(0, ConnectRun::query()->count());
    }

    #[Test]
    public function a_day_of_the_source_is_its_own_day_also_when_its_clock_is_changed(): void
    {
        // في هذه المنطقة ليلةُ 26 أكتوبر خمسٌ وعشرون ساعة
        $this->travelTo(CarbonImmutable::parse('2026-10-28 12:00:00', 'UTC'));
        [$source, $stream] = $this->readFrom($this->ours, 'shape_ads', 'ad_days', ['mark_at' => CarbonImmutable::parse('2026-10-24 22:00:00', 'UTC')]);
        $source->update(['zone' => 'Europe/Berlin']);
        $this->theProviderGives(static fn (): array => [self::page([])]);

        foreach (['2026-10-24', '2026-10-25', '2026-10-26'] as $day) $this->carry(app(RunDesk::class)->ask($stream, Taking::BACKFILL, self::days($day, $day), $this->insider));

        $covered = $this->covered($source, 'ad_days');
        self::assertSame(['2026-10-23T22:00:00Z', '2026-10-26T22:59:59Z', []], [$covered->from?->toIso8601ZuluString(), $covered->to?->toIso8601ZuluString(), $covered->holes]);
    }

    private function ask(ConnectStream $stream): ConnectRun
    {
        return app(RunDesk::class)->ask($stream, Taking::INCREMENTAL);
    }

    private static function days(string $from, string $to): Span
    {
        return new Span(CarbonImmutable::parse($from, 'UTC'), CarbonImmutable::parse($to, 'UTC'));
    }
}
