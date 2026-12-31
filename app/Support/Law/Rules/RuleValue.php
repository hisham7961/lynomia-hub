<?php

namespace App\Support\Law\Rules;

use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Law\Countries;
use App\Support\Law\Facts\FactShape;
use App\Support\Platform\Digits;
use Brick\Math\BigDecimal;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Rules/RuleInputs.php (problemsWithValue)
 *
 * قيمةٌ في قاعدةٍ أو في سؤالها: نصٌّ دائماً، والرقمُ عشريٌّ لا عائم. وما لا يُقرأ يُردّ ولا يُصحَّح
 */
final class RuleValue
{
    public const TYPES = ['amount' => 'مبلغ', 'percent' => 'نسبة ٪', 'whole' => 'عدد صحيح', 'date' => 'تاريخ', 'yesno' => 'نعم أو لا', 'text' => 'نصّ أو رمز', 'country' => 'دولة', 'currency' => 'عملة', 'choice' => 'من قائمة'];

    public const ORDERED = ['amount', 'percent', 'whole', 'date'];

    public const YES_NO = ['yes' => 'نعم', 'no' => 'لا'];

    /** @param array<string, string> $choices @return ?string كما يُحفظ، أو null لما لا يصحّ */
    public static function read(string $type, string $typed, array $choices = []): ?string
    {
        $v = trim($typed);
        if (in_array($type, self::ORDERED, true)) $v = str_replace('٫', '.', Digits::latin($v));
        $d = in_array($type, ['amount', 'percent'], true) ? FactShape::decimal($v) : null;

        return match ($type) {
            'amount', 'percent' => $d === null ? null : FactShape::plain($d),
            'whole' => preg_match('/^\d{1,12}$/D', $v) === 1 ? (ltrim($v, '0') ?: '0') : null,
            'date' => FactShape::isDay($v) ? $v : null,
            'yesno' => isset(self::YES_NO[$v]) ? $v : (array_search($v, self::YES_NO, true) ?: null),
            'country' => isset(Countries::NAMES[$v]) ? $v : Countries::code($v),
            'currency' => preg_match('/^[A-Z]{3}$/D', (string) CurrencyCode::iso($v)) === 1 ? CurrencyCode::iso($v) : null,
            'choice' => isset($choices[$v]) ? $v : (($k = array_search($v, $choices, true)) === false ? null : (string) $k),
            default => $v === '' || mb_strlen($v) > 300 ? null : $v,
        };
    }

    /** ‑1 أو 0 أو 1. والنصُّ يُساوى بلا فرقِ حالةٍ ولا رسمِ رقم، ولا يُرتَّب */
    public static function compare(string $type, string $a, string $b): int
    {
        return match (true) {
            in_array($type, ['amount', 'percent', 'whole'], true) => BigDecimal::of($a)->compareTo(BigDecimal::of($b)),
            $type === 'date' => strcmp($a, $b),
            default => self::plain($a) === self::plain($b) ? 0 : 1,
        };
    }

    /** @param array<string, string> $choices */
    public static function say(string $type, string $v, ?string $unit = null, array $choices = []): string
    {
        return match ($type) {
            'amount' => trim(Money::group($v) . ' ' . ($unit === null ? '' : CurrencyCode::label($unit))),
            'percent' => $v . '٪',
            'whole' => Money::group($v),
            'yesno' => self::YES_NO[$v] ?? $v,
            'country' => Countries::name($v) ?? $v,
            'currency' => CurrencyCode::label($v),
            'choice' => $choices[$v] ?? $v,
            default => $v,
        };
    }

    private static function plain(string $v): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower(Digits::latin($v))));
    }
}
