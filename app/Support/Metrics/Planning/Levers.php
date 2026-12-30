<?php

namespace App\Support\Metrics\Planning;

use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Platform\Counted;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;

/**
 * مقابضُ «ماذا لو»: كميّةُ المبيعات، والسعر، وتأخّرُ التحصيل، ومصروفٌ جديد. وما ليس هنا لا يُجرَّب: لا يُفترض أثرٌ لم يُحسب.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/WhatIf/{Lever,ScenarioDefinition}.php
 */
final readonly class Levers
{
    public const MAX_PERCENT = 90;
    public const MAX_DELAY = 90;

    /** المقبضُ ⇒ [اسمُه، ما يفترضه] */
    public const ALL = [
        'sales' => ['كمية المبيعات', 'تتبدّل بهذه النسبة من الغد، ومعها تكلفتُها. وما بيع لا يتبدّل'],
        'price' => ['السعر', 'يتبدّل بهذه النسبة من الغد، والكميّةُ والتكلفةُ على حالهما. ولا يُحسب من يترك الشراءَ لغلاء السعر'],
        'delay' => ['تأخر التحصيل', 'كلُّ ما ننتظر تحصيلَه يتأخّر هذه الأيّام، القائمُ والقادم'],
        'expense' => ['مصروف جديد', 'يخرج نقداً كلَّ شهرٍ في اليوم نفسِه، أو مرّةً واحدة'],
    ];

    private function __construct(public BigDecimal $sales, public BigDecimal $price, public int $delay, public BigDecimal $expense, public bool $monthly)
    {
    }

    public static function none(): self
    {
        return new self(BigDecimal::zero(), BigDecimal::zero(), 0, BigDecimal::zero(), true);
    }

    /**
     * @param  array<string, mixed>  $in  sales · price (نسبة)، delay (أيّام)، expense (مبلغ)، once
     *
     * @throws \InvalidArgumentException بنصٍّ يُعرض
     */
    public static function from(array $in): self
    {
        $num = function (string $k, string $name) use ($in): BigDecimal {
            $v = $in[$k] ?? null;
            if ($v === null || $v === '') return BigDecimal::zero();
            $v = is_scalar($v) ? str_replace(['٪', '%', ' ', '٬', ','], '', strtr((string) $v, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.', '−' => '-'])) : '';
            try {
                if (preg_match('/^[+-]?\d{1,12}(\.\d{1,3})?$/', $v) !== 1) throw new \InvalidArgumentException("اكتب {$name} رقماً، بثلاث منازلَ عشريّةٍ على الأكثر");

                return BigDecimal::of($v);
            } catch (MathException) {
                throw new \InvalidArgumentException("اكتب {$name} رقماً");
            }
        };
        [$sales, $price, $delay, $expense] = [$num('sales', 'نسبةَ الكميّة'), $num('price', 'نسبةَ السعر'), $num('delay', 'أيّامَ التأخّر'), $num('expense', 'المصروف')];
        foreach ([$sales, $price] as $p) if ($p->abs()->isGreaterThan(self::MAX_PERCENT)) throw new \InvalidArgumentException('النسبةُ بين ' . -self::MAX_PERCENT . '% و' . self::MAX_PERCENT . '%');
        if ($delay->isNegative() || $delay->isGreaterThan(self::MAX_DELAY) || $delay->hasNonZeroFractionalPart()) throw new \InvalidArgumentException('التأخّرُ عددٌ صحيحٌ من الأيّام، من 0 إلى ' . self::MAX_DELAY);
        if ($expense->isNegative()) throw new \InvalidArgumentException('المصروفُ الجديد لا يكون سالباً');

        return new self($sales, $price, $delay->toInt(), $expense, ! filter_var($in['once'] ?? false, FILTER_VALIDATE_BOOL));
    }

    public function isZero(): bool
    {
        return $this->sales->isZero() && $this->price->isZero() && $this->delay === 0 && $this->expense->isZero();
    }

    /** مضاعفُ ما يُباع بعد اليوم: الكميّةُ والسعرُ معاً */
    public function onSales(): BigDecimal
    {
        return self::times($this->sales)->multipliedBy(self::times($this->price));
    }

    /** مضاعفُ التكلفة: الكميّةُ وحدَها */
    public function onCost(): BigDecimal
    {
        return self::times($this->sales);
    }

    private static function times(BigDecimal $percent): BigDecimal
    {
        return BigDecimal::one()->plus($percent->withPointMovedLeft(2));
    }

    /** @return array{sales: string, price: string, delay: int, expense: string, once: bool} */
    public function toArray(): array
    {
        $plain = fn (BigDecimal $v) => $v->isZero() ? '0' : (string) $v->strippedOfTrailingZeros();

        return ['sales' => $plain($this->sales), 'price' => $plain($this->price), 'delay' => $this->delay, 'expense' => $plain($this->expense), 'once' => ! $this->monthly];
    }

    /** جملةٌ لكلِّ مقبضٍ تحرّك، تُكتب بجانب الناتج @return list<string> */
    public function inWords(string $currency): array
    {
        $by = fn (BigDecimal $v) => ($v->isNegative() ? 'أقلُّ بنسبة ' : 'أكثرُ بنسبة ') . $v->abs()->strippedOfTrailingZeros() . '%';

        return array_values(array_filter([
            $this->sales->isZero() ? null : 'كميّةُ ما يُباع بعد اليوم ' . $by($this->sales) . '، وتكلفتُه مثلُها',
            $this->price->isZero() ? null : 'السعرُ بعد اليوم ' . $by($this->price) . '، والكميّةُ لا تتبدّل',
            $this->delay === 0 ? null : 'يتأخّر كلُّ تحصيلٍ ' . Counted::of($this->delay, 'day') . ' عمّا اعتدناه',
            $this->expense->isZero() ? null : 'مصروفٌ جديد ' . Money::of($this->expense, $currency)->forHumans() . ' ' . CurrencyCode::label($currency) . ($this->monthly ? ' كلَّ شهرٍ من الغد' : ' مرّةً واحدةً غداً'),
        ]));
    }
}
