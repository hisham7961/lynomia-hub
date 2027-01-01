<?php

namespace App\Support\Research\Statistics;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Research/Statistics/WorldBank.php
 *
 * واجهةُ البنك الدولي المفتوحة: عنوانٌ واحدٌ لبلدٍ ومؤشّر، بلا مفتاح. جوابُها جزآن: متى حُدّثت، وصفٌّ لكلِّ سنة. وسنةٌ بلا رقمٍ
 * سنةٌ لا رقمَ لأحدٍ فيها، فلا تُكتب صفراً.
 */
final class WorldBank
{
    public const HOST = 'api.worldbank.org';

    public const NAME = 'البنك الدولي';

    private const YEARS = 15;

    /** اسمُه عندنا ⇒ [رمزُه هناك، ما هو، وحدتُه] */
    public const SERIES = [
        'population' => ['SP.POP.TOTL', 'عدد السكان', 'people'],
        'urban_share' => ['SP.URB.TOTL.IN.ZS', 'سكان المدن من كل السكان', 'percent'],
        'economy' => ['NY.GDP.MKTP.CD', 'الناتج المحلي', 'usd'],
        'income_per_head' => ['NY.GDP.PCAP.CD', 'نصيب الفرد من الناتج', 'usd'],
        'economy_growth' => ['NY.GDP.MKTP.KD.ZG', 'نمو الاقتصاد في السنة', 'percent'],
        'inflation' => ['FP.CPI.TOTL.ZG', 'ارتفاع أسعار المستهلك في السنة', 'percent'],
        'household_spending' => ['NE.CON.PRVT.CD', 'إنفاق الأسر', 'usd'],
        'internet_users' => ['IT.NET.USER.ZS', 'من يستعمل الإنترنت من السكان', 'percent'],
        'mobile_lines' => ['IT.CEL.SETS.P2', 'خطوط الجوال', 'per_hundred'],
        'logistics_index' => ['LP.LPI.OVRL.XQ', 'مؤشر الشحن والتخليص', 'index'],
    ];

    public static function address(string $series, string $country): string
    {
        return 'https://' . self::HOST . '/v2/country/' . $country . '/indicator/' . self::SERIES[$series][0] . '?format=json&mrv=' . self::YEARS . '&per_page=100';
    }

    /**
     * `null` = ليس جواباً من هذه الواجهة، أو جوابٌ عن بلدٍ أو مؤشّرٍ آخر.
     *
     * @return array{published: ?string, years: array<int, string>}|null
     */
    public static function read(string $text, string $series, string $country): ?array
    {
        // الأرقامُ كما أُرسلت: رقمٌ مرّ بكسرٍ ثنائيٍّ رقمٌ آخر
        $exact = (string) preg_replace('/("value"\s*:\s*)(-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)(?=\s*[,}])/', '$1"$2"', $text);
        $said = json_decode($exact, true, 16);
        // وخطؤها قائمةٌ من جزءٍ واحدٍ فيه `message`
        if (! is_array($said) || ! array_is_list($said) || count($said) < 2 || ! is_array($said[0]) || isset($said[0]['message']) || ! ($said[1] === null || is_array($said[1]))) return null;
        $years = [];
        foreach ($said[1] ?? [] as $row) {
            if (! is_array($row) || ($row['indicator']['id'] ?? null) !== self::SERIES[$series][0] || ($row['country']['id'] ?? null) !== $country) return null;
            $year = (string) ($row['date'] ?? '');
            $number = self::number($row['value'] ?? null);
            if ($number !== null && preg_match('/^(19|20)\d{2}$/', $year)) $years[(int) $year] = $number;
        }
        krsort($years);
        $day = $said[0]['lastupdated'] ?? null;

        return ['published' => is_string($day) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $day : null, 'years' => $years];
    }

    private static function number(mixed $said): ?string
    {
        if (! is_string($said) || preg_match('/^-?\d{1,24}(?:\.\d{1,40})?(?:[eE][+-]?\d{1,2})?$/', $said) !== 1) return null;
        $n = BigDecimal::of($said)->toScale(6, RoundingMode::HALF_UP);

        return $n->abs()->isGreaterThanOrEqualTo('1000000000000000000000000') ? null : (string) $n;
    }
}
