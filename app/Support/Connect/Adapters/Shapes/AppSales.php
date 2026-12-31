<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\LaidAside;
use App\Support\Connect\Contracts\ShapesARow;
use Brick\Math\Exception\MathException;

/**
 * سطرٌ من التقرير اليوميّ لـApp Store Connect: كذا وحدةً من شيءٍ في بلد، وما يأخذه المالكُ عن كلٍّ. الوحدةُ المُعادةُ
 * تُقال بسالب، وكذلك ما أُعيد لأنّه اشتُري ثانيةً في حزمة. وهنا الوحداتُ صفٌّ وما أتت به صفٌّ آخرُ بعملته.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/AppSales.php
 */
final class AppSales implements ShapesARow
{
    /** ما يميّز سطراً عن آخر: كلُّ ما لا يُعدّ. وعمودٌ تزيده أبل يوماً لا يغيّر شيئاً هنا. */
    private const OF = [
        'SKU', 'Version', 'Product Type Identifier', 'Developer Proceeds', 'Customer Currency', 'Country Code', 'Currency of Proceeds', 'Apple Identifier', 'Customer Price', 'Promo Code',
        'Parent Identifier', 'Subscription', 'Period', 'CMB', 'Device', 'Supported Platforms', 'Proceeds Reason', 'Preserved Pricing', 'Client', 'Order Type',
    ];

    public function shape(string $dataset, array $told): array
    {
        $type = strtoupper((string) ($told['Product Type Identifier'] ?? ''));
        $told['@what'] = substr(hash('sha256', implode("\x1f", array_map(static fn (string $column): string => trim((string) ($told[$column] ?? '')), self::OF))), 0, 24);
        $told['@app'] = trim((string) ($told['Parent Identifier'] ?? '')) ?: ($told['SKU'] ?? null);

        try {
            $units = Amounts::number($told['Units'] ?? null);
            $each = Amounts::number($told['Developer Proceeds'] ?? null)->abs();
            $price = Amounts::number(($told['Customer Price'] ?? '') === '' ? 0 : $told['Customer Price']);
        } catch (MathException) {
            return [$told];
        }

        // ردُّ جزءٍ من السعر كما تكتبه أبل. ولم يُقل عن كم وحدةٍ يقوم المبلغ، فلا يُصنع منه مجموع.
        if ($units->isZero() && ! ($each->isZero() && $price->isZero())) {
            throw new LaidAside('not_an_amount', $told['@what']);
        }

        $isTakenBack = $units->isNegative();
        $isOfABundle = strtoupper(trim((string) ($told['CMB'] ?? ''))) === 'CMB-C';

        $rows = [['@measure' => $isTakenBack ? ($isOfABundle ? 'bundle_credits' : 'refunds') : self::measure($type), '@value' => (string) $units->abs(), '@unit' => 'units'] + $told];
        $proceeds = $units->multipliedBy($each);

        return $proceeds->isZero() ? $rows : [...$rows, ['@measure' => 'proceeds', '@value' => (string) $proceeds, '@unit' => strtolower((string) ($told['Currency of Proceeds'] ?? ''))] + $told];
    }

    private static function measure(string $type): string
    {
        return match (true) {
            str_starts_with($type, 'IA3') => 'restored',
            str_starts_with($type, 'IA'), str_starts_with($type, 'FI') => 'in_app_purchases',
            preg_match('/^F?7/', $type) === 1 => 'updates',
            str_starts_with($type, '3') => 'redownloads',
            preg_match('/^F?1/', $type) === 1 => 'downloads',
            default => 'other_units',
        };
    }
}
