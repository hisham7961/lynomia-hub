<?php

namespace App\Support\Sources\Odoo;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * قراءةُ قيم أودو بأمان: الفارغُ من أيِّ نوعٍ هو `false`، والمرجعُ `[id, "الاسم"]`، والوقتُ نصٌّ بـUTC بلا منطقة،
 * والعددُ قد يصل صحيحاً أو عائماً أو نصّاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Sync/Support/OdooValue.php
 */
final class OdooValue
{
    public static function id(mixed $v): ?int
    {
        if (is_array($v)) $v = $v[0] ?? null;

        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    public static function label(mixed $v): ?string
    {
        return is_array($v) && is_string($v[1] ?? null) && $v[1] !== '' ? $v[1] : null;
    }

    public static function string(mixed $v, int $max = 190): ?string
    {
        if (is_array($v)) $v = self::label($v);
        if ($v === null || $v === '' || is_bool($v) || ! is_scalar($v)) return null;

        return hub_fit(trim((string) $v), $max);
    }

    /** كسرٌ عشريّ نصّاً، ولا يبقى عائماً بعد هذه النقطة. null = لم يصل عددٌ (لا يُعدّ صفراً) */
    public static function decimal(mixed $v, int $scale = 6): ?string
    {
        if (is_float($v)) {
            if (! is_finite($v)) return null;
            $v = sprintf('%.10F', $v);
        }
        if (! is_int($v) && ! (is_string($v) && is_numeric($v))) return null;

        return self::plain(BigDecimal::of((string) $v)->toScale($scale, RoundingMode::HALF_UP));
    }

    public static function plain(BigDecimal $v): string
    {
        $s = (string) $v;

        return str_contains($s, '.') ? (rtrim(rtrim($s, '0'), '.') ?: '0') : $s;
    }

    public static function utc(mixed $v): ?CarbonImmutable
    {
        if (! is_string($v) || $v === '') return null;
        try {
            return CarbonImmutable::parse($v, 'UTC')->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    public static function day(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}/', $v) === 1 ? substr($v, 0, 10) : null;
    }

    /** رمزُ العملة من مرجعها — اسمُ `res.currency` هو رمزُها. وما لا يشبه رمزاً = مجهول */
    public static function currency(mixed $v): ?string
    {
        return preg_match('/\b([A-Z]{3})\b/', (string) self::label($v), $m) === 1 ? $m[1] : null;
    }
}
