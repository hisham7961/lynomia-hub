<?php

namespace App\Support\Connect\Runs;

use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStorage;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Contracts\Refused;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * **ما حان، كلَّ دقيقة**: يستمرّ ما أوقفته الساعةُ وزال سببُه، ويُطلب الجديدُ بإيقاع كلِّ نوع، وتُسدّ الفراغاتُ وحدَها بضعَ
 * مرّات، ويُقال عمّا تأخّر. ولا يُسأل هنا مزوّد: يضع القراءاتِ في الصفّ، ويحملها {@see Shift}.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/Due.php
 */
final readonly class Due
{
    /** كذا من كلِّ شيءٍ في المرّة، والباقي في الدقيقة التالية */
    public const AT_ONCE = 200;

    /** الأيّامُ الأخيرةُ التي تُقارَن بما عند المصدر، حيث لم يختر شخصٌ غيرَها */
    public const COMPARE_DAYS = 35;

    /** الفراغُ نفسُه يُقرأ وحدَه كذا مرّة، ثم يبقى فراغاً حتى ينظر شخص */
    private const HOLE_TRIES = 3;

    /** ما يُسأل عنه من جديدٍ كلَّ ساعةٍ لا كلَّ دقيقة: من بيده الميزانيّةُ شخص */
    private const COSTS = ['costs_without_a_budget', 'costs_used_up', 'costs_without_a_price'];

    public function __construct(private RunDesk $desk, private Its $its, private Ending $ending, private ClockSetBack $clock) {}

    /**
     * @param  list<string>  $companies  المفعَّلةُ الآن
     * @return array{gone_on: int, asked: int, mended: int, late: int}
     */
    public function work(array $companies): array
    {
        $this->clock->mend($companies);

        return ['gone_on' => $this->goOn($companies), 'asked' => $this->ask($companies), 'mended' => $this->mend($companies), 'late' => $this->late($companies)];
    }

    /**
     * ما وقف لأنّه لم يكن يجوز أن يُسأل شيءٌ يستمرّ متى جاز. وما أوقفه شخصٌ ينتظر شخصاً.
     *
     * @param  list<string>  $companies
     */
    private function goOn(array $companies): int
    {
        $halted = ConnectRun::query()->where(static fn ($its) => $its->whereIn('company_id', $companies))->where('state', ConnectRun::STOPPED)->where('why', '<>', RunDesk::BY_A_PERSON)
            ->where(static fn ($either) => $either->whereNotIn('why', self::COSTS)->orWhere('updated_at', '<', now()->subHour()))
            // ليُعرف أين يقع التقريرُ يُسأل المزوّدُ ثانية، فينتظر حتى يقول شخصٌ «نعم» بعد وقوفه
            ->where(static fn ($either) => $either->where('why', '<>', 'storage_not_approved')->orWhereExists(static fn ($yes) => $yes->from('connect_storages')
                ->whereColumn('connect_storages.connect_account_id', 'connect_runs.connect_account_id')->where('connect_storages.state', ConnectStorage::APPROVED)->whereColumn('connect_storages.decided_at', '>=', 'connect_runs.updated_at')))
            ->oldest('updated_at');

        return $this->each(self::some($halted), function (ConnectRun $run): bool {
            // مهما كان منها، يُنظر في غيرها قبل أن يُعاد إليها. وما ينتظر مخزناً تبقى له لحظةُ وقوفه: بها يُعرف أنّ «نعم» قيلت بعدها
            if ($run->why !== 'storage_not_approved') $run->touch();
            $source = ConnectSource::query()->findOrFail($run->connect_source_id);

            if ($source->state !== ConnectSource::GIVEN) {
                DB::transaction(function () use ($run): void {
                    $now = ConnectRun::locked($run);
                    if (RunDesk::waitsForTheClock($now)) $this->ending->over($now, 'source_of_no_company');
                }, 3);

                return false;
            }

            return $this->its->whyNot($source, $this->its->account($source)) === null && $this->desk->letGoOn($run);
        });
    }

    /**
     * الجديدُ بإيقاع كلِّ نوع، ومرّةً في الأسبوع الأيّامُ الأخيرةُ لتُقارَن.
     *
     * @param  list<string>  $companies
     */
    private function ask(array $companies): int
    {
        $due = self::streams($companies)->where('next_at', '<=', now())->oldest('next_at');

        return $this->each(self::some($due), function (ConnectStream $stream): bool {
            $stream->fill(['next_at' => Rhythm::next($stream, CarbonImmutable::now())])->save();
            $source = ConnectSource::query()->findOrFail($stream->connect_source_id);
            $account = $this->its->account($source);
            if ($this->its->whyNot($source, $account) !== null) return false;
            $reads = $this->its->reads($account, $stream->dataset);

            // ما يقول الجديدَ منذ علامةٍ عليه أن يعطي أوّلَ علامةٍ أوّلاً
            if (($reads->by['kind'] ?? 'none') === 'cursor' && $stream->cursor === null) {
                $this->desk->goOnWhereItBroke($stream, ConnectRun::PAST) ?? $this->desk->ask($stream, Taking::FULL);

                return true;
            }

            $this->desk->goOnWhereItBroke($stream, ConnectRun::NEWS) ?? $this->desk->ask($stream, Taking::INCREMENTAL);

            if ($stream->compare_at?->isPast() === true) {
                $days = $this->lastDays($stream, $source);
                // قراءةٌ لما مضى قائمةٌ الآن تعود مكانَ المقارنة: يبقى موعدُها حتى تُطلب هي
                if ($days === null || $this->desk->ask($stream, Taking::RECONCILE, $days)->mode === Taking::RECONCILE) $stream->fill(['compare_at' => now()->addDays(StreamDesk::COMPARE_EVERY_DAYS)])->save();
            }

            return true;
        });
    }

    /**
     * الفراغاتُ تُقرأ وحدَها، واحداً في كلِّ مرّةٍ وكلٌّ منها كذا مرّةً لا أكثر. ويُنظر في النوع مرّةً في الساعة.
     *
     * @param  list<string>  $companies
     */
    private function mend(array $companies): int
    {
        $candidates = self::streams($companies)->where('state', '<>', ConnectStream::STANDS)->where('from_day', '<>', null)
            ->where(static fn ($either) => $either->whereNull('holes_looked_at')->orWhere('holes_looked_at', '<', now()->subHour()))
            ->where(static fn ($its) => $its->whereNotExists(static fn ($run) => $run->from('connect_runs')->whereColumn('connect_runs.connect_stream_id', 'connect_streams.id')->where('connect_runs.lane', ConnectRun::PAST)
                ->where(static fn ($either) => $either->whereNotNull('connect_runs.live_lane')->orWhere('connect_runs.ended_at', '>', now()->subHours(6)))))
            // ما نُظر فيه منذ أطول مدّةٍ أوّلاً: ما لا يُستطاع له شيءٌ لا يقف أمام أحد
            ->oldest('holes_looked_at')->oldest('id');

        return $this->each(self::some($candidates), function (ConnectStream $stream): bool {
            $stream->fill(['holes_looked_at' => now()])->save();
            $source = ConnectSource::query()->findOrFail($stream->connect_source_id);
            $account = $this->its->account($source);
            if ($this->its->whyNot($source, $account) !== null) return false;

            $reads = $this->its->reads($account, $stream->dataset);
            $wanted = Rhythm::wantedFrom($stream, $reads, $source);
            $covers = Covers::read($stream->covers);
            $zone = Rhythm::zone($reads, $source);
            $today = CarbonImmutable::now()->setTimezone($zone);
            $holes = $covers->isEmpty() ? ($wanted === null ? [] : [['from' => $wanted, 'to' => $today]]) : $covers->holes($wanted);
            if ($holes === []) return false;

            // ما انقطع يستمرّ من مكانه، وليس محاولةً أخرى للفراغ نفسِه
            if ($this->desk->goOnWhereItBroke($stream, ConnectRun::PAST) !== null) return true;

            foreach (array_reverse($holes) as $hole) {
                $from = $hole['from']->setTimezone($zone)->startOfDay()->max(Rhythm::oldest($reads, $source));
                $to = $hole['to']->setTimezone($zone)->startOfDay()->min($today->startOfDay());
                if ($to->lessThan($from) || self::triesOf($stream, $to) >= self::HOLE_TRIES) continue;
                $this->desk->ask($stream, Taking::BACKFILL, new Span($from, $to));

                return true;
            }

            return false;
        });
    }

    private static function triesOf(ConnectStream $stream, CarbonImmutable $to): int
    {
        return ConnectRun::query()->where('connect_stream_id', $stream->id)->where('mode', Taking::BACKFILL)->where('asked_by', null)->where('goes_on_from', null)
            ->where('to_day', $to->toDateString())->where('created_at', '>', now()->subDays(30))->count();
    }

    /**
     * يُعلَّم متأخّراً حين يتأخّر، ويزول ذلك حين يُقرأ كاملاً ({@see Ending::whole()}). وعليه يقوم التنبيه.
     *
     * @param  list<string>  $companies
     */
    private function late(array $companies): int
    {
        $longAgo = self::streams($companies)->where('late_since', null)->where(static fn ($either) => $either->whereNull('whole_at')->orWhere('whole_at', '<', now()->subHour()))->oldest('whole_at');

        return $this->each(self::some($longAgo, 5 * self::AT_ONCE), function (ConnectStream $stream): bool {
            if (! Rhythm::isLate($stream, Covers::read($stream->covers)->ends())) return false;
            $source = ConnectSource::query()->findOrFail($stream->connect_source_id);
            // ما دام لا يجوز أن يُسأل شيءٌ فليس خبراً أنّه لا يأتي شيء
            if ($this->its->whyNot($source, $this->its->account($source)) !== null) return false;

            return ConnectStream::query()->whereKey($stream->id)->where('late_since', null)->update(['late_since' => now()]) === 1;
        });
    }

    private function lastDays(ConnectStream $stream, ConnectSource $source): ?Span
    {
        $reads = $this->its->reads($this->its->account($source), $stream->dataset);
        if (! Rhythm::goesByTime($reads)) return null;

        $today = CarbonImmutable::now()->setTimezone(Rhythm::zone($reads, $source))->startOfDay();
        $from = $today->subDays($stream->compare_days ?? self::COMPARE_DAYS)->max(Rhythm::wantedFrom($stream, $reads, $source) ?? $today);

        return $from->greaterThan($today) ? null : new Span($from, $today);
    }

    /**
     * ما يُقرأ في هذه الشركات من مصادرَ مُسنَدة.
     *
     * @param  list<string>  $companies
     * @return Builder<ConnectStream>
     */
    private static function streams(array $companies): Builder
    {
        return ConnectStream::query()->where(static fn ($its) => $its->whereIn('company_id', $companies))->where('is_on', true)
            ->where(static fn ($its) => $its->whereExists(static fn ($source) => $source->from('connect_sources')->whereColumn('connect_sources.id', 'connect_streams.connect_source_id')->where('connect_sources.state', ConnectSource::GIVEN)));
    }

    /**
     * @template T of ConnectRun|ConnectStream
     *
     * @param  Builder<T>  $of
     * @return Collection<int, T>
     */
    private static function some(Builder $of, int $most = self::AT_ONCE): Collection
    {
        $of->limit($most);

        return $of->get();
    }

    /**
     * واحدٌ ينكسر لا يقف أمام البقيّة.
     *
     * @template T of ConnectRun|ConnectStream
     *
     * @param  iterable<T>  $all
     * @param  Closure(T): bool  $work
     */
    private function each(iterable $all, Closure $work): int
    {
        $done = 0;
        foreach ($all as $one) {
            try {
                $done += $work($one) ? 1 : 0;
            } catch (RunRefused|Refused) {
                // لا يُقرأ كما هو. ويُقال ذلك حيث تُقال حالُه
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $done;
    }
}
