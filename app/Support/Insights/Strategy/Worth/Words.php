<?php

namespace App\Support\Insights\Strategy\Worth;

use App\Support\Insights\Strategy\PlanStanding;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;

/** الرقمُ بوحدته كما يُقرأ، والفرقُ باتجاهه كلمةً: «أفضل بـ» و«أسوأ بـ»، فلا تُقرأ إشارةٌ سالبةٌ لما نقصانُه مكسب */
final class Words
{
    /** قيمةُ المقياس في يومها أو أيامها */
    public static function value(string $v, ?string $unit): string
    {
        $iso = CurrencyCode::iso($unit);
        $n = $iso !== null ? Money::of($v, $iso)->forHumans() : Money::group((string) PlanStanding::plain($v));
        // علامةُ السالب تبقى يسارَ رقمها في سطرٍ عربيّ
        if (str_starts_with($n, '−')) $n = "\u{200E}" . $n;

        return match (true) {
            $iso !== null => $n . ' ' . CurrencyCode::label($iso),
            self::isPercent($unit) => $n . '٪',
            blank($unit) => $n,
            default => $n . ' ' . $unit,
        };
    }

    /** فرقٌ موجبُه تحسّن */
    public static function change(string $amount, ?string $unit): string
    {
        $d = BigDecimal::of($amount);
        if ($d->isZero()) return 'بلا فرق';
        $n = (string) $d->abs();

        return ($d->isNegative() ? 'أسوأ بـ' : 'أفضل بـ') . (self::isPercent($unit) ? Money::group((string) PlanStanding::plain($n)) . ' نقطة مئوية' : self::value($n, $unit));
    }

    /** للكتابة في حقلٍ: بلا فواصلَ ولا وحدة */
    public static function plain(string $v): string
    {
        return (string) PlanStanding::plain($v);
    }

    private static function isPercent(?string $unit): bool
    {
        return in_array(trim((string) $unit), ['%', '٪'], true);
    }
}
