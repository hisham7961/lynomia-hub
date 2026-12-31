<?php

namespace App\Support\Reports\Charts;

use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * **أشياءُ على الأسابيع نفسِها، لكلٍّ رسمُه الصغير، وكلُّها بمقياسٍ واحد**: فعمودٌ نصفُ طول عمودٍ نصفُ مبلغه، في أيِّ رسمٍ كان.
 * والمقياسُ لعملةٍ واحدة: ما كان بعملةٍ أخرى فله صفٌّ وحدَه بمقياسه.
 *
 * والأسبوعُ سبعةُ أيّامٍ تنتهي بآخر يومٍ عُرف. ويومٌ واحدٌ مجهولٌ فيه يجعله مجهولاً: مجموعُ ستّة أيّامٍ يبدو هبوطاً.
 *
 * الأصل: premier-dash bcbd06372 backend/resources/js/components/charts/SmallMultiples.vue
 */
final class SideBySide
{
    /**
     * @param  list<array{key: string, name: string, days: array<string, ?BigDecimal>, from: string, to: string, currency: string}>  $items  كلُّها بالمدى نفسِه
     * @return array{weeks: list<array{from: string, to: string}>, sets: list<array{currency: string, items: list<array<string, mixed>>}>}|null  null = ما يُقارَن أقلُّ من اثنين
     */
    public static function of(array $items): ?array
    {
        if (count($items) < 2) return null;
        // آخرُ يومٍ عُرف لأيٍّ منها، ثمّ أسابيعُ تامّةٌ إلى الوراء: أسبوعٌ لم يُستورد بعدُ لأحدٍ لا يُرسم مجهولاً
        $to = max(array_map(fn (array $x) => (string) array_key_last(array_filter($x['days'], fn (?BigDecimal $v) => $v !== null)), $items));
        if ($to === '') return null;
        $weeks = [];
        for ($d = CarbonImmutable::parse($to, 'UTC'); ($from = $d->subDays(6)->toDateString()) >= $items[0]['from']; $d = $d->subDays(7)) array_unshift($weeks, ['from' => $from, 'to' => $d->toDateString()]);
        if ($weeks === []) return null;
        $sets = $top = [];
        foreach ($items as $x) {
            $sums = array_map(fn (array $w) => self::week($x['days'], $w), $weeks);
            foreach ($sums as $v) if ($v !== null && $v->isGreaterThan($top[$x['currency']] ?? BigDecimal::zero())) $top[$x['currency']] = $v;
            $sets[$x['currency']][] = ['key' => $x['key'], 'name' => $x['name'], 'sums' => $sums];
        }

        return ['weeks' => $weeks, 'sets' => array_map(fn (string $c, array $rows) => ['currency' => $c, 'items' => array_map(fn (array $x) => ['key' => $x['key'], 'name' => $x['name'],
            'bars' => array_map(fn (?BigDecimal $v) => ['value' => $v === null ? null : Money::of($v, $c)->toString(), 'tall' => $v === null ? null : self::tall($v, $top[$c] ?? null)], $x['sums'])], $rows)], array_keys($sets), $sets)];
    }

    /** @param array<string, ?BigDecimal> $days @param array{from: string, to: string} $w */
    private static function week(array $days, array $w): ?BigDecimal
    {
        $sum = BigDecimal::zero();
        for ($d = CarbonImmutable::parse($w['from'], 'UTC'); $d->toDateString() <= $w['to']; $d = $d->addDay()) {
            if (($v = $days[$d->toDateString()] ?? null) === null) return null;
            $sum = $sum->plus($v);
        }

        return $sum;
    }

    /** أقصرُ عمود: أسبوعٌ بيع فيه شيءٌ لا يبدو خالياً */
    private const LEAST = '4';

    /** مئويّةٌ من أكبر أسبوع. وما دون الصفر (المرتجعُ أكثر) بلا عمود، ومبلغُه مكتوبٌ بإشارته */
    private static function tall(BigDecimal $v, ?BigDecimal $top): string
    {
        return $top === null || ! $v->isPositive() ? '0' : (string) BigDecimal::max(self::LEAST, $v->multipliedBy(100)->dividedBy($top, 1, RoundingMode::HalfUp));
    }
}
