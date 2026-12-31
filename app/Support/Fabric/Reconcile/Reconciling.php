<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\Fabric\ReconciliationCase;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\FactScope;
use App\Support\Platform\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * المطابقةُ كلُّها لشركة: الأحدثُ أوّلاً، وكلُّ حالةٍ لم تُغلق مهما بعُد يومُها. وحيث ينتهي الوقتُ يبقى ما فات لليلة التالية.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/Reconciling.php
 */
final class Reconciling
{
    /** كلَّ ليلة: تحويلٌ وحركتُه قد يبعدان هذا القدر */
    public const NIGHTLY_DAYS = 120;

    /** كلَّ ساعة */
    public const NEW_DAYS = 10;

    /** أيّامٌ في معاملةٍ واحدة */
    private const AT_ONCE = 10;

    /** @var list<Compares> */
    private readonly array $kinds;

    public function __construct(private readonly Cases $cases, OrderAndBooks $books, OrderAndPayment $payment, PayoutAndParts $parts, PayoutAtBank $bank)
    {
        $this->kinds = [$books, $payment, $parts, $bank];
    }

    /** شركاتٌ قدرتُها مفعَّلةٌ وقال مصدرٌ لها طلباً أو تحويلاً @return list<string> */
    public static function due(): array
    {
        if (! FactScope::isReady()) return [];
        $its = DB::table('fabric_turns as t')->join('connect_sources as s', 's.id', '=', 't.connect_source_id')->whereIn('t.dataset', ['orders', 'payouts'])->whereNotNull('s.company_id')->distinct()->orderBy('s.company_id')->pluck('s.company_id');

        return array_values(array_filter($its->map('strval')->all(), FactScope::isOn(...)));
    }

    /** آخرُ كذا يوماً @param ?CarbonImmutable $until متى يقف */
    public function last(string $company, int $days, ?CarbonImmutable $until = null, bool $withOlder = true): Looked
    {
        $today = CarbonImmutable::parse(BusinessDate::today());
        $spans = [];
        // إلى الغد: ما يقوله مصدرٌ بتوقيتٍ يسبق
        for ($to = $today->addDay(), $first = $today->subDays($days); $to->greaterThanOrEqualTo($first); $to = $to->subDays(self::AT_ONCE)) $spans[] = new Span(CarbonImmutable::parse(max($first->toDateString(), $to->subDays(self::AT_ONCE - 1)->toDateString())), $to);

        return $this->over($company, $spans, $until, $withOlder ? $first->toDateString() : null);
    }

    /** هذه الأيّامُ وحدها، لما قرّره شخصٌ في أشيائها @param list<string> $days */
    public function on(string $company, array $days, ?string $kind = null): Looked
    {
        return $this->over($company, self::spans($days), null, null, $kind);
    }

    public function kind(string $kind): Compares
    {
        foreach ($this->kinds as $one) if ($one->kind() === $kind) return $one;
        throw new \InvalidArgumentException("نوعُ مطابقةٍ غيرُ معروف: {$kind}");
    }

    /** @param list<Span> $spans @param ?string $before وكلُّ حالةٍ لم تُغلق قبل هذا اليوم */
    private function over(string $company, array $spans, ?CarbonImmutable $until, ?string $before, ?string $only = null): Looked
    {
        $done = new Looked;
        if (! FactScope::isOn($company)) return $done;
        $kinds = array_values(array_filter($this->kinds, static fn (Compares $one): bool => ($only === null || $one->kind() === $only) && $one->applies($company)));
        $seen = [];
        while ($spans !== []) {
            $span = array_shift($spans);
            $seen["{$span->from->toDateString()} {$span->to->toDateString()}"] = true;
            foreach ($kinds as $one) {
                if ($until !== null && CarbonImmutable::now()->greaterThanOrEqualTo($until)) {
                    $done->isWhole = false;

                    return $done;
                }
                $done->and($this->cases->look($company, $one, $span));
            }
            if ($spans !== []) continue;
            // ما انتقل إلى يومٍ لم يُنظر فيه، ثم ما بقي مفتوحاً من قبل
            $days = $done->days;
            if ($before !== null) $days = [...$days, ...self::stillOpen($company, $before)];
            [$done->days, $before] = [[], null];
            $spans = array_values(array_filter(self::spans($days), static fn (Span $one): bool => ! isset($seen["{$one->from->toDateString()} {$one->to->toDateString()}"])));
        }

        return $done;
    }

    /** @return list<string> */
    private static function stillOpen(string $company, string $before): array
    {
        return DB::table('reconciliation_cases')->where('company_id', $company)->whereIn('state', ReconciliationCase::LIVE)->where('on_day', '<', $before)->distinct()->orderByDesc('on_day')->pluck('on_day')->map(static fn (string $day): string => substr($day, 0, 10))->all();
    }

    /** أيّامٌ متقاربةٌ مدّةٌ واحدة، الأحدثُ أوّلاً @param list<string> $days @return list<Span> */
    private static function spans(array $days): array
    {
        $days = array_values(array_unique($days));
        rsort($days);
        $spans = [];
        foreach ($days as $day) {
            $on = CarbonImmutable::parse($day);
            $last = array_key_last($spans);
            if ($last !== null && $on->diffInDays($spans[$last][1]) < self::AT_ONCE) $spans[$last][0] = $on;
            else $spans[] = [$on, $on];
        }

        return array_map(static fn (array $one): Span => new Span($one[0], $one[1]), $spans);
    }
}
