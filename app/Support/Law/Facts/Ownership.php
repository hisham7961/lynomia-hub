<?php

namespace App\Support\Law\Facts;

use App\Models\LegalEntityFact;
use App\Support\Platform\Digits;
use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Profile/OwnershipRegister.php
 *
 * سجلُّ الملاك في يوم: لكلِّ فئةٍ من الحصص مجموعُها وما لا يُعرف منها. لا يُكمل الناقصَ ولا يقسمه على من عُرف
 */
final class Ownership
{
    public const STATES = ['unknown' => 'لا يُعرف مالكٌ', 'incomplete' => 'بعضُ الملكية غيرُ معروف', 'complete' => 'اكتملت', 'over' => 'مجموعُها فوق المئة'];

    /**
     * @param  Collection<int, LegalEntityFact>  $holdings  حصصُ ذلك اليوم
     * @return array{state: string, classes: list<array{class: string, state: string, total: string, left: ?string, holders: list<LegalEntityFact>}>}
     */
    public static function of(Collection $holdings): array
    {
        $classes = [];
        foreach ($holdings->groupBy(fn (LegalEntityFact $f) => self::class($f->said())) as $rows) {
            $total = self::sum($rows);
            $left = BigDecimal::of(100)->minus($total);
            $classes[] = ['class' => trim(Arr::first($rows->all())?->said()['share_class'] ?? ''), 'state' => $left->isNegative() ? 'over' : ($left->isZero() ? 'complete' : 'incomplete'),
                'total' => FactShape::plain($total), 'left' => $left->isPositive() ? FactShape::plain($left) : null,
                // الأكبرُ أولاً، ثم الأقدمُ كتابةً
                'holders' => $rows->sort(fn (LegalEntityFact $a, LegalEntityFact $b) => self::share($b)->compareTo(self::share($a)) ?: [(string) $a->created_at, $a->id] <=> [(string) $b->created_at, $b->id])->values()->all()];
        }
        usort($classes, fn (array $a, array $b) => $a['class'] <=> $b['class']);
        $states = array_column($classes, 'state');

        return ['state' => $classes === [] ? 'unknown' : (in_array('over', $states, true) ? 'over' : (in_array('incomplete', $states, true) ? 'incomplete' : 'complete')), 'classes' => $classes];
    }

    /**
     * أوّلُ يومٍ يتجاوز فيه مجموعُ الفئة المئة، إن دخلت هذه الحصةُ من يومٍ إلى يوم. المجموعُ لا يعلو إلا يومَ تبدأ حصّة.
     *
     * @param  Collection<int, LegalEntityFact>  $all  كلُّ حصص الكيان، في كلِّ أيّامه
     * @param  array<string, string>  $value
     * @param  list<string>  $without  ما يُصحَّح، فلا يُعدّ في يوم
     * @param  array<string, string>  $endingOn  ما تنهيه هذه: المعرّف ⇒ آخرُ أيّامه
     * @return array{day: string, total: string}|null
     */
    public static function over(Collection $all, array $value, string $from, ?string $to, array $without = [], array $endingOn = []): ?array
    {
        $class = self::class($value);
        $rest = $all->reject(fn (LegalEntityFact $f) => in_array($f->id, $without, true) || self::class($f->said()) !== $class)
            ->map(fn (LegalEntityFact $f) => ['from' => $f->from(), 'to' => min(array_filter([$f->to(), $endingOn[$f->id] ?? null])  ?: ['9999-12-31']), 'share' => self::share($f)]);
        $days = $rest->pluck('from')->filter(fn (string $d) => $d > $from && ($to === null || $d <= $to))->push($from)->unique()->sort();
        foreach ($days as $day) {
            $sum = BigDecimal::of($value['percentage'] ?? '0');
            foreach ($rest as $r) if ($r['from'] <= $day && $r['to'] >= $day) $sum = $sum->plus($r['share']);
            if ($sum->isGreaterThan(100)) return ['day' => $day, 'total' => FactShape::plain($sum)];
        }

        return null;
    }

    /** @param iterable<LegalEntityFact> $rows */
    public static function sum(iterable $rows): BigDecimal
    {
        $sum = BigDecimal::zero();
        foreach ($rows as $f) $sum = $sum->plus(self::share($f));

        return $sum;
    }

    public static function share(LegalEntityFact $f): BigDecimal
    {
        return FactShape::decimal($f->said()['percentage'] ?? null) ?? BigDecimal::zero();
    }

    /** أهما مالكٌ واحد؟ بكيانه عندنا، ثم برقم هويّته. والاسمُ لا يكفي @param array<string, string> $a @param array<string, string> $b */
    public static function isSameHolder(array $a, array $b): bool
    {
        return self::meets($a, $b) === true;
    }

    /** أيُعرف أنهما اثنان؟ كيانان أو رقمان مختلفان @param array<string, string> $a @param array<string, string> $b */
    public static function isAnotherHolder(array $a, array $b): bool
    {
        return self::meets($a, $b) === false;
    }

    /** @param array<string, string> $a @param array<string, string> $b @return ?bool فراغٌ: ليس عليهما ما يُقابَل به */
    private static function meets(array $a, array $b): ?bool
    {
        foreach (['holder_entity_id', 'identifier'] as $k) if (($x = self::mark($a, $k)) !== '' && ($y = self::mark($b, $k)) !== '') return $x === $y;

        return null;
    }

    /** الرقمُ كما يُقابَل: بأرقامٍ لاتينيّةٍ وبلا مسافات. وما لا رقمَ فيه («لا يوجد»، «—») ليس هويّة @param array<string, string> $v */
    private static function mark(array $v, string $k): string
    {
        $x = mb_strtolower((string) preg_replace('/[\s\p{Cf}]+/u', '', Digits::latin((string) ($v[$k] ?? ''))));

        return preg_match('/[1-9]/', $x) === 1 ? $x : '';
    }

    /** @param array<string, string> $v */
    public static function class(array $v): string
    {
        return mb_strtolower(trim($v['share_class'] ?? ''));
    }
}
