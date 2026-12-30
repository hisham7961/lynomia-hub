<?php

namespace App\Support\Money;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;

/**
 * مبلغٌ بعملةٍ، عشريٌّ تامّ. لا يقبل `float` من أيِّ باب، ولا يجمع عملتين، ولا يُقرَّب إلا عند العرض.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Money/Money.php
 */
final readonly class Money implements \JsonSerializable, \Stringable
{
    /** دقّةُ العمل = دقّةُ أعمدة المرآة؛ والتقريبُ لمنازل العملة مرّةً عند الحافّة */
    public const SCALE = 6;

    private function __construct(public BigDecimal $amount, public string $currency)
    {
    }

    public static function of(mixed $amount, string $currency): self
    {
        if (is_float($amount)) {
            throw new \InvalidArgumentException('لا يُبنى مبلغٌ من عددٍ عائم');
        }
        $iso = CurrencyCode::iso($currency) ?? throw new \InvalidArgumentException("رمزُ عملةٍ غيرُ معروف: «{$currency}»");
        try {
            $d = $amount instanceof BigDecimal ? $amount : BigDecimal::of((string) ($amount === null || $amount === '' ? '0' : $amount));
        } catch (MathException $e) {
            throw new \InvalidArgumentException('ليس مبلغاً عشريّاً', 0, $e);
        }

        return new self($d->toScale(self::SCALE, RoundingMode::HalfUp), $iso);
    }

    public static function zero(string $currency): self
    {
        return self::of('0', $currency);
    }

    public function plus(self $o): self
    {
        $this->same($o);

        return new self($this->amount->plus($o->amount), $this->currency);
    }

    public function minus(self $o): self
    {
        $this->same($o);

        return new self($this->amount->minus($o->amount), $this->currency);
    }

    public function negated(): self
    {
        return new self($this->amount->negated(), $this->currency);
    }

    public function isZero(): bool
    {
        return $this->amount->isZero();
    }

    public function rounded(): self
    {
        return new self($this->amount->toScale(CurrencyCode::decimals($this->currency), RoundingMode::HalfUp), $this->currency);
    }

    /** نصٌّ عشريّ بمنازل العملة — ما يخرج إلى الشاشة والواجهات */
    public function toString(): string
    {
        return (string) $this->rounded()->amount;
    }

    /** للعين: فواصلُ آلافٍ بلا مرورٍ بعددٍ عائم، والسالبُ بعلامة الطرح */
    public function forHumans(bool $signed = false): string
    {
        return self::group($this->toString(), $signed);
    }

    /** يُنسّق نصّاً عشريّاً جاهزاً */
    public static function group(string $decimal, bool $signed = false): string
    {
        $neg = str_starts_with($decimal, '-');
        [$int, $frac] = array_pad(explode('.', ltrim($decimal, '-+'), 2), 2, null);
        $out = strrev(implode(',', str_split(strrev($int), 3))) . ($frac !== null ? '.' . $frac : '');
        $isZero = trim($decimal, '-+0.') === '';

        return ($isZero ? '' : ($neg ? '−' : ($signed ? '+' : ''))) . $out;
    }

    public function jsonSerialize(): array
    {
        return ['amount' => $this->toString(), 'currency' => $this->currency, 'decimals' => CurrencyCode::decimals($this->currency)];
    }

    public function __toString(): string
    {
        return $this->toString() . ' ' . $this->currency;
    }

    private function same(self $o): void
    {
        if ($this->currency !== $o->currency) {
            throw new MixedCurrencyException("لا تُجمع {$this->currency} مع {$o->currency} بلا تحويل");
        }
    }
}
