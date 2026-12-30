<?php

namespace App\Support\Connect\Reading;

use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\Wanted;
use App\Support\Connect\Manifest\Blanks;
use App\Support\Connect\Manifest\Reads;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;

/**
 * إلى أيِّ أجزاءٍ ينقسم الزمنُ المطلوب، لمزوّدٍ لا يجيب إلا عن كذا يوماً في المرّة. وما يبلغ أبعدَ ممّا يحفظه المزوّدُ
 * يُرفض ولا يُقصّ: من سأل يحسب الباقيَ فارغاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Reading/Spans.php
 */
final class Spans
{
    /** سؤالٌ أُجيب في كذا ثانيةً يُحسب نظرةً واحدةً إلى القائمة. */
    private const AT_ONE_MOMENT = 10;

    /** العلامةُ التي أعطاها المزوّدُ آخرَ مرّة، لمن يقول الجديدَ منذ ذلك. */
    public readonly string|int|null $mark;

    /** @var list<OneSpan> */
    private array $spans;

    private readonly bool $asksOnce;

    public function __construct(private readonly Reads $reads, Wanted $wanted, private readonly string $zone)
    {
        // المقارنةُ تحكم بما ليس هناك، فلا بدّ أن تعرف ما ترك مكانَه أثناءها.
        $this->asksOnce = $wanted->mode !== Taking::RECONCILE || $wanted->days !== null || ! isset($reads->pages['sorted_by']) || ! in_array('until', Blanks::in([$reads->ask->path, $reads->ask->query, $reads->ask->body]), true);
        $mark = $wanted->cursor['mark'] ?? null;
        $this->mark = is_string($mark) || is_int($mark) ? $mark : null;
        $this->spans = $this->of($wanted, CarbonImmutable::now());
    }

    /** @return list<OneSpan> */
    public function all(): array
    {
        return $this->spans;
    }

    /**
     * المدّةُ تُكمَل من أبعد، لقائمةٍ بترتيب تغيّر أشيائها. ما يتغيّر والصفحاتُ تُقلَّب يذهب إلى آخرها، وبرقم الصفحة يُتجاوز
     * كلُّ ما وقف بعده.
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $reaches  لحظةُ أوّل الصفحة والتي يُكمل منها
     */
    public function onward(OneSpan $span, array $reaches, int $pages, ?string $before): ?OneSpan
    {
        $words = $this->words($reaches[1], $span->to ?? $reaches[1], isDays: false);

        // مكتوبةً كما يريد هذا المزوّد، لا بدّ أن تترك البدايةُ الجديدةُ شيئاً خلفها، وإلا جاءت الصفحةُ نفسُها.
        return $words['since'] === $this->words($reaches[0], $reaches[0], isDays: false)['since'] || $words['since'] === ($span->words['since'] ?? null)
            ? null : new OneSpan($reaches[1], $span->to, $span->until, ['until' => $span->words['until'] ?? $words['until']] + $words, null, $pages, 0, $before);
    }

    /** ما تغيّر والصفحاتُ تُقرأ، لسؤالٍ له نهاية: ما تغيّر بعدها ليس في أيٍّ منها. */
    public function meanwhile(OneSpan $last, int $asked): ?OneSpan
    {
        $now = $this->latest(CarbonImmutable::now());

        return $this->asksOnce || $last->until === null || $now->lessThanOrEqualTo($last->until) || ($asked < 2 && $last->until->diffInSeconds($now, true) < self::AT_ONE_MOMENT)
            ? null : new OneSpan($last->until, $now, $now, $this->words($last->until, $now, isDays: false));
    }

    /** بعضُهم لا يجيب إلا عمّا مضت عليه دقائق. والأحدثُ يُسأل عنه المرّةَ التالية. */
    private function latest(CarbonImmutable $now): CarbonImmutable
    {
        return $now->subMinutes((int) ($this->reads->by['settles_minutes'] ?? 0));
    }

    /** @return array<string, int> */
    private static function parts(string $of, CarbonImmutable $day): array
    {
        return ["{$of}_year" => $day->year, "{$of}_month" => $day->month, "{$of}_day" => $day->day];
    }

    /** @return list<OneSpan> */
    private function of(Wanted $wanted, CarbonImmutable $now): array
    {
        $kind = $this->reads->by['kind'] ?? 'none';
        $kept = $wanted->cursor !== null && ! isset($wanted->cursor['mark']) ? $wanted->cursor : [];

        if (! in_array($kind, ['changed', 'day'], true)) {
            return [new OneSpan(null, null, null, [], $kept['at'] ?? null, (int) ($kept['pages'] ?? 0), (int) ($kept['rows'] ?? 0), $kept['before'] ?? null, $kept['of'] ?? null, $kept['after'] ?? null)];
        }

        $isDays = $kind === 'day';
        $oldest = $now->setTimezone($this->zone)->startOfDay()->subDays($this->reads->daysBack);
        $from = match (true) {
            isset($kept['from']) => CarbonImmutable::parse($kept['from']),
            $wanted->days !== null => CarbonImmutable::parse($wanted->days->from->format('Y-m-d'), $this->zone),
            $wanted->since !== null => $isDays
                ? $wanted->since->setTimezone($this->zone)->startOfDay()->subDays((int) ($this->reads->by['overlap_days'] ?? 1))
                : $wanted->since->subMinutes((int) ($this->reads->by['overlap_minutes'] ?? 10)),
            default => $oldest,
        };
        $until = match (true) {
            isset($kept['until']) => CarbonImmutable::parse($kept['until']),
            $wanted->days !== null => CarbonImmutable::parse($wanted->days->to->format('Y-m-d'), $this->zone)->endOfDay(),
            default => $isDays ? $now : $this->latest($now),
        };

        if (! isset($kept['from']) && $from->lessThan($oldest)) {
            // ما هو أقدمُ قليلاً بسبب التداخل يبدأ حيث يبدأ المزوّد.
            $from = $wanted->days === null && ($wanted->since === null || $wanted->since->greaterThanOrEqualTo($oldest)) ? $oldest : throw new Refused(Refused::NOT_ASKED, 'before_its_history');
        }

        $spans = [];
        $begins = $isDays ? $from->setTimezone($this->zone)->startOfDay() : $from;
        $most = $this->reads->daysAtOnce;

        while ($begins->lessThanOrEqualTo($until) && count($spans) < 20_000) {
            $ends = match ($most) {
                null => $until,
                Reads::A_MONTH => $begins->setTimezone($this->zone)->endOfMonth(),
                default => $begins->setTimezone($this->zone)->addDays($most)->subSecond(),
            };
            $ends = $ends->greaterThan($until) ? $until : $ends;
            $isFirst = $spans === [];
            $spans[] = new OneSpan($begins, $ends, $until, $this->words($begins, $ends, $isDays), ...($isFirst ? [$kept['at'] ?? null, (int) ($kept['pages'] ?? 0), (int) ($kept['rows'] ?? 0), $kept['before'] ?? null, $kept['of'] ?? null, $kept['after'] ?? null] : []));

            if ($most === null) {
                break;
            }

            $begins = $isDays && $most !== Reads::A_MONTH ? $begins->addDays($most) : $ends->addSecond()->startOfSecond();
        }

        return $spans === [] ? throw new Refused(Refused::NOT_ASKED, 'nothing_to_ask') : $spans;
    }

    /** @return array<string, scalar> */
    private function words(CarbonImmutable $from, CarbonImmutable $to, bool $isDays): array
    {
        $as = (string) ($this->reads->by['as'] ?? ($isDays ? 'day' : 'iso'));
        // بعضُهم يأخذ اليومَ الذي بعد الأخير نهاية.
        $end = ($this->reads->by['until'] ?? 'inside') === 'after' ? ($isDays ? $to->setTimezone($this->zone)->addDay()->startOfDay() : $to->addSecond()) : $to;

        return self::parts('since', $from->setTimezone($this->zone)) + self::parts('until', $end->setTimezone($this->zone)) + ['since' => Reader::moment($from, $as, $this->zone), 'until' => Reader::moment($end, $as, $this->zone), 'day' => Reader::moment($from, $as === 'iso' || $as === 'unix' || $as === 'ms' ? 'day' : $as, $this->zone)];
    }
}
