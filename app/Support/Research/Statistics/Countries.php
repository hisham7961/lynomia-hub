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
        $said = mb_strtolower(hub_ar_norm(trim((string) $said)));
        if ($said === '') return null;
        foreach (self::NAMES as $code => $names) foreach ($names as $n) if (hub_ar_norm($n) === $said) return $code;

        return null;
    }

    /** أسماءٌ لها معنىً آخر في صفحة بيع: قُطرُ ماسورة، وعمّان الأردن، وصلاةُ المغرب. لا تُؤخذ بلداً إلا وفي السطر بلدٌ غيرُها */
    private const DOUBTFUL = ['قطر', 'عمان', 'المغرب', 'turkey', 'china', 'jordan', 'uk'];

    public static function isKnown(string $code): bool
    {
        return isset(self::NAMES[$code]);
    }

    /** البلادُ المذكورةُ بأسمائها في سطر، كلماتٍ كاملة @return list<string> */
    public static function named(string $line): array
    {
        static $by = null;
        if ($by === null) {
            $by = [];
            foreach (self::NAMES as $code => $names) foreach ($names as $n) $by[hub_ar_norm($n)] = $code;
            uksort($by, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));   // «المملكة المتحدة» قبل غيرها
        }
        if (trim($line) === '') return [];
        $sure = $doubt = [];
        $doubtful = array_map('hub_ar_norm', self::DOUBTFUL);
        // واوُ العطف ولامُ الجرّ وباؤه من الكلمة التي بعدها
        $re = '/(?<![\p{L}\p{N}])(?:و?[بلف]?)(' . implode('|', array_map(fn (string $n) => preg_quote($n, '/'), array_keys($by))) . ')(?![\p{L}\p{N}])/u';
        // «للسعودية» لامٌ دخلت على «السعودية» فسقطت ألفُها
        $line = (string) preg_replace('/(?<![\p{L}\p{N}])(و?)لل(?=\p{L})/u', '$1ال', mb_strtolower(hub_ar_norm($line)));
        preg_match_all($re, $line, $m);
        foreach ($m[1] as $n) in_array($n, $doubtful, true) ? $doubt[] = $by[$n] : $sure[] = $by[$n];

        return array_values(array_unique($sure === [] ? [] : [...$sure, ...$doubt]));
    }

    public static function name(string $code): string
    {
        return self::NAMES[$code][0] ?? $code;
    }
}
