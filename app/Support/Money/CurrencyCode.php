<?php

namespace App\Support\Money;

/**
 * رمزُ العملة الواحد (ISO) لما تكتبه وحداتُ Hub نصّاً، وعددُ منازلها.
 *
 * «د.ك» و«KWD» خياران في Hub للعملة نفسِها، فمقارنتُهما نصّين تجعل الدينارَ عملتين (العيب H4).
 * و«ريال» لا يقول أيَّ ريال (سعوديّ أم قطريّ أم عُمانيّ): يبقى مجهولاً ولا يُخمَّن.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Money/CurrencyPrecision.php (بلا جدول العملات)
 */
final class CurrencyCode
{
    private const NAMES = [
        'د.ك' => 'KWD', 'د.ك.' => 'KWD', 'دك' => 'KWD', 'دينار كويتي' => 'KWD', 'الدينار الكويتي' => 'KWD', 'KD' => 'KWD',
        'دولار' => 'USD', 'دولار أمريكي' => 'USD', '$' => 'USD',
        'درهم' => 'AED', 'درهم إماراتي' => 'AED', 'د.إ' => 'AED',
        'يورو' => 'EUR', '€' => 'EUR',
        'ر.س' => 'SAR', 'ريال سعودي' => 'SAR',
        'ر.ق' => 'QAR', 'ريال قطري' => 'QAR',
        'ر.ع' => 'OMR', 'ريال عماني' => 'OMR',
        'د.ب' => 'BHD', 'دينار بحريني' => 'BHD',
        'ج.م' => 'EGP', 'جنيه مصري' => 'EGP',
    ];

    private const DECIMALS = [
        'KWD' => 3, 'BHD' => 3, 'OMR' => 3, 'JOD' => 3, 'TND' => 3, 'LYD' => 3, 'IQD' => 3,
        'JPY' => 0, 'KRW' => 0, 'VND' => 0, 'CLP' => 0, 'ISK' => 0,
    ];

    /** رمزُ ISO، أو null لما لا يُعرف أو يلتبس */
    public static function iso(?string $written): ?string
    {
        $w = trim((string) $written);
        if (isset(self::NAMES[$w])) return self::NAMES[$w];
        $up = strtoupper($w);
        if (isset(self::NAMES[$up])) return self::NAMES[$up];

        return preg_match('/^[A-Z]{3}$/', $up) === 1 ? $up : null;
    }

    public static function decimals(string $iso): int
    {
        return self::DECIMALS[strtoupper($iso)] ?? 2;
    }

    /** ما يُكتب بجانب الرقم: رمزُ الدينار كما يعرفه أهلُه، وغيرُه برمزه */
    public static function label(string $iso): string
    {
        return strtoupper($iso) === 'KWD' ? 'د.ك' : strtoupper($iso);
    }
}
