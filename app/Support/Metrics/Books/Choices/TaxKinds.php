<?php

namespace App\Support\Metrics\Books\Choices;

use Brick\Math\BigDecimal;

/**
 * **تصنيفُ الضريبة للإقرار** — أودو يقول نسبتَها وجانبَها، ولا يقول أهي أساسيّةٌ أم مخفّضة، ولا أصفريّةٌ هي أم معفاة. يقول ذلك
 * محاسبٌ ويعتمده شخصٌ ثانٍ، والقائمةُ تضيق بما يُثبته أودو: ما نسبتُه صفرٌ لا تُعرض له «الأساسيّة».
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Tax/{TaxCategory,TaxClassification}.php
 */
final class TaxKinds implements Subject
{
    public const FEATURE = 'books.tax_kinds';

    private const NAMES = ['standard' => 'النسبة الأساسيّة', 'reduced' => 'نسبة مخفّضة', 'zero_rated' => 'خاضعٌ بنسبة صفر', 'exempt' => 'معفى', 'out_of_scope' => 'خارج نطاق الضريبة',
        'recoverable' => 'ضريبة مشترياتٍ تُستردّ', 'non_recoverable' => 'ضريبة مشترياتٍ لا تُستردّ', 'reverse_charge' => 'التكليف العكسيّ', 'withholding' => 'استقطاع'];

    /** ما يُثبته نوعُ الضريبة ونسبتُها في أودو */
    public const RATED = 'rated';
    public const ZERO = 'zero';
    public const FIXED = 'fixed';
    public const GROUP = 'group';
    public const UNKNOWN = 'unknown';
    public const SAID = [self::RATED => 'بنسبة', self::ZERO => 'بنسبة صفر', self::FIXED => 'مبلغٌ ثابتٌ للوحدة', self::GROUP => 'مجموعةُ ضرائب', self::UNKNOWN => 'لا يُعرف من أودو'];

    public static function key(): string
    {
        return 'tax';
    }

    public static function feature(): string
    {
        return self::FEATURE;
    }

    public static function names(): array
    {
        return self::NAMES;
    }

    public static function facts(object $row): string
    {
        return mb_substr(implode('|', [(string) ($row->side ?? ''), (string) ($row->shape ?? ''), $row->rate === null ? '' : self::plain((string) $row->rate)]), 0, 80);
    }

    public static function allowed(object $row): array
    {
        $buys = ($row->side ?? null) === 'purchase';

        return match (self::proven($row)) {
            self::RATED => $buys ? ['recoverable', 'non_recoverable', 'reverse_charge', 'withholding'] : ['standard', 'reduced', 'reverse_charge', 'withholding'],
            self::ZERO => ['zero_rated', 'exempt', 'out_of_scope', 'reverse_charge'],
            self::FIXED => $buys ? ['recoverable', 'non_recoverable', 'withholding'] : ['standard', 'reduced', 'withholding'],
            default => [],   // المجموعةُ مبلغُها في ضرائبها، وما لا يُعرف لا يُصنَّف
        };
    }

    /** ما نسبتُه صفرٌ لا يُقال إنه معفى: أودو لا يفرّق بينهما */
    public static function proven(object $row): string
    {
        return match ((string) ($row->shape ?? '')) {
            'group' => self::GROUP,
            'fixed' => self::FIXED,
            'percent', 'division' => $row->rate === null ? self::UNKNOWN : (BigDecimal::of((string) $row->rate)->isZero() ? self::ZERO : self::RATED),
            default => self::UNKNOWN,
        };
    }

    public static function plain(string $rate): string
    {
        return (string) BigDecimal::of($rate)->toScale(4, \Brick\Math\RoundingMode::HALF_UP)->strippedOfTrailingZeros();
    }
}
