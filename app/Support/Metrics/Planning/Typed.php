<?php

namespace App\Support\Metrics\Planning;

use Brick\Math\BigDecimal;

/**
 * رقمٌ كُتب في خانة، بأرقامٍ عربيّةٍ أو لاتينيّة. والفاصلةُ للآلاف في موضعها وحدَه: «1,500» ألفٌ وخمسمئة، و«1,5» لا يُعرف أواحدٌ ونصفٌ
 * هو أم خمسةَ عشر، فيُردّ ولا يُخمَّن.
 */
final class Typed
{
    /** ثلاثُ منازلَ عشريّةٍ على الأكثر. null = ليس رقماً */
    public static function number(mixed $written): ?BigDecimal
    {
        $v = is_scalar($written) ? strtr(trim((string) $written), ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.', '−' => '-', '٬' => ',', ' ' => ',']) : '';

        return preg_match('/^[+-]?(?:\d{1,12}|\d{1,3}(?:,\d{3}){1,3})(?:\.\d{1,3})?$/', $v) === 1 ? BigDecimal::of(str_replace(',', '', $v)) : null;
    }
}
