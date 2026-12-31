<?php

namespace App\Support\Research\Statistics;

/** البلدُ حقلٌ يكتبه الناسُ بحرّيّة. ما عُرف منه بيقينٍ له رمز، وما لم يُعرف لا يُخمَّن */
final class Countries
{
    private const NAMES = [
        'KW' => ['الكويت', 'دولة الكويت', 'kuwait'], 'SA' => ['السعودية', 'المملكة العربية السعودية', 'saudi arabia', 'ksa'], 'AE' => ['الإمارات', 'الإمارات العربية المتحدة', 'united arab emirates', 'uae'],
        'QA' => ['قطر', 'دولة قطر', 'qatar'], 'BH' => ['البحرين', 'مملكة البحرين', 'bahrain'], 'OM' => ['عُمان', 'عمان', 'سلطنة عمان', 'oman'], 'EG' => ['مصر', 'جمهورية مصر العربية', 'egypt'], 'JO' => ['الأردن', 'المملكة الأردنية الهاشمية', 'jordan'],
        'IQ' => ['العراق', 'iraq'], 'LB' => ['لبنان', 'lebanon'], 'SY' => ['سوريا', 'سورية', 'syria'], 'YE' => ['اليمن', 'yemen'], 'PS' => ['فلسطين', 'palestine'], 'TR' => ['تركيا', 'turkey', 'türkiye'], 'IR' => ['إيران', 'iran'],
        'MA' => ['المغرب', 'morocco'], 'DZ' => ['الجزائر', 'algeria'], 'TN' => ['تونس', 'tunisia'], 'LY' => ['ليبيا', 'libya'], 'SD' => ['السودان', 'sudan'], 'MR' => ['موريتانيا', 'mauritania'],
        'IN' => ['الهند', 'india'], 'PK' => ['باكستان', 'pakistan'], 'CN' => ['الصين', 'china'], 'MY' => ['ماليزيا', 'malaysia'], 'ID' => ['إندونيسيا', 'indonesia'], 'SG' => ['سنغافورة', 'singapore'],
        'GB' => ['بريطانيا', 'المملكة المتحدة', 'united kingdom', 'uk'], 'US' => ['أمريكا', 'الولايات المتحدة', 'الولايات المتحدة الأمريكية', 'united states', 'usa'], 'DE' => ['ألمانيا', 'germany'], 'FR' => ['فرنسا', 'france'], 'ES' => ['إسبانيا', 'spain'], 'IT' => ['إيطاليا', 'italy'],
    ];

    public static function code(?string $said): ?string
    {
        $said = hub_ar_norm(trim((string) $said));
        if ($said === '') return null;
        foreach (self::NAMES as $code => $names) foreach ($names as $n) if (hub_ar_norm($n) === $said) return $code;

        return null;
    }

    public static function name(string $code): string
    {
        return self::NAMES[$code][0] ?? $code;
    }
}
