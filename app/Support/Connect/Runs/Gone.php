<?php

namespace App\Support\Connect\Runs;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectRunKeys;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Manifest\Reads;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\Taken;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Intake\Reads as Kept;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ما ذهب من المصدر: كان هنا، وسُئل المصدرُ عن كلِّ ما في هذه الأيّام وبلغ آخرَها، ولم يذكره. لا يُستنتج إلا عمّا كان على
 * السؤال أن يأتي به، ولا يُحذف شيء.
 *
 * وحيث ينقص أكثرُ ممّا يذهب عادةً فالأغلبُ أنّ الحقَّ ضاق أو أنّ السؤالَ خطأ: لا يُعلَّم شيء، وينتظر حتى ينظر شخص.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/Gone.php
 */
final readonly class Gone
{
    /** القراءةُ كاملة، وما نقص منها لا يُصدَّق */
    public const NOT_BELIEVED = 'missing_not_believed';

    /** جاءت صفوفٌ بلا رقمٍ يُقرأ، فلا يُعرف أيُّها الناقص */
    public const NOT_KNOWN = 'missing_not_known';

    /** كذا يذهب دفعةً، أيّاً كان نصيبُه من الكلّ */
    private const FEW = 25;

    /** واحدٌ من كذا */
    private const OF = 5;

    /** ومن مصدرٍ فيه القليلُ لا أكثرَ من كذا، إلا أن يكون أقلَّ من نصف ما كان هنا */
    private const VERY_FEW = 3;

    public function __construct(private TakesFactsIn $facts) {}

    /** هل يلزم أن تُحفظ مفاتيحُ القراءة حتى تنتهي */
    public static function isAsked(ConnectRun $run, Reads $reads): bool
    {
        $kind = $reads->by['kind'] ?? 'none';

        return match (true) {
            // حقٌّ لا يبلغ القديم: طلبٌ عمرُه سبعون يوماً تغيّر أمسِ لا يُذكر، وهو قائم
            $run->mode === Taking::REPLAY || $kind === 'cursor' || $reads->keeps || $reads->isCut => false,
            $kind === 'none' => $reads->isWhole,
            $kind === 'day' => $reads->isWhole || $run->mode === Taking::RECONCILE,
            default => $run->mode === Taking::RECONCILE,
        };
    }

    /**
     * في المعاملة التي تكتمل بها القراءة.
     *
     * @return array{0: Taken, 1: ?string} ما ذهب، ولماذا لم يُستنتج شيء
     */
    public function of(ConnectRun $run, Reads $reads, ConnectSource $source, ConnectAccount $account): array
    {
        $none = new Taken(0);
        if (! self::isAsked($run, $reads)) return [$none, null];
        if (($run->told['no_number'] ?? 0) > 0) return [$none, self::NOT_KNOWN];

        $there = [];
        foreach (ConnectRunKeys::query()->where('connect_run_id', $run->id)->oldest('id')->get() as $page) array_push($there, ...array_map(strval(...), $page->keys));
        $days = self::days($run, $reads, $source);
        $began = $run->began_at ?? CarbonImmutable::now();
        $open = self::open($reads, $source, $days);

        try {
            return [$this->marked($run, $reads, $source, $account, $there, $open, ($reads->by['kind'] ?? null) === 'day' ? $days : self::ever(), $began), null];
        } catch (RunRefused) {
            // ما عُلِّم في الداخل رجع معه
            return [$none, self::NOT_BELIEVED];
        }
    }

    /**
     * @param  list<string>  $there  ما ذكره المصدر
     * @param  list<string>  $open  ما لم يكن عليه أن يذكره
     */
    private function marked(ConnectRun $run, Reads $reads, ConnectSource $source, ConnectAccount $account, array $there, array $open, Span $span, CarbonImmutable $began): Taken
    {
        return DB::transaction(function () use ($run, $reads, $source, $account, $there, $open, $span, $began): Taken {
            $gone = $this->facts->missing(SourceScope::of($source), $reads->dataset, $span, [...$there, ...$open], new Taking($run->mode, $account->provider, (int) $run->manifest_version, (string) $run->id), $began);
            if (! $run->is_believed && $gone->gone > 0 && self::isTooMuch($run, $reads, $there, $gone->gone, $began)) throw new RunRefused(self::NOT_BELIEVED);

            return $gone;
        });
    }

    /** @param  list<string>  $there */
    private static function isTooMuch(ConnectRun $run, Reads $reads, array $there, int $gone, CarbonImmutable $began): bool
    {
        if ($run->rows_seen === 0 || ($gone > self::FEW && $gone * self::OF > $run->rows_seen)) return true;
        if ($gone <= self::VERY_FEW) return false;

        // يُقاس بما كان هنا من قبلُ وذُكر ثانية، لا بما جاء أوّلَ مرّة
        $again = 0;
        foreach (array_chunk(array_values(array_unique($there)), 500) as $some) {
            $again += DB::table('fabric_records')->where('company_id', $run->company_id)->where('connect_source_id', $run->connect_source_id)->where('dataset', $reads->dataset)
                ->whereIn('key', $some)->where('taken_at', '<', $began->utc()->format(Kept::MOMENT))->distinct()->count('key');
            if ($again >= $gone) return false;
        }

        return true;
    }

    /**
     * ما لم يكن على أسئلة هذه القراءة أن تأتي به، فلا يعني غيابُه شيئاً.
     *
     * @return list<string>
     */
    private static function open(Reads $reads, ConnectSource $source, Span $days): array
    {
        $all = static fn (): Builder => DB::table(Datasets::get($reads->dataset)->table())->where('company_id', $source->company_id)->where('connect_source_id', $source->id)->whereNull('gone_at');
        $from = $days->from->utc()->format(Kept::MOMENT);
        // ما تغيّر قبل المدّة لا يلزم أن يكون فيها
        $open = ($reads->by['kind'] ?? null) !== 'changed' ? [] : $all()->where(static fn (Builder $either): Builder => $either->whereColumn('seen_at', 'taken_at')->orWhere('seen_at', '<', $from))->pluck('key')->all();

        foreach ($reads->parts as $part) {
            // سُئل عنه بوقت صنعه: ما صُنع قبل المدّة ليس في الجواب مهما تغيّر بعدها
            if ($part->askedOn() !== null) array_push($open, ...$all()->where(Reads::constants($part->map))->where($part->askedOn(), '<', $from)->pluck('key')->all());
            // يُقال كما هو الآن بجانب أيّام غيره: ما انتهى لم يعد يُذكر، وكان مع ذلك
            if ($part->keeps && isset($part->map['key']['under'])) array_push($open, ...$all()->whereLike('key', addcslashes((string) $part->map['key']['under'], '\\%_').':%', true)->pluck('key')->all());
        }

        return array_values(array_map(strval(...), $open));
    }

    /** الأيّامُ التي كان السؤالُ عنها بأيّام المصدر: ومن أسئلةٍ عدّةٍ ما سألت عنه كلُّها */
    private static function days(ConnectRun $run, Reads $reads, ConnectSource $source): Span
    {
        if (! Rhythm::goesByTime($reads)) return self::ever();

        $zone = Rhythm::zone($reads, $source);
        $began = ($run->began_at ?? CarbonImmutable::now())->setTimezone($zone);
        [$from, $to] = $run->from_day !== null && $run->to_day !== null
            ? [Rhythm::day($run->from_day, $zone), Rhythm::day($run->to_day, $zone)]
            : [array_reduce(array_filter($reads->parts, Rhythm::goesByTime(...)), static fn (CarbonImmutable $first, Reads $part): CarbonImmutable => $first->max(self::firstDay($run, $part, $zone, $began)), self::firstDay($run, $reads, $zone, $began)), $began->startOfDay()];

        // سُئل بأيّام ساعةٍ غيرِ التي يُحسب بها المصدر: قد يُقطع الأوّلُ والأخير
        return $zone !== $source->zone && $from->addDays(2)->lessThanOrEqualTo($to) ? new Span($from->addDay(), $to->subDay()) : new Span($from, $to);
    }

    /** السؤالُ بالأيّام يعود إلى ما قبل القراءة الأخيرة، إلى الأيّام التي ما زال المزوّدُ يغيّرها */
    private static function firstDay(ConnectRun $run, Reads $reads, string $zone, CarbonImmutable $began): CarbonImmutable
    {
        $oldest = $began->startOfDay()->subDays($reads->daysBack);
        $since = $run->since_at?->setTimezone($zone)->startOfDay();
        $since = ($reads->by['kind'] ?? null) === 'day' ? $since?->subDays((int) ($reads->by['overlap_days'] ?? 1)) : $since;

        return $since?->max($oldest) ?? $oldest;
    }

    private static function ever(): Span
    {
        return new Span(CarbonImmutable::parse('1900-01-01', 'UTC'), CarbonImmutable::parse('2999-12-31', 'UTC'));
    }
}
