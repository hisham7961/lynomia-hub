<?php

namespace App\Support\Connect\Runs;

use App\Casts\Moment;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectRunKeys;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Contracts\Page;
use App\Support\Connect\Contracts\ReadsASource;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\Wanted;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Manifest\Reads;
use App\Support\Connect\Way\Pace;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\Intake\Intake;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * **يحمل قراءةً، شريحةً شريحة.**
 *
 * من يحملها يحمل إيجاراً تمدّه كلُّ صفحة. والصفحةُ، وإلى أين بلغت، وما عُدّ منها معاملةٌ واحدةٌ أوّلُها سؤال: أما زال
 * الإيجارُ لي؟ فمن قُتل في منتصفها لا يترك شيئاً نصفَ مكتوب، ومن ظُنّ ميتاً وعاد لا يكتب شيئاً، وصفحةٌ يُعاد طلبُها تُعرف
 * بأنّها هي.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/{Runner,InLine}.php
 */
final readonly class Runner
{
    /** بعد كذا ثانيةً أو صفحةً يعود إلى الصفّ ما لم ينتهِ، ويأخذ غيرُه دورَه */
    public const SLICE_SECONDS = 15;

    public const SLICE_PAGES = 40;

    /** من لم يُسمع عنه هذه المدّةَ يأخذها غيرُه من حيث وقفت. أطولُ من أطول جواب (`Line::SECONDS_TO_FETCH`) */
    public const LEASE_SECONDS = 240;

    /** كم مرّةً يُسأل مزوّدٌ متعطّلٌ قبل أن تنتهي القراءةُ كما هي، وكلُّ مرّةٍ بعد انتظارٍ أطول */
    public const TRIES = 8;

    public const PAUSE_SECONDS = 60;

    public const LONGEST_PAUSE_SECONDS = 3_600;

    /** ما لا يقال له إلا «انتظر» لا ينتظر أطولَ من هذا */
    public const WAIT_HOURS = 36;

    /** ما مضى لا يأخذ من حصّة اليوم أكثرَ من هذا بالمئة، فلا ينتظره ما استجدّ */
    private const PAST_OF_A_DAY = 60;

    /** كم مرّةً يُسأل من المكان نفسِه عمّا ليس جواباً */
    private const STUMBLES = 4;

    /** رفضٌ منّا لا ينفع معه انتظارٌ ولا قرار */
    private const NEVER_ASKED = ['before_its_history', 'nothing_to_ask', 'no_numbers_yet', 'question_not_named', 'dataset_not_named', 'manifest_gone', 'storage_unfit', 'storage_not_named'];

    /** بابُ الحقائق مغلقٌ لا الصفّ: تقف القراءةُ حيث هي ويُقال لماذا، ولا يُعدّ عيباً في موصلها */
    private const SHUT = ['not_open' => MayRead::OFF, 'source_not_given' => 'source_of_no_company'];

    /** أقدمُ ممّا تحفظه الشركة: قرارُها، فلا ينتظر أحداً لينظر فيه */
    private const PAST_KEEPING = 'past_keeping';

    public function __construct(
        private ReadsASource $reader,
        private TakesFactsIn $facts,
        private Manifests $manifests,
        private Its $its,
        private Gone $gone,
        private Refusals $refusals,
        private Ending $ending,
        private EndOfARight $rights,
    ) {}

    /**
     * شريحةٌ واحدة.
     *
     * @param  ?string  $lease  يسمّيه من يحملها، ليعيدها به إن انقطع عملُه ({@see self::brokeOff()})
     * @return ?int بعد كم ثانيةٍ تستمرّ، أو null حيث لا يلزم أن يعود إليها أحد
     */
    public function take(string $run, ?string $lease = null, int $pages = self::SLICE_PAGES, float $seconds = self::SLICE_SECONDS): ?int
    {
        $run = ConnectRun::query()->find($run);
        if ($run === null || ! in_array($run->state, [ConnectRun::QUEUED, ConnectRun::RUNNING], true)) return null;

        $source = ConnectSource::query()->findOrFail($run->connect_source_id);
        $account = $this->its->account($source);
        $claimed = $this->claim($run, $source, $account, $lease ?? (string) Str::uuid());
        if (! $claimed instanceof ConnectRun) return $claimed;

        try {
            return $this->carry($claimed, $source, $account, $pages, $seconds);
        } catch (LeaseLost) {
            return null;
        } catch (Refused $refused) {
            return $this->wentWrong($claimed, $account, $refused);
        }
    }

    /** انكسر شيءٌ عندنا ومن يحمل هذا الإيجارَ لم يعد يعمل. تُحمل من حيث كانت بضعَ مرّات */
    public function brokeOff(string $run, string $lease): ?int
    {
        $run = ConnectRun::query()->find($run);

        return $run === null ? null : DB::transaction(function () use ($run, $lease): ?int {
            $now = ConnectRun::locked($run);

            return $now->state !== ConnectRun::RUNNING || $now->lease !== $lease ? null : $this->tryAgain($now, 'the_worker_stopped', null, null, isCounted: true);
        }, 3);
    }

    /** @return ConnectRun|int|null القراءةُ بإيجارها، أو متى يُعاد إليها */
    private function claim(ConnectRun $run, ConnectSource $source, ConnectAccount $account, string $lease): ConnectRun|int|null
    {
        return DB::transaction(function () use ($run, $source, $account, $lease): ConnectRun|int|null {
            $now = ConnectRun::locked($run);
            $moment = CarbonImmutable::now();
            $wasCutOff = $now->state === ConnectRun::RUNNING;
            if ($wasCutOff ? $now->lease_until?->isFuture() === true : $now->state !== ConnectRun::QUEUED) return null;
            if ($now->due_at?->greaterThan($moment) === true) return (int) ceil(abs($moment->diffInSeconds($now->due_at)));

            // ما دامت في صفّنا لم يُسأل أحد، فليس هذا سكوتاً من المزوّد
            $since = $wasCutOff ? $now->lease_until : $now->due_at;
            $stood = $since === null ? 0 : max(0, $moment->getTimestamp() - $since->getTimestamp());

            $why = $this->its->whyNot($source, $account);
            if ($why !== null) {
                self::halt($now, $why);

                return null;
            }

            $waits = self::leavesTheWay($now) ?? $this->quotaOfThePast($now, $account);
            if ($waits !== null) {
                $now->fill(['state' => ConnectRun::QUEUED, 'lease' => null, 'lease_until' => null, 'due_at' => $moment->addSeconds($waits), 'beat_at' => $now->beat_at?->addSeconds($stood + $waits)])->save();

                return $waits;
            }

            if ($wasCutOff && $now->tries >= self::TRIES) {
                $this->ending->over($now, 'the_worker_stopped');

                return null;
            }

            $now->fill([
                'state' => ConnectRun::RUNNING, 'why' => null, 'detail' => null, 'lease' => $lease, 'lease_until' => $moment->addSeconds(self::LEASE_SECONDS),
                'began_at' => $now->began_at ?? $moment, 'beat_at' => $now->beat_at?->addSeconds($stood) ?? $moment, 'slices' => $now->slices + 1, 'tries' => $now->tries + ($wasCutOff ? 1 : 0), 'manifest_version' => $account->manifest_version,
            ])->save();
            ConnectStream::query()->whereKey($now->connect_stream_id)->update(['asked_at' => now()]);

            return $now;
        }, 3);
    }

    /** حسابٌ واحدٌ تسأله قراءةٌ واحدةٌ في كلِّ مرّة، وما استجدّ منه قبل ما مضى */
    private static function leavesTheWay(ConnectRun $run): ?int
    {
        $of = static fn () => ConnectRun::query()->where('connect_account_id', $run->connect_account_id)->whereKeyNot($run->id);

        return match (true) {
            $of()->where('state', ConnectRun::RUNNING)->where('lease_until', '>', now())->exists() => random_int(10, 20),
            $run->lane === ConnectRun::PAST && $of()->where('state', ConnectRun::QUEUED)->where('lane', ConnectRun::NEWS)->where('due_at', '<=', now())->exists() => random_int(5, 15),
            default => null,
        };
    }

    /** ما مضى يأخذ جزءاً ممّا يسمح به المزوّدُ في اليوم، ثم ينتظر الغد */
    private function quotaOfThePast(ConnectRun $run, ConnectAccount $account): ?int
    {
        if ($run->lane !== ConnectRun::PAST) return null;

        try {
            $aDay = $this->manifests->of($account)->limits['a_day'] ?? null;
        } catch (Refused) {
            // يقوله من يحملها، بسببه
            return null;
        }

        return $aDay === null || Pace::usedToday((string) $account->id) * 100 < (int) $aDay * self::PAST_OF_A_DAY
            ? null : now('UTC')->endOfDay()->getTimestamp() - now()->getTimestamp() + random_int(1, 600);
    }

    /** @return ?int بعد كم ثانيةٍ تستمرّ */
    private function carry(ConnectRun $run, ConnectSource $source, ConnectAccount $account, int $most, float $seconds): ?int
    {
        $dataset = (string) $run->stream?->dataset;
        $reads = $this->its->reads($account, $dataset);
        $since = hrtime(true);
        $isOver = static fn (int $pages): bool => $pages >= $most || (hrtime(true) - $since) / 1e9 >= $seconds;

        if ($run->mode === Taking::REPLAY) {
            [$run, $isDone] = $this->oneByOne($run, $source, $account, $reads, $isOver);

            return $isDone ? $this->finish($run, $source, $account, $reads, $since) : $this->pause($run, $since);
        }

        if ($run->read_at === null) {
            $pages = 0;
            foreach ($this->reader->pages($source, $dataset, $this->wanted($run, $reads, $source)->countedAs(self::countsAs($run))) as $page) {
                $run = $this->takeIn($run, $source, $account, $reads, $page);
                $pages++;
                // حيث يُعرف من أين تُكمَل وحدَه: جزءٌ من صفحةٍ يُعاد طلبُه مع كلِّها
                if (! $page->isLast && $page->cursor !== null && $isOver($pages)) return $this->pause($run, $since);
            }
            if ($run->read_at === null) throw new Refused(Refused::NOT_AN_ANSWER, 'ended_without_an_end');
        }

        return $this->finish($run, $source, $account, $reads, $since);
    }

    /**
     * صفوفٌ رُدّت يُعاد طلبُها، كلٌّ برقمه. ما كان خطأً فيها لم يُحفظ، فعلى المصدر أن يقولها ثانية.
     *
     * @param  Closure(int): bool  $isOver
     * @return array{0: ConnectRun, 1: bool}
     */
    private function oneByOne(ConnectRun $run, ConnectSource $source, ConnectAccount $account, Reads $reads, Closure $isOver): array
    {
        $pages = 0;

        while (($keys = array_values((array) ($run->cursor['keys'] ?? []))) !== [] && $run->read_at === null) {
            [$key, $rest] = [(string) $keys[0], array_slice($keys, 1)];
            $page = new Page([], [], null, true);

            try {
                foreach ($this->reader->pages($source, $reads->dataset, new Wanted($run->mode, key: $key)) as $page) break;
            } catch (Refused $refused) {
                // واحدٌ لم يعد عند المزوّد ليس سبباً لترك البقيّة
                if ($refused->why !== Refused::GONE) throw $refused;
                $page = new Page([], [], null, true, notThere: 1);
            }

            // ما عاد برقمٍ غيرِ المطلوب ليس هو الذي رُدّ
            $its = array_values(array_filter($page->rows, static fn (Row $row): bool => Intake::keyOf($row->key) === $key));
            $others = array_fill(0, count($page->rows) - count($its), ['key' => null, 'why' => 'another_number', 'field' => 'key', 'given' => null]);
            $run = $this->takeIn($run, $source, $account, $reads, new Page($its, [...$page->refused, ...$others], ['keys' => $rest], $rest === [], null, $page->unknownWords, $page->missing, notThere: $page->notThere));

            if ($rest !== [] && $isOver(++$pages)) return [$run, false];
        }

        return [$run, true];
    }

    /** صفحاتُها كلُّها صورةٌ واحدةٌ للحظة التي بدأت فيها. وما بقي واقفاً طويلاً بينها يتحدّث عن الآن */
    private static function countsAs(ConnectRun $run): CarbonImmutable
    {
        $now = CarbonImmutable::now();

        return $run->began_at !== null && $run->began_at->greaterThan($now->subHours(self::WAIT_HOURS)) ? $run->began_at : $now;
    }

    private function wanted(ConnectRun $run, Reads $reads, ConnectSource $source): Wanted
    {
        if ($run->cursor !== null) return new Wanted($run->mode, since: $run->since_at, cursor: $run->cursor);
        if (! Rhythm::goesByTime($reads)) return new Wanted($run->mode, cursor: $run->mode === Taking::INCREMENTAL ? $run->cursor_before : null);

        $oldest = Rhythm::oldest($reads, $source);
        $since = $run->since_at;

        if ($run->from_day !== null && $run->to_day !== null) {
            // ما تغيّر منذ يومٍ يُسأل عنه حتى الآن حين يُقارَن: ما تغيّر بعدها ثانيةً يُقال هناك ولا يُقال في غيره
            if ($run->mode === Taking::BACKFILL || ($reads->by['kind'] ?? null) === 'day') return new Wanted($run->mode, days: new Span($run->from_day, $run->to_day));
            $since = Rhythm::day($run->from_day, Rhythm::zone($reads, $source));
        } elseif ($run->mode === Taking::FULL && $run->stream !== null) {
            $since = Rhythm::wantedFrom($run->stream, $reads, $source);
        }

        // لم يُقرأ أطولَ ممّا يذكره المزوّد: ما بينهما فراغٌ يُقال
        if ($since !== null && $since->lessThan($oldest)) $since = $oldest;
        if ($run->from_day === null && $since !== null && ($run->since_at === null || ! $run->since_at->equalTo($since))) $run->fill(['since_at' => $since])->save();

        return new Wanted($run->mode, since: $since);
    }

    /** الصفحةُ، وإلى أين بلغت، وما رُدّ، وما عُدّ: معاملةٌ واحدة، وما دام الإيجارُ قائماً */
    private function takeIn(ConnectRun $run, ConnectSource $source, ConnectAccount $account, Reads $reads, Page $page): ConnectRun
    {
        $this->unlessHalted($source);

        return DB::transaction(function () use ($run, $source, $account, $reads, $page): ConnectRun {
            $now = self::held($run);
            $moment = CarbonImmutable::now();
            $now->fill(['lease_until' => $moment->addSeconds(self::LEASE_SECONDS)]);

            // «لم يجهز بعد» ليس صفحة: وإلا انتُظر بلا نهايةٍ ما لا يجهز أبداً
            if ($page->isWaiting) {
                $now->fill(['cursor' => $page->cursor])->save();

                return $now;
            }

            $taken = $this->facts->take(SourceScope::of($source), $reads->dataset, $page->rows, new Taking(isset($page->cursor['keys']) ? Taking::BACKFILL : $now->mode, $account->provider, (int) $account->manifest_version, (string) $now->id));
            foreach ($taken->refused as $one) if (isset(self::SHUT[$one['why']])) throw new Refused(Refused::NOT_ASKED, self::SHUT[$one['why']]);

            // لا يُكتب إلا ما يصلح رقماً لشيء: عنوانُ شخصٍ أو هاتفُه ليس كذلك
            $refused = array_map(static fn (array $one): array => ['key' => $one['key'] === null ? null : Intake::keyOf($one['key'])] + $one, [...$page->refused, ...$taken->refused]);
            $down = array_values(array_unique(array_filter(array_column($refused, 'key'), is_string(...))));
            $keys = array_values(array_unique(array_filter(array_map(static fn (Row $row): ?string => Intake::keyOf($row->key), $page->rows), is_string(...))));
            $aside = array_values(array_filter($refused, static fn (array $one): bool => $one['why'] !== self::PAST_KEEPING));
            $this->refusals->keep($now, $reads->dataset, $aside);
            $this->refusals->cameIn($now, $reads->dataset, array_values(array_diff($keys, $down)));

            if (Gone::isAsked($now, $reads) && ($keys !== [] || $down !== [])) {
                ConnectRunKeys::query()->create(['company_id' => $now->company_id, 'connect_run_id' => $now->id, 'keys' => array_values(array_unique([...$keys, ...$down]))]);
            }

            $now->fill([
                'cursor' => $page->isLast ? $page->cursor : ($page->cursor ?? $now->cursor), 'read_at' => $page->isLast ? $moment : null, 'pages' => $now->pages + 1,
                'rows_seen' => $now->rows_seen + $taken->seen + count($page->refused), 'rows_fresh' => $now->rows_fresh + $taken->fresh, 'rows_changed' => $now->rows_changed + $taken->changed,
                'rows_same' => $now->rows_same + $taken->same, 'rows_older' => $now->rows_older + $taken->older, 'rows_gone' => $now->rows_gone + $taken->gone, 'rows_refused' => $now->rows_refused + count($aside),
                'told_total' => $page->toldTotal ?? $now->told_total, 'told' => self::told((array) $now->told, $page, $refused), 'tries' => 0, 'beat_at' => $moment,
            ])->save();

            $last = max([null, ...array_map(static fn (Row $row): ?CarbonImmutable => $row->seenAt, $page->rows)]);
            if ($last !== null && $last->lessThanOrEqualTo($moment->addDay()) && $now->mode !== Taking::REPLAY) {
                ConnectStream::query()->whereKey($now->connect_stream_id)->where(static fn ($either) => $either->whereNull('told_at')->orWhere('told_at', '<', Moment::of($last)))->update(['told_at' => Moment::of($last)]);
            }

            return $now;
        }, 3);
    }

    /** أُوقفت والصفحةُ في الطريق: لا تُدخل، ويُعاد طلبُها حين تستمرّ */
    private function unlessHalted(ConnectSource $source): void
    {
        $why = $this->its->whyNot($source->refresh(), $this->its->account($source));
        if ($why !== null) throw new Refused(Refused::NOT_ASKED, $why);
    }

    /** أما زال الإيجارُ لي؟ أوّلُ ما في كلِّ معاملة */
    private static function held(ConnectRun $run): ConnectRun
    {
        $now = ConnectRun::locked($run);

        return $now->lease === $run->lease && $now->state === ConnectRun::RUNNING ? $now : throw new LeaseLost;
    }

    private function finish(ConnectRun $run, ConnectSource $source, ConnectAccount $account, Reads $reads, int $since): null
    {
        $this->unlessHalted($source);

        DB::transaction(function () use ($run, $source, $account, $reads, $since): void {
            $now = self::held($run);
            [$gone, $doubt] = $this->gone->of($now, $reads, $source, $account);
            $now->fill(['rows_gone' => $now->rows_gone + $gone->gone, 'seconds' => $now->seconds + self::secondsSince($since)]);
            $doubt ??= ($reads->by['kind'] ?? null) === 'numbers' && ($now->told['not_there'] ?? 0) > 0 ? 'numbers_not_there' : null;
            $this->ending->whole($now, $reads, $source, $doubt);
        }, 3);

        return null;
    }

    /** إلى الصفّ من جديد، ليأخذ غيرُها دورَه */
    private function pause(ConnectRun $run, int $since): int
    {
        DB::transaction(static function () use ($run, $since): void {
            $now = self::held($run);
            $now->fill(['state' => ConnectRun::QUEUED, 'lease' => null, 'lease_until' => null, 'due_at' => now(), 'seconds' => $now->seconds + self::secondsSince($since)])->save();
        }, 3);

        return 0;
    }

    private static function secondsSince(int $since): int
    {
        return (int) ceil((hrtime(true) - $since) / 1e9);
    }

    private function wentWrong(ConnectRun $run, ConnectAccount $account, Refused $refused): ?int
    {
        // حسابٌ انتهى حقُّه يقف كلُّه، مرّةً، قبل أن تترك القراءةُ مكانَها
        $refused = $this->rights->heard($account, $refused);

        return DB::transaction(function () use ($run, $refused): ?int {
            $now = ConnectRun::locked($run);
            if ($now->lease !== $run->lease || $now->state !== ConnectRun::RUNNING) return null;

            // أن يُقال له «انتظر» ليس عيباً من أحد. والمتعطّلُ يُسأل كذا مرّةً لا أكثر
            if ($refused->mayPass()) return $this->tryAgain($now, $refused->why, $refused->detail, $refused->againAfter, isCounted: $refused->why === Refused::THEIR_FAULT && $refused->detail !== 'resting');
            if (Refused::mayBeAStumble($refused->why, $refused->detail)) return $this->tryAgain($now, $refused->why, $refused->detail, null, isCounted: true, most: self::STUMBLES);

            if ($refused->why === Refused::AUTHORITY_ENDED || ($refused->why === Refused::NOT_ASKED && ! in_array($refused->detail, self::NEVER_ASKED, true))) {
                self::halt($now, $refused->why === Refused::AUTHORITY_ENDED ? 'state_'.ConnectAccount::NEEDS_AUTHORITY : Refusals::code((string) $refused->detail));

                return null;
            }

            $this->ending->over($now, $refused->why, $refused->detail);

            return null;
        }, 3);
    }

    /** تنتظر، أطولَ في كلِّ مرّة، ولا بقدر ما ينتظر من بدأ معها. والصفُّ مقفل */
    private function tryAgain(ConnectRun $run, string $why, ?string $detail, ?int $after, bool $isCounted, int $most = self::TRIES): ?int
    {
        $tries = $run->tries + ($isCounted ? 1 : 0);
        $heard = $run->beat_at ?? $run->began_at ?? now();
        $silent = max(0, now()->getTimestamp() - $heard->getTimestamp());

        if ($tries >= $most || $silent >= 3_600 * self::WAIT_HOURS) {
            $this->ending->over($run, $why, $detail);

            return null;
        }

        $pause = min(self::LONGEST_PAUSE_SECONDS, self::PAUSE_SECONDS * 2 ** max(0, $tries - 1));
        // من قيل له «انتظر» مرّةً بعد مرّةٍ يُسأل أندرَ كلّما طال ألّا يأتي شيء
        $wait = max($after ?? 0, $isCounted || $after === null ? $pause : 0, min(self::LONGEST_PAUSE_SECONDS, intdiv($silent, 10)));
        $wait += random_int(0, max(1, min(300, intdiv($wait, 4))));
        $run->fill(['state' => ConnectRun::QUEUED, 'why' => $why, 'detail' => $detail === null ? null : Refusals::code($detail), 'tries' => $tries, 'due_at' => now()->addSeconds($wait), 'lease' => null, 'lease_until' => null])->save();

        return $wait;
    }

    /** تحفظ مكانَها وما جاء منها. ومن أزال ما وقف في طريقها يقرّر أن تستمرّ */
    private static function halt(ConnectRun $run, string $why): void
    {
        $run->fill(['state' => ConnectRun::STOPPED, 'why' => $why, 'detail' => null, 'lease' => null, 'lease_until' => null])->save();
    }

    /**
     * ما قاله المصدرُ ولم يصفه أحد، وما لم يقله: كلماتٌ وأسماءُ حقولٍ وأعداد.
     *
     * @param  array<string, mixed>  $told
     * @param  list<array{key: ?string, why: string, field: ?string}>  $refused
     * @return array<string, mixed>
     */
    private static function told(array $told, Page $page, array $refused): array
    {
        foreach ($page->unknownWords as $word => $times) {
            $word = preg_match('/^[\pL\pN_:. -]{1,80}$/uD', (string) $word) === 1 ? (string) $word : 'other';
            if (isset($told['words'][$word]) || count($told['words'] ?? []) < 50) $told['words'][$word] = ($told['words'][$word] ?? 0) + $times;
        }

        // لا ينقص حقلٌ إلا حيث لم تحمله صفحة
        if ($page->rows !== []) $told['missing'] = array_values(isset($told['missing']) ? array_intersect($told['missing'], $page->missing) : $page->missing);

        $withoutANumber = $past = 0;
        foreach ($refused as $one) {
            if ($one['why'] === self::PAST_KEEPING) $past++;
            elseif ($one['key'] === null) $withoutANumber++;
        }
        foreach (['not_there' => $page->notThere, 'no_number' => $withoutANumber, self::PAST_KEEPING => $past] as $what => $many) if ($many > 0) $told[$what] = ($told[$what] ?? 0) + $many;

        return $told;
    }
}
