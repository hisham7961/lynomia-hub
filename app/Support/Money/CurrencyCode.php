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
    /** المفاتيحُ بصيغة `bare()`: بلا نقاطٍ ولا فراغاتٍ ولا تطويل */
    private const NAMES = [
        'دك' => 'KWD', 'ديناركويتي' => 'KWD', 'الدينارالكويتي' => 'KWD', 'KD' => 'KWD',
        'دولار' => 'USD', 'دولارأمريكي' => 'USD', '$' => 'USD',
        'درهم' => 'AED', 'درهمإماراتي' => 'AED', 'دإ' => 'AED',
        'يورو' => 'EUR', '€' => 'EUR',
        'رس' => 'SAR', 'ريالسعودي' => 'SAR',
        'رق' => 'QAR', 'ريالقطري' => 'QAR',
        'رع' => 'OMR', 'ريالعماني' => 'OMR',
        'دب' => 'BHD', 'ديناربحريني' => 'BHD',
        'دأ' => 'JOD', 'دينارأردني' => 'JOD',
        'جم' => 'EGP', 'جنيهمصري' => 'EGP',
    ];

    private const DECIMALS = [
        'KWD' => 3, 'BHD' => 3, 'OMR' => 3, 'JOD' => 3, 'TND' => 3, 'LYD' => 3, 'IQD' => 3,
        'JPY' => 0, 'KRW' => 0, 'VND' => 0, 'CLP' => 0, 'ISK' => 0,
    ];

    /** رمزُ ISO، أو null لما لا يُعرف أو يلتبس */
    public static function iso(?string $written): ?string
    {
        $w = self::bare($written);

        return self::NAMES[$w] ?? (preg_match('/^[A-Z]{3}$/', $w) === 1 ? $w : null);
    }

    /** الاسمُ للمقارنة: بلا نقاطٍ ولا فراغاتٍ ولا حالةِ أحرف */
    public static function bare(?string $written): string
    {
        return mb_strtoupper((string) preg_replace('/[\s.ـ\x{200e}\x{200f}]+/u', '', (string) $written), 'UTF-8');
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
