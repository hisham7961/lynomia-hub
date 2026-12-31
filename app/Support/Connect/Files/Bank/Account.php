<?php

namespace App\Support\Connect\Files\Bank;

use App\Support\Fabric\Intake\Persons;

/**
 * رقمُ الحساب كما يُحفظ: بصمةٌ بمفتاح الشركة، وآخرُ أربعة أرقامٍ يعرفه بها شخص. والرقمُ نفسُه لا مكانَ له، وشركتان تسمّيان
 * الحسابَ نفسَه لا يجمعهما شيء.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Bank/Account.php
 */
final class Account
{
    private const LAST = 4;

    /** ما هو أقصرُ منها قد يقف في أيِّ مرجعٍ ومبلغ */
    private const LEAST_DIGITS = 7;

    public static function digest(Persons $persons, string $company, string $number): string
    {
        return $persons->ofText($company, "account of a bank\x1f" . strtoupper((string) preg_replace('/[\s.\/-]+/', '', $number)));
    }

    public static function hint(string $number): ?string
    {
        return ($last = substr((string) preg_replace('/\D/', '', $number), -self::LAST)) === '' ? null : $last;
    }

    /**
     * بمَ يُعرف الرقمُ حيث وقف في كلام البنك عن حركاته، كيفما فُصلت خاناتُه: كلُّه، أو ما يقوم منه بنفسه (رقمُ البنك ثم رقمُ
     * الحساب)، أو أرقامُه الأخيرةُ بلا أصفارٍ قبلها. وnull حيث هو أقصرُ من أن يُعرف.
     */
    public static function signs(string $number): ?string
    {
        $forms = [];
        foreach ([$number, ...(preg_split('/[\s\/]+/', $number) ?: [])] as $one) {
            $forms[] = $plain = (string) preg_replace('/[\s.\/-]+/', '', $one);
            if (preg_match('/[1-9]\d*$/D', $plain, $last) === 1) $forms[] = $last[0];
        }
        $forms = array_unique(array_filter($forms, static fn (string $one): bool => preg_match_all('/\d/', $one) >= self::LEAST_DIGITS));
        usort($forms, static fn (string $one, string $other): int => strlen($other) <=> strlen($one));

        return $forms === [] ? null : '/' . implode('|', array_map(static fn (string $one): string => implode('[\s.\/-]?', array_map(static fn (string $sign): string => preg_quote($sign, '/'), mb_str_split($one))), $forms)) . '/iu';
    }

    /** الكلامُ ولم يبقَ من رقم الحساب فيه إلا آخرُه. والمُبدَلُ واحدٌ في كلِّ مرّة، فيبقى رقمُ الحركة الذي يحمله رقماً لها */
    public static function without(string $said, string $signs): string
    {
        return preg_replace_callback($signs, static fn (array $found): string => '****' . self::hint($found[0]), $said) ?? $said;
    }
}
