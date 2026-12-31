<?php

namespace App\Support\Metrics;

use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Finance\Currency;
use App\Support\Money\CurrencyCode;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\Money;
use App\Support\Money\MoneySum;
use App\Support\Sources\MirrorFreshness;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\RemovedSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * **مبيعاتُ شركةٍ مقابل فترةٍ مماثلة، وما الذي صنع الفرق** — الحسابُ الواحد للشاشة والتنبيه وأداة الذكاء والجوال.
 *
 * الترتيب: الصلاحيةُ والشركات (`MirrorScope`)، ثم أمعلومٌ الرقمُ أصلاً (الحداثة)، ثم العملة، ثم الجمع، ثم المقارنة.
 * وعملةُ العرض: عملةُ الشركة في المصدر إن اتّفقت مصادرُها، وإلا عملةُ أساس Hub؛ وما خالفها يُحوَّل بسعر يومه
 * أو يصير الرقمُ «غير متاح». لا جمعَ لعملتين.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/{AnalyticsQuery,ComparisonEngine,QueryEngine}.php
 */
final class SalesMetrics
{
    public static function compare(?User $u, SalesQuestion $q): SalesAnswer
    {
        $why = MirrorScope::denied($u);
        if ($why !== null || ! hub_can($u, MetricRegistry::get($q->metric)->permission, 'v')) {
            return SalesAnswer::unavailable($q, Unavailable::NOT_PERMITTED, $why);
        }

        $sources = MirrorScope::sources($u, [$q->companyId]);

        return self::answer($q, $sources, MirrorScope::seesCustomers($u), RemovedSource::codeFor($u, $q->companyId, $sources, Unavailable::NO_SOURCE));
    }

    /** للعمل المجدول بلا مستخدم. الناتجُ لا يُعرض إلا على من يجتاز `MirrorScope` لهذه الشركة. */
    public static function compareForCompany(string $companyId, SalesQuestion $q): SalesAnswer
    {
        if ($companyId !== $q->companyId) throw new \InvalidArgumentException('شركةُ السؤال غيرُ الشركة المطلوبة');

        $sources = MirrorScope::forCompany($companyId);

        return self::answer($q, $sources, false, RemovedSource::code($companyId, $sources, Unavailable::NO_SOURCE));
    }

    /** @param Collection<int, OdooCompany> $sources @param string $none ما يُقال حين لا مصدر */
    private static function answer(SalesQuestion $q, Collection $sources, bool $customers, string $none): SalesAnswer
    {
        if ($sources->isEmpty()) return SalesAnswer::unavailable($q, $none);
        $def = MetricRegistry::get($q->metric);

        $w = self::window($q, $sources, $def);
        if ($w['stop'] !== null) return SalesAnswer::unavailable($q, $w['stop'], $w['detail'], $w['period'], $w['before'], $w['through']);
        if (($currency = self::currencyOf($sources)) === null) {
            return SalesAnswer::unavailable($q, Unavailable::CURRENCY_UNKNOWN, null, $w['period'], $w['before'], $w['through']);
        }

        $facts = new SalesFacts($def, $sources, $currency, new CurrencyConverter(new HubExchangeRates()), $q->within);
        $now = $facts->total($w['period']);
        $before = $w['before_known'] ? $facts->total($w['before']) : null;
        $mNow = self::metric($now);
        $mBefore = $before === null ? Metric::unavailable(Unavailable::BEFORE_COVERAGE, $w['detail']) : self::metric($before);
        $delta = Delta::between($mNow, $mBefore);
        $missing = $mNow->isAvailable() ? $mBefore : $mNow;

        $groups = [];
        $groupsReason = null;
        if ($q->by !== null && ! in_array($q->by, $def->dimensions, true)) {
            $groupsReason = Unavailable::DIMENSION_NOT_AVAILABLE;
        } elseif ($q->by === 'customer' && ! $customers) {
            $groupsReason = Unavailable::CUSTOMERS_HIDDEN;
        } elseif ($q->by !== null && $mNow->value !== null && $mBefore->value !== null) {
            $groups = self::groups($facts, $def, $q, $w['period'], $w['before'], $mNow->value, $mBefore->value);
        } elseif ($q->by !== null) {
            $groupsReason = $missing->reason;
        }

        return new SalesAnswer(
            state: $missing->reason ?? 'ok',
            reason: $missing->why(),
            question: $q,
            currency: $currency,
            current: $mNow->value?->toString(),
            previous: $mBefore->value?->toString(),
            delta: $delta->absolute?->toString(),
            pct: $delta->percent,
            pctReason: $delta->percentReason,
            direction: $delta->direction,
            groups: $groups,
            groupsReason: $groupsReason,
            period: $w['period'],
            comparable: $w['before'],
            completeThrough: $w['through'],
            partialDay: $w['partial'],
            notes: [...$w['notes'], ...self::conversionNotes($currency, $now, $before)],
            held: $w['held'],
        );
    }

    private static function metric(MoneySum $sum): Metric
    {
        return $sum->isComplete() ? Metric::ok($sum->total()) : Metric::unavailable(Unavailable::MISSING_EXCHANGE_RATE, $sum->missingInWords());
    }

    /** @return list<array<string, mixed>> */
    private static function groups(SalesFacts $facts, MetricDefinition $def, SalesQuestion $q, DateRange $period, DateRange $before, Money $totalNow, Money $totalBefore): array
    {
        $money = fn (array $sums) => array_map(fn (MoneySum $s) => $s->total(), $sums);
        $rows = ComparisonEngine::align($money($facts->groups($period, (string) $q->by)), $money($facts->groups($before, (string) $q->by)),
            $totalNow, $totalBefore, $q->limit, $def->additive);
        $names = $facts->labels((string) $q->by, array_column(array_filter($rows, fn ($r) => in_array($r['kind'], [ComparisonEngine::GROUP, ComparisonEngine::NONE], true)), 'key'));
        $fixed = [
            ComparisonEngine::OTHER => fn ($r) => 'غير ذلك (' . $r['count'] . ')',
            ComparisonEngine::DIFFERENCE => fn () => $def->key === MetricRegistry::INVOICED ? 'فرقٌ بين المستندات وبنودها' : 'فرقُ تقريب',
        ];

        return array_map(fn ($r) => ['key' => $r['key'], 'label' => isset($fixed[$r['kind']]) ? $fixed[$r['kind']]($r) : $names[$r['key']]] + $r, $rows);
    }

    /**
     * أمعلومةٌ الفترتان؟ ما لم يكتمل استيرادُه يُقصّ منه إلى آخرِ يومٍ كامل، ويُقصّ مثلُه من المقارنة ويُعلَن —
     * فلا يصير تأخّرُ الاستيراد هبوطاً في المبيعات.
     *
     * @param  Collection<int, OdooCompany>  $sources
     * @return array{stop: ?string, detail: ?string, period: DateRange, before: DateRange, before_known: bool, through: ?string, partial: bool, notes: list<string>, held: int}
     */
    private static function window(SalesQuestion $q, Collection $sources, MetricDefinition $def): array
    {
        $tz = (string) config('app.timezone');
        $through = null;
        $since = null;
        $complete = true;
        $held = 0;
        $absent = [];
        $unmatched = null;
        foreach ($def->entityGroups as $group) {
            $f = app(SourceFreshness::class)->for($sources, $group);
            array_push($absent, ...($f['absent'] ?? []));
            $held += (int) ($f['held'] ?? 0);
            $unmatched ??= $f['unmatched'] ?? null;
            if (($f['first_completed_at'] ?? null) === null || ($f['complete_through'] ?? null) === null) {
                $complete = false;
                continue;
            }
            $at = CarbonImmutable::parse($f['complete_through'], 'UTC')->setTimezone($tz);
            $through = $through === null || $at->lessThan($through) ? $at : $through;
            if (($f['since_day'] ?? null) !== null) $since = max($since ?? '', substr((string) $f['since_day'], 0, 10));
        }

        $period = $q->range;
        // `$period` بالمرجع: قد يُقصّ أدناه، والجوابُ يحمل المقصوص
        $out = function (?string $stop, ?string $detail = null, bool $known = true, array $notes = [], bool $partial = false) use (&$period, $q, $complete, $through, $held): array {
            return ['stop' => $stop, 'detail' => $detail, 'period' => $period, 'before' => $period->comparable($q->comparison), 'before_known' => $known,
                'through' => $complete ? $through?->toIso8601String() : null, 'partial' => $partial, 'notes' => $notes, 'held' => $held];
        };
        if ($absent !== []) return $out(Unavailable::NOT_INSTALLED, 'الناقص: ' . implode('، ', $absent));
        if (! $complete || $through === null) return $out(Unavailable::NEVER_SYNCED);

        $notes = $held > 0 ? ["صفوفٌ وصلت من المصدر ولم تُحفظ بعد ({$held})، فالرقمُ قد ينقصها."] : [];
        array_push($notes, ...MirrorFreshness::unmatchedNote($unmatched));
        $day = $through->toDateString();
        $partial = $period->to() === $day && $through->lessThan($through->endOfDay()->subMinutes(5));
        if ($period->to() > $day) {
            $last = $through->subDay()->toDateString();
            if ($last < $period->from()) return $out(Unavailable::SOURCE_BEHIND, 'آخرُ يومٍ مكتمل: ' . $last);
            $period = $period->until($last);
            $notes[] = "المستوردُ كاملاً حتى {$last}، فقُصّت الفترتان عنده.";
        } elseif ($partial) {
            $notes[] = "يومُ {$day} غيرُ مكتمل: المستوردُ منه حتى {$through->format('H:i')}، واليومُ المقابلُ له كامل.";
        }

        if ($since !== null && $since > $period->from()) return $out(Unavailable::BEFORE_COVERAGE, "أوّلُ مستندٍ مستورد يومُه {$since}");
        $before = $period->comparable($q->comparison);
        if (($length = $period->lengthNote($before)) !== null) $notes[] = $length;
        $known = $since === null || $since <= $before->from();

        return $out(null, $known ? null : "فترةُ المقارنة تبدأ {$before->from()} وأوّلُ مستندٍ مستورد يومُه {$since}", $known, $notes, $partial);
    }

    /** @param Collection<int, OdooCompany> $sources */
    public static function currencyOf(Collection $sources): ?string
    {
        $codes = $sources->pluck('currency_code')->map(fn ($c) => CurrencyCode::iso($c))->unique()->values();
        if ($codes->contains(null)) return null;

        return $codes->count() === 1 ? $codes[0] : CurrencyCode::iso(Currency::base());
    }

    /** @return list<string> */
    private static function conversionNotes(string $currency, ?MoneySum ...$sums): array
    {
        $ages = array_filter(array_map(fn (?MoneySum $s) => $s?->hasConversions() ? $s->oldestRateAgeDays() : null, $sums), fn ($a) => $a !== null);
        if ($ages === []) return [];
        $age = max($ages);

        return ["مستنداتٌ بعملةٍ أخرى حُوّلت إلى {$currency} بسعر يومها من أسعار الصرف في Hub" . ($age > 0 ? '، وأقدمُ سعرٍ استُعمل عمرُه يومَ المستند ' . DateRange::daysInWords($age) . '.' : '.')];
    }
}
