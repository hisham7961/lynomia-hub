<?php

namespace App\Support\Insights\Strategy\Market;

use App\Models\Strategy\CompetitorItem;
use App\Models\Strategy\CompetitorPrice;
use App\Support\Money\CurrencyCode;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\MissingExchangeRateException;
use App\Support\Money\Money;
use App\Support\Platform\Counted;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * سعرُنا بجانب سعرهم على أساسٍ واحد: عملةٌ واحدة بسعر اليوم الذي رُئي فيه، والكميةُ التي قالها من ربط الصنفين،
 * والمدةُ نفسها. وما لا يمكن توحيدُه لا يُقارن، ويُقال لماذا، ويبقى السعرُ المسجل كما هو.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Comparable/ComparablePrices.php
 */
final class PriceBeside
{
    public const PERIODS = ['once' => 'مرة واحدة', 'month' => 'شهرياً', 'quarter' => 'كل ثلاثة أشهر', 'year' => 'سنوياً'];

    public const KINDS = ['list' => 'سعر معلن', 'offer' => 'عرض', 'from' => 'يبدأ من'];

    public const TAXES = ['unknown' => 'لم يُذكر', 'included' => 'شامل الضريبة', 'excluded' => 'قبل الضريبة'];

    private const MONTHS = ['month' => 1, 'quarter' => 3, 'year' => 12];

    /** بأقلَّ من هذا لا يُقال أين نقف بينهم */
    public const ENOUGH = 3;

    /** عمرُ السعر المعلن بالأيام: ما لم يره أحدٌ منذ أطولَ منه قديم */
    public static function maxAge(): int
    {
        return max(7, min(365, (int) setting('strategy.price_days', 45)));
    }

    /** عمرُه بالأيام في يوم */
    public static function age(CompetitorPrice $p, string $day): int
    {
        return (int) $p->seen_on->copy()->startOfDay()->diffInDays($day);
    }

    /** لماذا لا يقوم هذا السعرُ اليوم؟ null = قائم */
    public static function whyNot(CompetitorPrice $p, string $day): ?string
    {
        if ($p->ends_on !== null && $p->ends_on->toDateString() < $day) return 'انتهى ' . ($p->kind === 'offer' ? 'العرضُ' : 'سعرُهم') . ' في ' . $p->ends_on->toDateString();
        if ($p->starts_on !== null && $p->starts_on->toDateString() > $day) return 'يبدأ سعرُهم في ' . $p->starts_on->toDateString();
        $age = self::age($p, $day);

        return $age > self::maxAge() ? 'سعرٌ قديم، رُئي قبل ' . Counted::of($age, 'day') . ' وعمرُ السعر عندنا ' . Counted::of(self::maxAge(), 'day') : null;
    }

    /**
     * السعرُ الذي يُقرأ اليوم: ما رُئي في آخر يوم. والعرضُ القائمُ فيه قبل المعلن، لأنه ما يُطلب الآن.
     *
     * @param  iterable<CompetitorPrice>  $prices  الأحدثُ أولاً كما في `CompetitorItem::prices`
     */
    public static function current(iterable $prices, string $day): ?CompetitorPrice
    {
        $seen = [];
        foreach ($prices as $p) {
            if ($p->withdrawn_at !== null) continue;
            if ($seen !== [] && $seen[0]->seen_on->toDateString() !== $p->seen_on->toDateString()) break;
            $seen[] = $p;
        }
        foreach (['offer', 'list', 'from'] as $kind) foreach ($seen as $p) {
            if ($p->kind === $kind && ($kind !== 'offer' || self::whyNot($p, $day) === null)) return $p;
        }

        return $seen[0] ?? null;
    }

    /** بصمةُ الصنفين كما يراهما من يربطهما @return non-empty-string */
    public static function print(OurOffer $ours, CompetitorItem $item): string
    {
        return hash('sha256', json_encode([$ours->print(), self::theirPrint($item)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** ما يعرضه النموذجُ من صنفهم، ليُرفض ربطٌ على غير ما قُرئ */
    public static function theirPrint(CompetitorItem $item): string
    {
        return sha1(json_encode([$item->name, $item->size, $item->period, $item->country], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return array{ok: bool, why: list<string>, notes: list<string>, ours: ?Money, theirs: ?Money, percent: ?string}
     *     `theirs` سعرُهم لمثل كميتنا ومدتنا بعملتنا، و`percent` كم يزيد على سعرنا (الموجبُ أغلى)
     */
    public static function of(OurOffer $ours, CompetitorItem $item, ?CompetitorPrice $theirs, string $day, CurrencyConverter $fx): array
    {
        $why = $notes = [];
        if ($item->link_print !== self::print($ours, $item)) $why[] = 'تغيّر أحدُ الصنفين بعد ربطهما. أكّد الربطَ من جديد';
        if ($item->state === 'gone') $why[] = 'لم يعد معروضاً عندهم' . ($item->state_on ? ' منذ ' . $item->state_on->toDateString() : '');
        if ($ours->price === null) $why[] = (string) $ours->why;
        if ($theirs === null) $why[] = 'لم يُسجَّل له سعر';
        elseif (($not = self::whyNot($theirs, $day)) !== null) $why[] = $not;
        elseif ($theirs->kind === 'from') $why[] = 'سعرُهم «يبدأ من»، وليس سعرَ صنفٍ بعينه';
        [$ourMonths, $theirMonths] = [self::MONTHS[$ours->period ?? ''] ?? null, self::MONTHS[$item->period] ?? null];
        if ($ours->period === null) $why[] = 'لم تُكتب دورةُ سعرنا في سجله';
        elseif (($ourMonths === null) !== ($theirMonths === null)) $why[] = $ourMonths === null ? 'سعرُنا يُدفع مرةً وسعرُهم اشتراك' : 'سعرُنا اشتراكٌ وسعرُهم يُدفع مرة';
        if ($why !== [] || $theirs === null || $ours->price === null) return ['ok' => false, 'why' => $why, 'notes' => [], 'ours' => $ours->price, 'theirs' => null, 'percent' => null];

        $asked = Money::of($theirs->amount, $theirs->currency);
        $on = $theirs->seen_on->toDateString();
        try {
            $same = $fx->convert($asked, $ours->price->currency, $on)->amount;
        } catch (MissingExchangeRateException) {
            return ['ok' => false, 'why' => ["لا سعرَ صرفٍ مسجلاً بين {$asked->currency} و{$ours->price->currency} ليوم {$on}"], 'notes' => [], 'ours' => $ours->price, 'theirs' => null, 'percent' => null];
        }
        if ($asked->currency !== $ours->price->currency) {
            $old = (int) $fx->ageDays($asked->currency, $ours->price->currency, $on);
            $notes[] = 'حُوّل من ' . CurrencyCode::label($asked->currency) . ($old === 0 ? ' بسعر صرف يومه' : ' بسعر صرفٍ سُجّل قبله بـ' . Counted::of($old, 'day'));
        }
        if ($item->our_qty !== null && $item->their_qty !== null && ! BigDecimal::of($item->our_qty)->isEqualTo($item->their_qty)) {
            $same = $same->multipliedBy($item->our_qty)->dividedBy($item->their_qty, Money::SCALE + 6, RoundingMode::HalfUp);
            $notes[] = 'حُسب لمثل كميتنا: ' . self::plain($item->our_qty) . ' ' . $item->unit . '، وعبوتُهم ' . self::plain($item->their_qty) . ' ' . $item->unit;
        }
        if ($ourMonths !== null && $theirMonths !== null && $ourMonths !== $theirMonths) {
            $same = $same->multipliedBy($ourMonths)->dividedBy($theirMonths, Money::SCALE + 6, RoundingMode::HalfUp);
            $notes[] = 'سعرُهم ' . self::PERIODS[$item->period] . '، وحُسب ' . self::PERIODS[$ours->period];
        }
        if ($theirs->kind === 'offer') $notes[] = 'عرضٌ' . ($theirs->ends_on ? ' حتى ' . $theirs->ends_on->toDateString() : ' لم يُذكر متى ينتهي');
        if ($ours->per !== null && $ours->per !== 'ثابت') $notes[] = 'سعرُنا ' . $ours->per;
        $notes[] = ['unknown' => 'لم يُذكر إن كان سعرُهم شاملاً الضريبة', 'included' => 'سعرُهم شاملٌ الضريبة', 'excluded' => 'سعرُهم قبل الضريبة'][$theirs->tax] ?? '';
        $same = Money::of($same, $ours->price->currency);

        return ['ok' => true, 'why' => [], 'notes' => array_values(array_filter($notes)), 'ours' => $ours->price, 'theirs' => $same, 'percent' => self::percent($ours->price, $same)];
    }

    /** كم يبعد الثاني عن الأول بالمئة، بمنزلةٍ واحدة */
    public static function percent(Money $from, Money $to): ?string
    {
        return $from->isZero() ? null : self::plain((string) $to->minus($from)->amount->multipliedBy(100)->dividedBy($from->amount, 1, RoundingMode::HalfUp));
    }

    /**
     * أين الوسيطُ والأدنى والأعلى من أسعارٍ على أساسٍ واحد. أقلُّ من ثلاثةٍ لا وسيطَ لها.
     *
     * @param  list<Money>  $prices  بعملةٍ واحدة
     * @return array{count: int, middle: Money, low: Money, high: Money}|null
     */
    public static function among(array $prices): ?array
    {
        if (count($prices) < self::ENOUGH) return null;
        usort($prices, fn (Money $a, Money $b) => $a->amount->compareTo($b->amount));
        $n = count($prices);
        $half = intdiv($n, 2);
        $middle = $n % 2 === 1 ? $prices[$half] : Money::of($prices[$half - 1]->plus($prices[$half])->amount->dividedBy(2, Money::SCALE, RoundingMode::HalfUp), $prices[0]->currency);

        return ['count' => $n, 'middle' => $middle, 'low' => $prices[0], 'high' => $prices[$n - 1]];
    }

    /** 50.000 تُكتب 50 */
    public static function plain(string $n): string
    {
        return str_contains($n, '.') ? rtrim(rtrim($n, '0'), '.') : $n;
    }
}
