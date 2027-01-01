<?php

namespace App\Support\Metrics;

use App\Support\Money\Money;

/**
 * يقابل مجموعاتِ فترتين وينسب التغيّرَ إليها.
 *
 *  - تُقابَل المجموعاتُ **كلُّها** ثم يُقصّ العرض: فمن اشترى قليلاً سابقاً لا يُسمّى «جديداً» لأنه خارجَ القائمة.
 *  - ما ظهر في فترةٍ واحدة يبقى ظاهراً — المختفي أهمُّ ما تقوله المقارنة.
 *  - ما قُصّ يُجمع في «غير ذلك»، وما بقي بين مجموع الصفوف والرقم يُعلَن صفّاً — فالصفوفُ تساوي الرقمَ دائماً.
 *  - حصّةُ التغيّر = تغيّرُ المجموعة ÷ التغيّر الكلّيّ، للجمعيّ وحده وحين يكون الكلّيُّ غيرَ صفر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/ComparisonEngine.php
 */
final class ComparisonEngine
{
    public const GROUP = 'group';
    public const NONE = 'none';
    public const OTHER = 'other';
    public const DIFFERENCE = 'difference';

    /**
     * @param  array<string, Money>  $now     مفتاحُ المجموعة ⇒ مبلغُها
     * @param  array<string, Money>  $before
     * @return list<array{key: string, kind: string, count: int, present_in: string, current: string, previous: string, delta: string, share: ?string}>
     */
    public static function align(array $now, array $before, Money $totalNow, Money $totalBefore, int $limit, bool $additive = true): array
    {
        $totalNow = $totalNow->rounded();
        $totalBefore = $totalBefore->rounded();
        $zero = Money::zero($totalNow->currency)->rounded();
        $whole = $totalNow->minus($totalBefore)->amount;

        $pairs = [];
        foreach (array_unique([...array_keys($now), ...array_keys($before)]) as $key) {
            $c = isset($now[$key]) ? $now[$key]->rounded() : $zero;
            $p = isset($before[$key]) ? $before[$key]->rounded() : $zero;
            $pairs[(string) $key] = [$c, $p, $c->minus($p), isset($now[$key], $before[$key]) ? 'both' : (isset($now[$key]) ? 'current' : 'previous')];
        }
        $none = $pairs[SalesFacts::NONE] ?? null;
        unset($pairs[SalesFacts::NONE]);

        // الأكبرُ أثراً أوّلاً، ثم الأكبرُ حجماً، ثم المفتاح — ترتيبٌ حتميّ
        // وما يُقارَن به يُحسب مرّةً لكلِّ مجموعةٍ لا مع كلِّ مقارنة: عشراتُ الآلاف تُقارَن مئاتِ الآلاف
        $size = array_map(fn (array $x) => [$x[2]->amount->abs(), $x[0]->amount->abs()->plus($x[1]->amount->abs())], $pairs);
        uksort($pairs, fn ($a, $b) => $size[$b][0]->compareTo($size[$a][0]) ?: ($size[$b][1]->compareTo($size[$a][1]) ?: strcmp((string) $a, (string) $b)));

        $sumNow = $sumBefore = $zero;
        $row = function (string $key, string $kind, Money $c, Money $p, string $in, int $count = 1) use (&$sumNow, &$sumBefore, $whole, $additive) {
            $sumNow = $sumNow->plus($c);
            $sumBefore = $sumBefore->plus($p);
            $d = $c->minus($p);

            return ['key' => $key, 'kind' => $kind, 'count' => $count, 'present_in' => $in, 'current' => $c->toString(), 'previous' => $p->toString(),
                'delta' => $d->toString(), 'share' => $additive ? Delta::percentOf($d->amount, $whole, 1) : null];
        };

        $rows = [];
        foreach (array_slice($pairs, 0, $limit, true) as $key => [$c, $p, , $in]) $rows[] = $row((string) $key, self::GROUP, $c, $p, $in);
        if (($rest = array_slice($pairs, $limit, null, true)) !== []) {
            $c = $p = $zero;
            foreach ($rest as [$rc, $rp]) [$c, $p] = [$c->plus($rc), $p->plus($rp)];
            $rows[] = $row(self::OTHER, self::OTHER, $c, $p, 'both', count($rest));
        }
        if ($none !== null) $rows[] = $row(SalesFacts::NONE, self::NONE, $none[0], $none[1], $none[3]);

        [$c, $p] = [$totalNow->minus($sumNow), $totalBefore->minus($sumBefore)];
        if (! $c->isZero() || ! $p->isZero()) $rows[] = $row(self::DIFFERENCE, self::DIFFERENCE, $c, $p, 'both');

        return $rows;
    }
}
