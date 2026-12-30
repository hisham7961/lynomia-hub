<?php

namespace App\Support\Sources\Odoo;

/**
 * رمزُ البلد من اسمه الإنجليزيّ حين لا تعلن القاعدةُ `country_code`. وغيرُ المعروف null لا تخمين.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Sync/Support/CountryCodes.php
 */
final class CountryCodes
{
    private const MAP = [
        'kuwait' => 'KW',
        'united arab emirates' => 'AE',
        'saudi arabia' => 'SA',
        'qatar' => 'QA',
        'bahrain' => 'BH',
        'oman' => 'OM',
        'jordan' => 'JO',
        'lebanon' => 'LB',
        'egypt' => 'EG',
        'iraq' => 'IQ',
        'yemen' => 'YE',
        'syria' => 'SY',
        'turkey' => 'TR',
        'india' => 'IN',
        'pakistan' => 'PK',
        'bangladesh' => 'BD',
        'china' => 'CN',
        'united states' => 'US',
        'united states of america' => 'US',
        'united kingdom' => 'GB',
        'germany' => 'DE',
        'france' => 'FR',
        'italy' => 'IT',
        'spain' => 'ES',
        'netherlands' => 'NL',
        'belgium' => 'BE',
        'switzerland' => 'CH',
        'ireland' => 'IE',
        'poland' => 'PL',
        'japan' => 'JP',
        'south korea' => 'KR',
        'korea, republic of' => 'KR',
        'singapore' => 'SG',
        'malaysia' => 'MY',
        'indonesia' => 'ID',
        'thailand' => 'TH',
        'australia' => 'AU',
        'new zealand' => 'NZ',
        'canada' => 'CA',
        'brazil' => 'BR',
        'south africa' => 'ZA',
        'morocco' => 'MA',
        'tunisia' => 'TN',
        'algeria' => 'DZ',
        'libya' => 'LY',
        'sudan' => 'SD',
    ];

    public static function fromName(?string $name): ?string
    {
        return self::MAP[mb_strtolower(trim((string) $name))] ?? null;
    }
}
