<?php

namespace App\Support\Fabric\Reconcile;

use Brick\Math\BigDecimal;
use stdClass;

/**
 * ما دُفع عن بيع: دفعاتُ من يُسمع أوّلاً، وما نقله غيرُه عنها، وما رُدّ منها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/WhatDiffers.php (`cases_paid` و`cases_behind` و`cases_back`)
 */
final class Paid
{
    /**
     * @param  list<stdClass>  $heard
     * @param  list<stdClass>  $behind  الدفعةُ نفسُها كما يذكرها غيرُه: لا تُجمع معها
     * @param  list<stdClass>  $refunds  ما رُدّ وتمّ
     */
    public function __construct(public readonly array $heard = [], public readonly array $behind = [], public readonly array $refunds = []) {}

    /** ما قُبض بهذه العملة. null = لا قبضَ */
    public function captured(string $currency): ?BigDecimal
    {
        return self::sum(array_map(static fn (stdClass $one): ?BigDecimal => self::amountIn($one, $currency), self::taken($this->heard)));
    }

    /** وما رُدّ منه: كما تقوله الدفعةُ أو كما تقوله المبالغُ المردودة، أكبرُهما */
    public function givenBack(string $currency): BigDecimal
    {
        $told = self::sum(array_map(static fn (stdClass $one): ?BigDecimal => $one->currency === $currency && $one->refunded !== null ? BigDecimal::of((string) $one->refunded) : null, $this->heard)) ?? BigDecimal::zero();
        $rows = self::sum(array_map(static fn (stdClass $one): ?BigDecimal => $one->currency === $currency ? BigDecimal::of((string) $one->amount) : null, $this->refunds)) ?? BigDecimal::zero();

        return BigDecimal::max($told, $rows);
    }

    /** كم دفعةً حُجز مبلغُها ولم يُقبض */
    public function authorised(): int
    {
        return count(array_filter($this->heard, static fn (stdClass $one): bool => $one->state === 'authorised'));
    }

    /** لماذا لا يُعرف كم قُبض بهذه العملة؟ null = يُعرف */
    public function blind(string $currency): ?string
    {
        foreach (self::taken($this->heard) as $one) {
            if (self::amountIn($one, $currency) === null) return $one->currency === $currency ? 'one_side_says_too_little' : 'two_currencies';
        }

        return null;
    }

    /** ما قاله غيرُ المسموع أكثرُ ممّا قاله هو: قد يكون أخذ الباقيَ أحدٌ ثالث */
    public function isMoreBehind(string $currency): bool
    {
        $behind = self::sum(array_map(static fn (stdClass $one): ?BigDecimal => self::amountIn($one, $currency), self::taken($this->behind)));

        return $behind !== null && $behind->isGreaterThan($this->captured($currency) ?? BigDecimal::zero());
    }

    /** أوّلُ يومٍ قُبض فيه */
    public function day(): ?string
    {
        $days = array_map(static fn (stdClass $one): string => substr((string) $one->on_day, 0, 10), self::taken($this->heard));

        return $days === [] ? null : min($days);
    }

    /** المقبوضُ منها بعملةٍ: بعملة الدفعة، أو بما دفعه العميلُ حيث قُبض كلُّه */
    public static function amountIn(stdClass $one, string $currency): ?BigDecimal
    {
        $captured = $one->captured ?? ($one->state === 'captured' ? $one->amount : null);
        if ($captured === null) return null;
        if ($one->currency === $currency) return BigDecimal::of((string) $captured);

        return $one->paid_currency === $currency && $one->paid_amount !== null && BigDecimal::of((string) $captured)->isEqualTo((string) $one->amount) ? BigDecimal::of((string) $one->paid_amount) : null;
    }

    /** @param list<stdClass> $charges @return list<stdClass> */
    private static function taken(array $charges): array
    {
        return array_values(array_filter($charges, static fn (stdClass $one): bool => in_array($one->state, ['captured', 'partly_captured'], true)));
    }

    /** @param list<?BigDecimal> $some */
    private static function sum(array $some): ?BigDecimal
    {
        $some = array_filter($some, static fn (?BigDecimal $one): bool => $one !== null);

        return $some === [] ? null : BigDecimal::sum(...array_values($some));
    }
}
