<?php

namespace App\Support\Connect\Files\Written;

/**
 * كيف يكتب الجدولُ مبالغَه، وما هو كلٌّ منها.
 *
 * `1,250` ألفٌ ومئتان وخمسون عند بنك، وواحدٌ وربعٌ عند آخر، وبالدينار يقع الاثنان. أيُّهما يعنيه العمودُ يحسمه ما فيه من
 * غيره. وحيث لا يحسمه شيءٌ يُسأل من عنده الملفّ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Written/Amounts.php
 */
final class Amounts
{
    /** `1,234.50` */
    public const POINT = 'point';

    /** `1.234,50` */
    public const COMMA = 'comma';

    public const ALL = [self::POINT, self::COMMA];

    /** ما يقف بجانب رقمٍ مكانَ أحرف العملة الثلاثة */
    private const SIGN = '[$€£¥₹]|د\.ك|د\.إ|ر\.س|ج\.م';

    private const SIGNS = '/^(?:(' . self::SIGN . ')\.?)\s*|\s*(?:(' . self::SIGN . ')\.?)$/u';

    /** ما يعني منها عملةً واحدة */
    private const MEANS = ['€' => 'EUR', '£' => 'GBP', '₹' => 'INR', 'د.ك' => 'KWD', 'د.إ' => 'AED', 'ر.س' => 'SAR', 'ج.م' => 'EGP'];

    /** وما تستعمله عدّة: لا يقول شيئاً وحدَه، ولا يصحّ إلا مع واحدةٍ منها */
    private const USED_BY = [
        '$' => ['USD', 'AUD', 'CAD', 'NZD', 'SGD', 'HKD', 'TWD', 'MXN', 'ARS', 'CLP', 'COP', 'BRL', 'JMD', 'TTD', 'BSD', 'BBD', 'BMD', 'BZD', 'FJD', 'GYD', 'KYD', 'LRD', 'NAD', 'SRD', 'XCD', 'UYU', 'DOP'], '¥' => ['JPY', 'CNY'],
    ];

    /** أيصحّ ما وقف بجانب المبلغ مع هذه العملة: أحرفُها الثلاثة أو علامةٌ تستعملها */
    public static function goesWith(string $beside, string $currency): bool
    {
        return $beside === $currency || in_array($currency, self::USED_BY[$beside] ?? [], true);
    }

    /** علامةٌ تستعملها عملاتٌ عدّة، فلا تسمّي واحدة */
    public static function isOpen(string $beside): bool
    {
        return isset(self::USED_BY[$beside]);
    }

    /** @return array{0: ?string, 1: ?string} المبلغُ أرقاماً، وnull لما ليس مبلغاً، والعملةُ المكتوبةُ بجانبه أو علامةٌ {@see self::isOpen()} */
    public static function read(string $said, string $style): array
    {
        $said = Digits::of($said);

        // أكثرُ الخلايا رقمٌ وحدَه، وكلُّ ما يلي يتركه كما هو
        if (preg_match($style === self::POINT ? '/^(-?)(\d{1,18})(?:\.(\d{1,10}))?$/D' : '/^(-?)(\d{1,18})(?:,(\d{1,10}))?$/D', $said, $plain) === 1) {
            return [$plain[1] . (ltrim($plain[2], '0') ?: '0') . (isset($plain[3]) ? '.' . $plain[3] : ''), null];
        }

        $currency = null;
        if (preg_match('/^([A-Z]{3})\s*(?=[\d(.+-])|(?<=[\d).,])\s*([A-Z]{3})$/', $said, $beside) === 1) {
            $currency = $beside[1] !== '' ? $beside[1] : $beside[2];
            $said = trim(str_replace($currency, '', $said));
        }

        $sign = null;
        $without = static function (string $said) use (&$sign): string {
            return trim((string) preg_replace_callback(self::SIGNS, static function (array $found) use (&$sign): string {
                $sign ??= $found[1] !== '' ? $found[1] : $found[2];

                return '';
            }, $said));
        };
        $said = $without($said);
        // `٫` قبل الكسر و`٬` بين الآلاف، أيّاً كان ما تعنيه الأخريان هنا
        $said = strtr($said, $style === self::POINT ? ['٫' => '.', '٬' => ','] : ['٫' => ',', '٬' => '.']);
        $isLess = false;

        if (preg_match('/^\((.+)\)$/', $said, $inside) === 1 || preg_match('/^-\s*(.+)$/', $said, $inside) === 1 || preg_match('/^(.+?)\s*(?:-|DR|Dr|مدين)$/u', $said, $inside) === 1) {
            [$said, $isLess] = [$without(trim($inside[1])), true];
        } elseif (preg_match('/^\+\s*(.+)$/', $said, $inside) === 1 || preg_match('/^(.+?)\s*(?:CR|Cr|دائن)$/u', $said, $inside) === 1) {
            $said = $without(trim($inside[1]));
        }
        $currency ??= $sign === null ? null : self::MEANS[$sign] ?? $sign;

        [$whole, $decimals] = $style === self::POINT
            ? ['/^(\d{1,3}(?:[, \']\d{3})+|\d{1,18})(?:\.(\d{0,10}))?$/D', '/^\.(\d{1,10})$/D']
            : ['/^(\d{1,3}(?:[. \']\d{3})+|\d{1,18})(?:,(\d{0,10}))?$/D', '/^,(\d{1,10})$/D'];
        if (preg_match($whole, $said, $read) !== 1) {
            if (preg_match($decimals, $said, $read) !== 1) return [null, $currency];
            $read = ['', '0', $read[1]];
        }

        $plain = ltrim(str_replace([',', '.', ' ', "'"], '', $read[1]), '0') ?: '0';
        $after = $read[2] ?? '';

        return [($isLess ? '-' : '') . $plain . ($after === '' ? '' : '.' . $after), $currency];
    }

    /**
     * بأيِّ الطرق يُقرأ عمود، وهل يفرق أيُّها.
     *
     * @param  iterable<string>  $said
     * @return array{fits: list<string>, asks: bool} `asks` حيث يصحّ أكثرُ من واحدةٍ وتقول مبالغَ مختلفة
     */
    public static function waysOf(iterable $said): array
    {
        $ways = self::ways();
        foreach ($said as $one) $ways->hear($one);

        return $ways->told();
    }

    public static function ways(): WaysOf
    {
        return new WaysOf(self::ALL, static fn (string $one, string $style): ?string => self::read($one, $style)[0]);
    }
}
