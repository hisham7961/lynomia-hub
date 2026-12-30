<?php

namespace App\Support\Metrics;

use Carbon\CarbonImmutable;

/**
 * أيّامُ عملٍ كاملةٌ بتوقيت المنشأة، شاملةُ الطرفين، ومعها الفترةُ المماثلة.
 *
 * النوعُ يُستنتج من السؤال: فترةٌ تبدأ أوّلَ شهرٍ (أو ربعٍ أو سنة) ولا تخرج منه تُقارن **بالأيّام نفسِها**
 * من الشهر (الربع، السنة) السابق مقصوصةً عند نهايته؛ والكاملةُ بسابقتها كاملةً ولو كانت أطول، فآخرُ يومٍ فيها
 * يومُ رواتبٍ أو إقفال؛ وغيرُها بالطول نفسِه قبلها مباشرة. والنوعُ من
 * المطلوب لا من المقصوص: «هذا الربع» في أسبوعه الأوّل يبقى ربعاً. ومن يعرف النوعَ يقوله (`$kind`):
 * أربعةُ أسابيعَ من ١ إلى ٢٨ ليست شهراً، و«السنة حتى أمس» في فبراير ليست ربعاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Analytics/Support/DateRange.php وIntelligence/ComparisonMode.php
 */
final readonly class DateRange
{
    public const PREVIOUS = 'previous';
    public const LAST_YEAR = 'last_year';
    public const MODES = [self::PREVIOUS => 'الفترة السابقة', self::LAST_YEAR => 'الفترة نفسها من العام الماضي'];

    public const KINDS = ['days', 'month', 'quarter', 'year'];

    private function __construct(public CarbonImmutable $start, public CarbonImmutable $end, public string $kind)
    {
    }

    public static function of(\DateTimeInterface|string $from, \DateTimeInterface|string $to, ?string $kind = null): self
    {
        [$s, $e] = [self::day($from), self::day($to)];
        if ($e->lessThan($s)) throw new \InvalidArgumentException('نهايةُ الفترة قبل بدايتها');
        $fits = match ($kind) {
            null, 'days' => true, 'month' => $s->day === 1 && $e->isSameMonth($s),
            'quarter' => $s->day === 1 && $s->month % 3 === 1 && $e->isSameQuarter($s),
            'year' => $s->day === 1 && $s->month === 1 && $e->year === $s->year, default => false,
        };
        if (! $fits) throw new \InvalidArgumentException('نوعُ الفترة لا يطابق تاريخَيها');
        $kind ??= match (true) {
            $s->day !== 1 => 'days',
            $e->isSameMonth($s) => 'month',
            $s->month % 3 === 1 && $e->isSameQuarter($s) => 'quarter',
            $s->month === 1 && $e->year === $s->year => 'year',
            default => 'days',
        };

        return new self($s, $e, $kind);
    }

    private static function day(\DateTimeInterface|string $v): CarbonImmutable
    {
        $d = is_string($v) ? $v : $v->format('Y-m-d');
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new \InvalidArgumentException('تاريخٌ غيرُ صالح');
        }

        return CarbonImmutable::parse($d, 'UTC')->startOfDay();   // يومٌ مجرّد: لا توقيتَ صيفيّاً يغيّر طولَ الفترة
    }

    /** الفترةُ نفسُها منتهيةً قبل موعدها، ونوعُها باقٍ */
    public function until(string $day): self
    {
        return new self($this->start, self::day($day), $this->kind);
    }

    public function comparable(string $mode): self
    {
        if ($mode === self::LAST_YEAR) {
            $end = $this->end->subYearNoOverflow();
            // أشهرٌ كاملةٌ آخرُها فبراير تُقابَل بفبراير كاملاً. وأربعةُ أسابيعَ («أيّام») تبقى أربعةَ أسابيع
            $months = $this->start->day === 1 && self::endsMonth($this->end) && ($this->kind !== 'days' || ! $this->end->isSameMonth($this->start));

            return new self($this->start->subYearNoOverflow(), $months ? $end->endOfMonth()->startOfDay() : $end, 'days');
        }
        [$start, $limit] = match ($this->kind) {
            'month' => [$this->start->subMonthNoOverflow(), $this->start->subDay()],
            'quarter' => [$this->start->subMonthsNoOverflow(3), $this->start->subDay()],
            'year' => [$this->start->subYearNoOverflow(), $this->start->subDay()],
            default => [$this->start->subDays($this->days()), $this->start->subDay()],
        };
        $end = $start->addDays($this->days() - 1);

        return new self($start, $this->isWhole() || $end->greaterThan($limit) ? $limit : $end, 'days');
    }

    /** شهرٌ أو ربعٌ أو سنةٌ بلغت آخرَ يومٍ فيها */
    public function isWhole(): bool
    {
        return match ($this->kind) {
            'month' => self::endsMonth($this->end),
            'quarter' => self::endsMonth($this->end) && $this->end->month % 3 === 0,
            'year' => self::endsMonth($this->end) && $this->end->month === 12,
            default => false,
        };
    }

    private static function endsMonth(CarbonImmutable $d): bool
    {
        return $d->day === $d->daysInMonth;
    }

    /** ما يُقال حين يختلف طولُ الفترتين، أو null */
    public function lengthNote(self $before): ?string
    {
        return $before->days() === $this->days() ? null
            : 'فترةُ المقارنة ' . self::daysInWords($before->days()) . ' مقابل ' . self::daysInWords($this->days()) . '، لاختلاف طول الشهور.';
    }

    public function days(): int
    {
        return (int) $this->start->diffInDays($this->end) + 1;
    }

    public function from(): string
    {
        return $this->start->toDateString();
    }

    public function to(): string
    {
        return $this->end->toDateString();
    }

    /** @return array{from: string, to: string, days: int} */
    public function toArray(): array
    {
        return ['from' => $this->from(), 'to' => $this->to(), 'days' => $this->days()];
    }

    /** «يومٌ واحد» و«يومان» و«٥ أيام» و«٣٠ يوماً» و«١٠٠ يوم» */
    public static function daysInWords(int $n): string
    {
        $r = $n % 100;

        return match (true) {
            $n === 1 => 'يومٌ واحد', $n === 2 => 'يومان',
            $r >= 3 && $r <= 10 => "{$n} أيام", $r >= 11 => "{$n} يوماً", default => "{$n} يوم",
        };
    }
}
