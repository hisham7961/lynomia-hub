<?php

namespace App\Support\Connect\Files\Shapes;

use App\Support\Fabric\Datasets\Datasets;
use Brick\Math\BigDecimal;

/**
 * رقمٌ لصفٍّ لم يعطه مصدرُه رقماً: يُصنع ممّا يجعله هو، ومن موضعه بين ما يقول مثلَه. فيلتقي فيه كشفان يشتركان في أسبوع، أيُّهما
 * جاء أوّلاً وبأيِّ ترتيب.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Shapes/MadeKey.php
 */
final class MadeKey
{
    /** @param  array<string, mixed>  $values */
    public static function of(string $dataset, array $values): string
    {
        $parts = [];
        foreach (Shape::NATURAL[$dataset] as $field) $parts[] = self::plain($values[$field] ?? null, in_array(Datasets::get($dataset)->fields[$field]->type, ['money', 'decimal', 'quantity', 'rate'], true));

        // حيث لا مرجعَ فكلامُ البنك هو ما يميّز اثنتين في يوم
        if ($dataset === 'movements' && ($values['reference'] ?? null) === null) $parts[] = self::plain($values['about'] ?? null);

        return 'f:' . substr(hash('sha256', implode("\x1f", $parts)), 0, 40);
    }

    /**
     * رقمُ حركةٍ أعطى مصدرُها رقمَها لغيرها أيضاً: يميّزهما المبلغُ واليوم، أيُّهما جاء أوّلاً.
     *
     * @param  array<string, mixed>  $values
     */
    public static function apart(string $number, array $values): string
    {
        return mb_substr($number, 0, 150) . ':' . self::plain($values['amount'] ?? null, true) . ':' . ($values['booked_on'] ?? '');
    }

    public static function placed(string $made, int $place): string
    {
        return $place === 1 ? $made : $made . '#' . $place;
    }

    public static function isMade(string $key): bool
    {
        return preg_match('/^f:[0-9a-f]{40}(?:#\d+)?$/D', $key) === 1;
    }

    /** ما صُنع للصفّ، أيّاً كان موضعُه بين مثيلاته */
    public static function withoutItsPlace(string $key): string
    {
        return explode('#', $key, 2)[0];
    }

    private static function plain(mixed $value, bool $isAFigure = false): string
    {
        return match (true) {
            is_bool($value) => $value ? '1' : '0',
            // `12.50` في ملفٍّ و`12.5` في التالي مبلغٌ واحد
            $isAFigure && is_string($value) => (string) BigDecimal::of($value)->strippedOfTrailingZeros(),
            is_scalar($value) => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $value))),
            default => '',
        };
    }
}
