<?php

namespace App\Support\Metrics\Commerce;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * **تحويلُ كميّةِ البند إلى وحدة الصنف** — الرصيدُ في أودو بوحدة الصنف دائماً، والبيعُ والشراءُ بوحدة البند.
 *
 * تُحوَّل وحدةٌ إلى أخرى بحجمَيهما متى كانتا من فئةٍ واحدة. وما سوى ذلك null: لا يُجمع عددُ دزيناتٍ مع عدد حبّات.
 * وإن لم يذكر المصدرُ وحدةَ الصنف ولا وحدةَ البند بقيت الكميّةُ كما كُتبت.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Quality/Checks/InvalidUnitConversions.php
 */
final class Units
{
    /** @var array<string, array{family: ?string, size: ?string}> */
    private readonly array $uoms;

    /** @param list<string> $connections */
    public function __construct(array $connections)
    {
        $this->uoms = DB::table('odoo_uoms')->whereIn('connection_id', $connections)->whereNull('removed_at')->get(['connection_id', 'odoo_id', 'family', 'size'])
            ->mapWithKeys(fn ($r) => ["{$r->connection_id}:{$r->odoo_id}" => ['family' => $r->family, 'size' => $r->size === null ? null : (string) $r->size]])->all();
    }

    public function convert(string $connection, BigDecimal $quantity, ?int $from, ?int $to): ?BigDecimal
    {
        if ($from === $to) return $quantity;
        [$a, $b] = [$this->uoms["{$connection}:{$from}"] ?? null, $this->uoms["{$connection}:{$to}"] ?? null];
        if ($from === null || $to === null || $a === null || $b === null || $a['family'] === null || $a['family'] !== $b['family']) return null;
        if ($a['size'] === null || $b['size'] === null || ! BigDecimal::of($b['size'])->isPositive()) return null;

        return $quantity->multipliedBy($a['size'])->dividedBy($b['size'], 6, RoundingMode::HalfUp);
    }
}
