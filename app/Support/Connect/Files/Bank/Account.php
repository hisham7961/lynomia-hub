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

    public static function digest(Persons $persons, string $company, string $number): string
    {
        return $persons->ofText($company, "account of a bank\x1f" . strtoupper((string) preg_replace('/[\s.\/-]+/', '', $number)));
    }

    public static function hint(string $number): ?string
    {
        return ($last = substr((string) preg_replace('/\D/', '', $number), -self::LAST)) === '' ? null : $last;
    }
}
