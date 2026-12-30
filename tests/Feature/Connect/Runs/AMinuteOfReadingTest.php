<?php

namespace Tests\Feature\Connect\Runs;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStorage;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Contracts\SaysWhetherToRead;
use App\Support\Connect\Contracts\Wanted;
use App\Support\Connect\Life\StorageDesk;
use App\Support\Connect\Runs\AccountState;
use App\Support\Connect\Runs\Due;
use App\Support\Connect\Runs\MayRead;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\Shift;
use App\Support\Connect\Runs\Stops;
use App\Support\Fabric\Contracts\Covered;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\Taken;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\Contracts\TellsHowFarASourceGoes;
use App\Support\Ops\Health as Beats;
use Carbon\CarbonImmutable;
use Closure;
use Generator;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/**
 * `hub:connect`: دقيقةٌ محدودةُ الزمن. لا تسأل أحداً حيث لا شركةَ مفعَّلة، ولا تخلط شركةً بأخرى، ولا تبتلع ما ردّه بابُ
 * الحقائق.
 */
class AMinuteOfReadingTest extends TestCase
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
        $this->theProviderGives(static fn (): array => [self::page([self::order('1', '2026-12-23T11:10:00Z')])]);
    }

    #[Test]
    public function where_no_company_turned_it_on_nothing_is_asked_and_the_command_only_beats(): void
    {
        [, $stream] = $this->readFrom($this->ours, as: ['next_at' => now()->subHour()]);
        $waits = app(RunDesk::class)->ask($stream, Taking::INCREMENTAL);
        foreach ([$this->ours, $this->ownBooks, $this->theirs] as $company) $this->turn($company, false);

        $this->artisan('hub:connect')->expectsOutputToContain('لا شركةَ مفعَّلة')->assertSuccessful();

        self::assertSame([], $this->wanted);
        self::assertSame([ConnectRun::QUEUED, 1], [$this->now($waits)->state, ConnectRun::query()->count()], 'لا يُطلب شيءٌ ولا يُمسّ ما كان ينتظر');
        self::assertSame('لا شركةَ مفعَّلة', setting('heartbeat.connect.meta')['note']);
        self::assertSame(Beats::HEALTHY, Beats::scheduler()['data']['jobs']['connect']['status']);
    }

    #[Test]
    public function every_minute_what_is_due_is_asked_and_read(): void
    {
        [, $stream] = $this->readFrom($this->ours, as: ['next_at' => now()->subMinute()]);
        $this->artisan('hub:connect')->assertSuccessful();

        self::assertSame(ConnectRun::WHOLE, ConnectRun::query()->sole()->state);
        self::assertSame(1, $this->orders($this->ours->id));
        self::assertSame('2026-12-23T12:00:00Z', $this->now($stream)->mark_at?->toIso8601ZuluString());
        self::assertSame(['ok', null], [setting('heartbeat.connect.meta')['result'], setting('heartbeat.connect.meta')['note']]);

        $jobs = array_values(array_filter(app(Schedule::class)->events(), static fn ($one): bool => str_contains((string) $one->command, 'hub:connect')));
        self::assertCount(1, $jobs);
        self::assertSame(['* * * * *', true], [$jobs[0]->expression, $jobs[0]->withoutOverlapping]);
    }

    /** انكسر شيءٌ عندنا في واحدة: يُقال، والبقيّةُ تُقرأ */
    #[Test]
    public function what_breaks_in_one_reading_is_told_and_the_others_are_read(): void
    {
        [$broken] = $this->readFrom($this->ours, as: ['next_at' => now()->subMinute()]);
        $this->readFrom($this->ownBooks, as: ['next_at' => now()->subMinute()]);
        $this->theProviderGives(static fn (Wanted $wanted, ConnectSource $source): array => $source->is($broken) ? throw new \RuntimeException('انكسر') : [self::page([self::order('1', '2026-12-23T11:10:00Z')])]);

        $this->artisan('hub:connect')->assertFailed();

        self::assertSame([0, 1], [$this->orders($this->ours->id), $this->orders($this->ownBooks->id)]);
        $run = ConnectRun::query()->where('connect_source_id', $broken->id)->sole();
        self::assertSame([ConnectRun::QUEUED, 'the_worker_stopped', 1], [$run->state, $run->why, $run->tries]);
        self::assertSame('fail', setting('heartbeat.connect.meta')['result']);
        self::assertStringNotContainsString('انكسر شيء', (string) $run->detail);
    }

    /** الوقتُ يُحسب قبل كلِّ شريحة: ما بقي تحمله الدقيقةُ التالية من مؤشّره */
    #[Test]
    public function a_minute_that_is_over_begins_no_further_slice(): void
    {
        foreach (range(1, 3) as $nth) $this->readFrom($this->ours, as: ['next_at' => now()->subMinute()], key: "store-{$nth}");
        $this->theProviderGives(static function (): Generator {
            usleep(600_000);
            yield self::page([]);
        });
        self::assertSame(1, app(Shift::class)->work(0.5)['slices']);
        self::assertSame(2, ConnectRun::query()->where('state', ConnectRun::QUEUED)->count());
        self::assertLessThan(50, Shift::SECONDS + 10, 'والشريحةُ الأخيرةُ تنتهي قبل الدقيقة التالية');
    }

    /** أُطفئت القدرةُ بين الفحص والإدخال: لا تدخل الصفحة، وتقف القراءةُ حيث هي ويُقال لماذا */
    #[Test]
    public function what_the_door_of_facts_refuses_because_it_is_shut_is_not_swallowed(): void
    {
        [$source, $stream] = $this->readFrom($this->ours);
        $run = app(RunDesk::class)->ask($stream, Taking::INCREMENTAL);
        $isShut = true;
        $this->app->instance(SaysWhetherToRead::class, new class implements SaysWhetherToRead
        {
            public function whyNot(string $company): ?string
            {
                return null;
            }
        });
        $this->beforeTheDoor(function () use (&$isShut): void {
            $this->turn($this->ours, ! $isShut);
        });
        $this->theProviderGives(static function (Wanted $wanted): Generator {
            if ($wanted->cursor === null) yield self::page([self::order('1', '2026-12-23T11:10:00Z')], false, ['at' => 'b']);
            yield self::page([self::order('2', '2026-12-23T11:20:00Z')]);
        });
        self::assertNull($this->slice($run));
        $run = $this->now($run);
        self::assertSame([ConnectRun::STOPPED, MayRead::OFF, 0, 0, null], [$run->state, $run->why, $run->pages, $run->rows_refused, $run->cursor]);
        self::assertSame([0, 0], [$this->orders($this->ours->id), DB::table('connect_refused')->count()], 'ليس صفّاً رُدّ ولا عيباً في الموصل');
        self::assertNull(ConnectAccount::query()->findOrFail($source->connect_account_id)->failing_since);

        $isShut = false;
        self::assertSame(1, $this->minute()['gone_on']);
        self::assertSame([ConnectRun::WHOLE, 2], [$this->carry($run)->state, $this->orders($this->ours->id)], 'وتمضي بلا أن يضيع شيء');
    }

    /** أُعيد المصدرُ والصفحةُ في الطريق: لا شيءَ لها يدخل، وتنتهي القراءةُ في الدقيقة التالية */
    #[Test]
    public function a_source_taken_back_while_its_page_is_on_its_way_brings_nothing_in(): void
    {
        [$source, $stream] = $this->readFrom($this->ours);
        $run = app(RunDesk::class)->ask($stream, Taking::INCREMENTAL);
        $takenBack = static fn (): int => ConnectSource::query()->whereKey($source->id)->update(['state' => ConnectSource::ENDED, 'live_key' => null, 'ended_at' => now()]);
        $this->beforeTheDoor(static function () use ($takenBack): void {
            $takenBack();
        });
        self::assertNull($this->slice($run));
        self::assertSame([ConnectRun::STOPPED, 'source_of_no_company', 0], [$this->now($run)->state, $this->now($run)->why, $this->orders($this->ours->id)]);
        // ما أعاده شخصٌ أُودع خارج معاملة الصفحة
        $takenBack();
        $this->minute();
        self::assertSame([ConnectRun::FAILED, 'source_of_no_company'], [$this->now($run)->state, $this->now($run)->why]);
    }

    /** لا تُحمل قراءةُ شركةٍ لأنّ أخرى مفعَّلة، ولا يُطلب لها شيء */
    #[Test]
    public function a_company_that_did_not_turn_it_on_is_not_touched_while_another_is_read(): void
    {
        [, $ours] = $this->readFrom($this->ours, as: ['next_at' => now()->subMinute()]);
        [, $theirs] = $this->readFrom($this->ownBooks, as: ['next_at' => now()->subMinute(), 'mark_at' => now()->subDays(3)]);
        $waits = app(RunDesk::class)->ask($theirs, Taking::INCREMENTAL);
        $halted = app(RunDesk::class)->ask($this->streamOf(ConnectSource::query()->findOrFail($theirs->connect_source_id), 'returns'), Taking::INCREMENTAL);
        ConnectRun::query()->whereKey($halted->id)->update(['state' => ConnectRun::STOPPED, 'why' => MayRead::OFF]);
        $this->turn($this->ownBooks, false);
        $before = [$this->now($theirs)->getAttributes(), $this->now($halted)->getAttributes()];
        $this->travel(1)->minutes();
        $did = app(Shift::class)->work(5);

        self::assertSame([2, 1, 1], [$did['companies'], $did['asked'], $did['slices']]);
        self::assertSame([ConnectRun::QUEUED, ConnectRun::STOPPED], [$this->now($waits)->state, $this->now($halted)->state]);
        self::assertSame($before, [$this->now($theirs)->getAttributes(), $this->now($halted)->getAttributes()], 'لا إيقاعُه تقدّم ولا قيل إنّه تأخّر');
        self::assertSame([1, 0], [$this->orders($this->ours->id), $this->orders($this->ownBooks->id)]);
        self::assertNotNull($this->now($ours)->whole_at);
    }

    /** إلى أين بلغ مصدرٌ لا يُقال إلا لشركته، وما أُسند من حسابٍ إلى أخرى لا يُقال لمن يملكه */
    #[Test]
    public function how_far_a_source_goes_and_how_an_account_is_are_told_of_ones_own_company_only(): void
    {
        [$account, $source] = $this->connected($this->shape('shape_shop'), $this->ours, to: $this->ownBooks);
        $this->carry(app(RunDesk::class)->ask($this->streamOf($source), Taking::INCREMENTAL));
        $of = fn ($company): Covered => app(TellsHowFarASourceGoes::class)->of((string) $company->id, [(string) $source->id], 'orders')[(string) $source->id];

        self::assertSame(Covered::WHOLE, $of($this->ownBooks)->state);
        foreach ([$this->ours, $this->theirs] as $another) {
            self::assertSame([Covered::NOT_READ, null, null, []], [$of($another)->state, $of($another)->from, $of($another)->to, $of($another)->holes]);
        }

        // من يملك الحسابَ ولا يرى الشركةَ الأخرى: يعلم أنّ مصدراً هناك، لا كم ولا كيف
        $told = $this->healthOf($account, $this->ours);
        self::assertSame([AccountState::UNKNOWN, 'not_here', 0, null, []], [$told->state, $told->why, $told->evidence['streams'], $told->evidence['whole_at'], $told->covered]);
        self::assertTrue($told->evidence['is_elsewhere']);
        // ومن أُسند إليه لا يُقال له متى ينتهي حقُّ الحساب
        DB::table('connect_secrets')->where('connect_account_id', $account->id)->update(['ends_at' => now()->addDay()]);
        self::assertNull($this->healthOf($account, $this->ownBooks)->evidence['right_ends_at']);
        self::assertNotNull($this->healthOf($account, $this->ours)->evidence['right_ends_at']);
    }

    /** «نعم» لمخزنٍ قيلت والشركةُ موقوفة: لا تضيع، ويمضي ما ينتظرها حين يُرفع الإيقاف */
    #[Test]
    public function a_yes_to_a_storage_that_was_said_while_everything_was_stopped_is_not_lost(): void
    {
        [$source, $stream] = $this->readFrom($this->ours);
        $run = app(RunDesk::class)->ask($stream, Taking::INCREMENTAL);
        ConnectRun::query()->whereKey($run->id)->update(['state' => ConnectRun::STOPPED, 'why' => 'storage_not_approved']);
        $its = ConnectStorage::query()->create(['company_id' => $this->ours->id, 'connect_account_id' => $source->connect_account_id, 'host' => 'bucket-1.shape-cloud.example', 'state' => ConnectStorage::ASKED, 'seen_at' => now()]);
        $stop = app(Stops::class)->stop((string) $this->ours->id, null, 'يُنقل', null, $this->insider);
        $this->travel(5)->minutes();
        app(StorageDesk::class)->decide(ConnectAccount::query()->findOrFail($source->connect_account_id), $its->id, true, $its->host, $this->owner);
        $this->travel(1)->minutes();
        self::assertSame(0, $this->minute()['gone_on']);

        app(Stops::class)->lift($stop, null, $this->insider);
        $this->travel(1)->minutes();
        self::assertSame(1, $this->minute()['gone_on']);
        self::assertSame(ConnectRun::WHOLE, $this->carry($run)->state);
    }

    /** قبل أن يُسأل بابُ الحقائق عن أوّل صفحة، وفي معاملتها @param  Closure(): void  $does */
    private function beforeTheDoor(Closure $does): void
    {
        $this->app->instance(TakesFactsIn::class, new class($this->app->make(TakesFactsIn::class), $does) implements TakesFactsIn
        {
            public function __construct(private readonly TakesFactsIn $door, private readonly Closure $does) {}

            public function take(SourceScope $source, string $dataset, iterable $rows, Taking $how): Taken
            {
                ($this->does)();

                return $this->door->take($source, $dataset, $rows, $how);
            }

            public function missing(SourceScope $source, string $dataset, Span $span, array $there, Taking $how, ?CarbonImmutable $began = null): Taken
            {
                return $this->door->missing($source, $dataset, $span, $there, $how, $began);
            }

            public function bringBack(SourceScope $source, string $dataset, array $states, Taking $how): Taken
            {
                return $this->door->bringBack($source, $dataset, $states, $how);
            }
        });
    }

    private function orders(string $company): int
    {
        return DB::table('fabric_orders')->where('company_id', $company)->count();
    }
}
