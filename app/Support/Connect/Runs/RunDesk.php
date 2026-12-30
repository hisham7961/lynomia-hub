<?php

namespace App\Support\Connect\Runs;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\User;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Manifest\Made;
use App\Support\Connect\Manifest\Reads;
use App\Support\Connect\Reading\Making;
use App\Support\Connect\Said;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\Datasets\Words;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * **تُطلب قراءةٌ، وتُوقَف، وتستمرّ.** لكلِّ نوعٍ قراءةٌ واحدةٌ للجديد وأخرى لما مضى: المطلوبةُ مرّتين هي نفسُها. ولا يُحمل
 * منها شيءٌ هنا: يأخذها `hub:connect` في الدقيقة القادمة.
 *
 * ومن يناديه يسأل {@see Keepers} أوّلاً: لا يفحص هنا حقَّ الشخص.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/RunDesk.php
 */
final readonly class RunDesk
{
    public const AUDIT = 'طلب قراءة مصدر';

    public const AUDIT_HALTED = 'إيقاف قراءة مصدر';

    public const AUDIT_WENT_ON = 'استئناف قراءة مصدر';

    /** ما أوقفه شخصٌ لا يمضي إلا بشخص */
    public const BY_A_PERSON = 'by_a_person';

    private const MODES = [Taking::FULL, Taking::INCREMENTAL, Taking::BACKFILL, Taking::RECONCILE];

    /** ما انقطع لهذا يستمرّ من مكانه: لم يكن العيبُ في السؤال */
    private const MAY_PASS = [Refused::TOO_FAST, Refused::THEIR_FAULT, Refused::RIGHT_REPLACED, 'the_worker_stopped'];

    public function __construct(private Its $its, private Ending $ending) {}

    /**
     * @param  ?User  $by  null = الساعة
     * @param  bool  $isBelieved  نظر الشخصُ وقال: ما يغيب غاب حقّاً
     *
     * @throws RunRefused
     */
    public function ask(ConnectStream $stream, string $mode, ?Span $days = null, ?User $by = null, bool $isBelieved = false): ConnectRun
    {
        if (! in_array($mode, self::MODES, true)) throw new RunRefused('unknown_mode');

        return $this->begin($stream, $mode, $days, $by, $isBelieved, null);
    }

    /**
     * صفوفٌ رُدّت، يُعاد طلبُها بأرقامها.
     *
     * @param  non-empty-list<string>  $keys
     *
     * @throws RunRefused
     */
    public function askForThese(ConnectStream $stream, array $keys, User $by): ConnectRun
    {
        return $this->begin($stream, Taking::REPLAY, null, $by, false, $keys);
    }

    /** @param  ?non-empty-list<string>  $keys */
    private function begin(ConnectStream $stream, string $mode, ?Span $days, ?User $by, bool $isBelieved, ?array $keys): ConnectRun
    {
        $source = ConnectSource::query()->findOrFail($stream->connect_source_id);
        $account = $this->its->account($source);
        $this->mayBe($source, $account, $stream, $mode, $days, $keys);

        return DB::transaction(function () use ($stream, $source, $account, $mode, $days, $by, $isBelieved, $keys): ConnectRun {
            $now = ConnectStream::query()->lockForUpdate()->findOrFail($stream->id);
            $lane = $mode === Taking::INCREMENTAL ? ConnectRun::NEWS : ConnectRun::PAST;
            $live = ConnectRun::where('connect_stream_id', $now->id)->where('live_lane', $lane)->lockForUpdate()->first();

            if ($live !== null) {
                $isSame = $live->mode === $mode && $live->from_day?->toDateString() === $days?->from->toDateString() && $live->to_day?->toDateString() === $days?->to->toDateString()
                    && ($keys === null) === ! isset($live->cursor['keys']) && $this->takesUp($live, $now, $keys, $isBelieved, $by);

                if ($live->state !== ConnectRun::STOPPED) return $isSame || $by === null ? $live : throw new RunRefused('another_one_reads');
                if ($isSame && ($by !== null || $live->why !== self::BY_A_PERSON)) return self::again($live);
                // لا تأخذ الساعةُ شيئاً ممّا أوقفه شخص، ولا مكانَ ما مضى
                if ($by === null && ($lane === ConnectRun::PAST || $live->why === self::BY_A_PERSON)) return $live;

                // يريد أحدُهم غيرَه الآن. ما جاء منها يبقى، وما نقص يُقال
                $this->ending->over($live, 'replaced');
                $now->refresh();
            }

            $run = ConnectRun::query()->create([
                'company_id' => $now->company_id, 'connect_source_id' => (string) $source->id, 'connect_stream_id' => $now->id, 'connect_account_id' => (string) $account->id,
                'lane' => $lane, 'mode' => $mode, 'from_day' => $days?->from, 'to_day' => $days?->to,
                'since_at' => $lane === ConnectRun::NEWS ? $now->mark_at : null, 'cursor_before' => $lane === ConnectRun::NEWS ? $now->cursor : null, 'cursor' => $keys === null ? null : ['keys' => $keys],
                'asked_by' => $by === null ? null : (string) $by->id, 'is_believed' => $isBelieved && $by !== null, 'due_at' => now(),
            ]);
            if ($by !== null) self::audit(self::AUDIT, $run, $now->dataset, $by);

            return $run;
        }, 3);
    }

    /**
     * ما طُلب فوق القراءة القائمة يُضاف إليها ما دام لا أحدَ يحملها: صفوفٌ أخرى، أو أنّ شخصاً نظر وصدّق ما غاب.
     *
     * @param  ?non-empty-list<string>  $keys
     * @return bool هل يأتي بها كلُّ ما طُلب
     */
    private function takesUp(ConnectRun $live, ConnectStream $stream, ?array $keys, bool $isBelieved, ?User $by): bool
    {
        $more = $keys === null ? [] : array_values(array_diff($keys, array_map(strval(...), (array) ($live->cursor['keys'] ?? []))));
        $isMoreBelieved = $isBelieved && $by !== null && ! $live->is_believed;
        if ($more === [] && ! $isMoreBelieved) return true;

        // من يحملها الآن يوشك أن يكتب مكانَها
        if ($live->state === ConnectRun::RUNNING || $live->read_at !== null) return false;

        $live->update($more === [] ? ['is_believed' => true] : ['cursor' => ['keys' => [...(array) ($live->cursor['keys'] ?? []), ...$more]]]);
        if ($by !== null) self::audit(self::AUDIT, $live, $stream->dataset, $by);

        return true;
    }

    /**
     * تستمرّ الساعةُ من حيث انقطعت قراءة: بسؤالها ومن صفحتها. وnull حيث تبدأ التاليةُ من جديد: السؤالُ أو القارئُ غيرُ ما
     * كانا، أو المكانُ أقدمُ من أن يُعرف، أو ما قطعها يقطعها ثانية.
     */
    public function goOnWhereItBroke(ConnectStream $stream, string $lane): ?ConnectRun
    {
        $source = ConnectSource::query()->findOrFail($stream->connect_source_id);
        $account = $this->its->account($source);
        $reads = $this->its->reads($account, $stream->dataset);

        return DB::transaction(static function () use ($stream, $lane, $source, $account, $reads): ?ConnectRun {
            $now = ConnectStream::query()->lockForUpdate()->findOrFail($stream->id);
            $of = static fn (): Builder => ConnectRun::query()->where('connect_stream_id', $now->id)->where('lane', $lane);
            $modes = $lane === ConnectRun::NEWS ? [Taking::INCREMENTAL] : [Taking::FULL, Taking::BACKFILL];
            $last = $of()->where(static fn ($its) => $its->whereIn('mode', $modes))->latest('id')->first();
            if ($last === null || ! $now->is_on || ! self::hasItsPlace($last, $now, $reads, $source, $account) || $of()->where('live_lane', '<>', null)->exists()) return null;

            // تقريرٌ طُلب منذ هذا الوقت يُطلب من جديدٍ للأيّام نفسِها
            $place = (array) $last->cursor;
            if (isset($place['at']['report'])) $place = array_diff_key($place, ['at' => 0, 'pages' => 0, 'rows' => 0, 'before' => 0]);

            return ConnectRun::query()->create([
                ...$last->only(['company_id', 'connect_source_id', 'connect_stream_id', 'connect_account_id', 'lane', 'mode', 'from_day', 'to_day', 'since_at', 'cursor_before', 'began_at']),
                'cursor' => Making::goneOnFrom($place), 'goes_on_from' => $last->id, 'due_at' => now(),
            ]);
        }, 3);
    }

    private static function hasItsPlace(ConnectRun $run, ConnectStream $stream, Reads $reads, ConnectSource $source, ConnectAccount $account): bool
    {
        $mayPass = in_array($run->why, self::MAY_PASS, true) || Refused::mayBeAStumble((string) $run->why, $run->detail);
        $begins = $run->from_day?->toDateString() ?? $run->since_at?->setTimezone(Rhythm::zone($reads, $source))->toDateString();
        // لم يأتِ شيءٌ بعدُ وتقريرٌ يُصنع: من يأتي بعدها ينتظر ذاك ولا يطلب ثانياً للأيّام نفسِها
        $isMaking = $run->state === ConnectRun::FAILED && isset($run->cursor['at'][Made::PLACE]);

        return ($run->state === ConnectRun::PARTIAL || $isMaking) && $mayPass && $run->read_at === null && (array) $run->cursor !== []
            && $run->ended_at?->greaterThan(now()->subHours(Runner::WAIT_HOURS)) === true
            // مكانٌ في قائمةٍ أُعطيت لحسابٍ لا يعني لآخرَ شيئاً، ولو كان المصدرُ نفسَه
            && (string) $run->connect_account_id === (string) $account->id && $run->manifest_version === $account->manifest_version && ($isMaking || ! Gone::isAsked($run, $reads))
            && ($run->lane === ConnectRun::NEWS
                ? $run->from_day === null && $run->since_at?->getTimestamp() === $stream->mark_at?->getTimestamp() && $run->cursor_before == $stream->cursor
                : $stream->from_day === null || $begins === null || $begins >= $stream->from_day->toDateString());
    }

    /** تقف حيث هي. والصفحةُ التي في الطريق لا تُدخل، ويُعاد طلبُها حين تستمرّ */
    public function stop(ConnectRun $run, User $by): ConnectRun
    {
        return DB::transaction(static function () use ($run, $by): ConnectRun {
            $now = ConnectRun::locked($run);
            if (! $now->isLive()) throw new RunRefused('it_is_over');
            if ($now->state !== ConnectRun::STOPPED || $now->why !== self::BY_A_PERSON) {
                $now->fill(['state' => ConnectRun::STOPPED, 'why' => self::BY_A_PERSON, 'detail' => null, 'stopped_by' => (string) $by->id, 'lease' => null, 'lease_until' => null])->save();
                self::audit(self::AUDIT_HALTED, $now, (string) $now->stream?->dataset, $by);
            }

            return $now;
        }, 3);
    }

    /** @throws RunRefused */
    public function goOn(ConnectRun $run, User $by): ConnectRun
    {
        $source = ConnectSource::query()->findOrFail($run->connect_source_id);
        $why = $this->its->whyNot($source, $this->its->account($source));
        if ($why !== null) throw new RunRefused('not_now', ['why' => $why]);

        return DB::transaction(static function () use ($run, $by): ConnectRun {
            $now = ConnectRun::locked($run);
            if (! $now->isLive()) throw new RunRefused('it_is_over');
            if ($now->state === ConnectRun::STOPPED) {
                self::again($now);
                self::audit(self::AUDIT_WENT_ON, $now, (string) $now->stream?->dataset, $by);
            }

            return $now;
        }, 3);
    }

    /** تتركها الساعةُ تمضي حين لا يقف في طريقها شيء. وما أوقفه شخصٌ في هذه الأثناء لا تمسّه */
    public function letGoOn(ConnectRun $run): bool
    {
        return DB::transaction(static function () use ($run): bool {
            $now = ConnectRun::locked($run);
            if (! self::waitsForTheClock($now)) return false;
            self::again($now);

            return true;
        }, 3);
    }

    public static function waitsForTheClock(ConnectRun $run): bool
    {
        return $run->state === ConnectRun::STOPPED && $run->why !== self::BY_A_PERSON;
    }

    /** تعود إلى الصفّ حيث كانت. والصفُّ مقفل */
    private static function again(ConnectRun $run): ConnectRun
    {
        // لم يُسأل أحدٌ وهي واقفة، فلم يسكت أحد
        $run->fill(['state' => ConnectRun::QUEUED, 'why' => null, 'detail' => null, 'stopped_by' => null, 'due_at' => now(), 'beat_at' => $run->beat_at === null ? null : now(), 'tries' => 0])->save();

        return $run;
    }

    /**
     * @param  ?list<string>  $keys
     *
     * @throws RunRefused
     */
    private function mayBe(ConnectSource $source, ConnectAccount $account, ConnectStream $stream, string $mode, ?Span $days, ?array $keys): void
    {
        $why = $this->its->whyNot($source, $account) ?? ($stream->is_on ? null : 'turned_off');
        if ($why !== null) throw new RunRefused('not_now', ['why' => $why]);

        try {
            $reads = $this->its->reads($account, $stream->dataset);
        } catch (Refused $refused) {
            throw new RunRefused('not_now', ['why' => $refused->detail ?? $refused->why]);
        }

        if ($keys !== null && $reads->one === null) throw new RunRefused('not_one_by_one');
        if (in_array($mode, [Taking::FULL, Taking::INCREMENTAL, Taking::REPLAY], true)) return;

        if (! Rhythm::goesByTime($reads)) throw new RunRefused($mode === Taking::RECONCILE && ($reads->by['kind'] ?? 'none') === 'none' ? 'compared_with_every_reading' : 'not_by_days');
        if ($days === null) throw new RunRefused('days_are_needed');

        $oldest = Rhythm::oldestToAsk($reads, $source);
        if ($days->from->toDateString() < $oldest->toDateString()) throw new RunRefused('before_its_history', ['day' => $oldest->toDateString()]);
        if ($days->to->toDateString() > now()->setTimezone(Rhythm::zone($reads, $source))->toDateString()) throw new RunRefused('days_to_come');
    }

    private static function audit(string $action, ConnectRun $run, string $dataset, User $by): void
    {
        hub_audit($action, Keepers::MODULE, null, Words::dataset($dataset), [
            'user_id' => (string) $by->id, 'company_id' => $run->company_id,
            'after' => array_filter(['source' => $run->connect_source_id, 'run' => $run->id, 'mode' => Said::of('mode', $run->mode), 'from' => $run->from_day?->toDateString(), 'to' => $run->to_day?->toDateString(), 'is_believed' => $run->is_believed ?: null]),
        ]);
    }
}
