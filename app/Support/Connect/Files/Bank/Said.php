<?php

namespace App\Support\Connect\Files\Bank;

use Brick\Math\BigDecimal;

/**
 * ما يقوله كشفُ بنكٍ بالكلمات نفسِها أيّاً كانت صيغتُه.
 *
 * - `account`: `number` كما يكتبه البنك، `is_card`، `currency`، `statement` (رقمُ الكشف)، `from`، `to`، `made_at`، `is_first` و`is_whole` (false حيث يقول إنّ شيئاً منه قبله أو بعده، وnull حيث يقولهما رصيداه)، `page` (رقمُ الورقة منه)، `is_notice` (true حيث لا يذكر إلا ما هو عنه)
 * - `balance`: `when` opening · closing · interim، `kind` booked · available، `amount` بإشارته، `currency`، `on`، `at`، `is_inside` (true حيث تسبقه ورقةٌ من الكشف نفسِه أو تتبعه)
 * - `entry`: `state` pending · booked، `booked_on`، `value_on`، `amount` بإشارته، `currency`، `kind`، `number` (رقمُ البنك، وnull حيث لا يعطي)، `reference`، `about`، `other_side`، `fee`،
 *   `original_amount`، `original_currency`، `rate`، `is_reversal`، `instead_of` (رقمُ التي تحلّ محلَّها)، `takes_back` (لا تقول إلا إنّ أخرى لم تكن)، `parts`، `parts_fit`، و`is_turned` حيث يقول اسمُها غيرَ إشارتها،
 *   و`placed` (`booked_on` و`value_on`، و`on` لرصيد) لحظاتٌ قيلت منطقتُها بجانبها، فيومُها بمنطقة المصدر
 * - `left`: ما ليس حركةً، و`why`
 * - `refused`: حركةٌ لا تُقرأ، `why` و`field`
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Bank/Said.php
 */
final class Said
{
    public const ACCOUNT = 'account';

    public const BALANCE = 'balance';

    public const ENTRY = 'entry';

    public const LEFT = 'left';

    public const REFUSED = 'refused';

    /** كم يُحفظ ممّا يكتبه البنكُ عن حركة */
    private const LONGEST_ABOUT = 1000;

    /** @return array<string, mixed> */
    public static function refused(string $field, string $why): array
    {
        return ['what' => self::REFUSED, 'field' => $field, 'why' => $why];
    }

    /**
     * مبلغٌ من هذه الصيغ: أرقامٌ وعلامةٌ واحدةٌ على الأكثر قبل الكسر، ولا علامةَ بين الآلاف.
     *
     * @param  int  $places  خاناتُ الكسر التي تُحفظ له. وما زاد لا يُقرَّب: ليس مبلغاً يُقرأ
     */
    public static function amount(string $said, string $marks = '.', int $places = 6): ?string
    {
        $said = trim($said);

        return preg_match('/^[+-]?(?=[.,]?\d)\d{0,18}(?:[' . preg_quote($marks, '/') . ']\d{0,' . $places . '})?$/D', $said) === 1
            ? (string) BigDecimal::of(rtrim(str_replace(',', '.', ltrim($said, '+')), '.'))
            : null;
    }

    public static function minus(string $amount): string
    {
        return (string) BigDecimal::of($amount)->negated();
    }

    /** يومٌ من ثمانية أرقام، أو null حيث لا يومَ كهذا */
    public static function day(string $digits): ?string
    {
        return preg_match('/^(\d{4})(\d{2})(\d{2})/', $digits, $day) === 1 && (int) $day[1] >= 1970 && checkdate((int) $day[2], (int) $day[3], (int) $day[1])
            ? "{$day[1]}-{$day[2]}-{$day[3]}"
            : null;
    }

    /** @param  list<?string>  $parts */
    public static function about(array $parts): ?string
    {
        $said = trim((string) preg_replace('/\s+/u', ' ', implode(' ', array_unique(array_filter($parts, static fn (?string $part): bool => $part !== null && trim($part) !== '')))));

        return $said === '' ? null : mb_substr($said, 0, self::LONGEST_ABOUT);
    }

    /** وnull لما يكتبه البنكُ حيث لم يعطِ الدافعُ مرجعاً */
    public static function reference(?string $said): ?string
    {
        $said = trim((string) $said);

        return $said === '' || preg_match('/^(?:NOT ?PROVIDED|NONREF|NOREF|N\/?A|NULL|0+)$/i', $said) === 1 ? null : mb_substr($said, 0, 140);
    }
}
