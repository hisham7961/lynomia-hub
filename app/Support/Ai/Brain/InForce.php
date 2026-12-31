<?php

namespace App\Support\Ai\Brain;

use Illuminate\Support\Facades\DB;

/**
 * **أما زال سارياً؟** (C-044) — ما انتهى سريانُه لا يُفهرَس ولا يُسترجع بالمعنى، ولو بقي متّجهُه من قبل.
 *
 * الحكمُ من السجلّ وقتَ السؤال: وثيقةٌ مؤرشفة، وعقدٌ منتهٍ أو ملغى أو فات يومُ انتهائه وهو لا يتجدّد وحدَه، وملفٌّ فات `expires_at`.
 * و«تاريخُ المراجعة القادمة» لسياسةٍ ليس نهايةً لها: السياسةُ المتأخّرةُ مراجعتُها سارية. والبحثُ بالكلمات يبقى يجدها لمن يطلب القديم.
 */
final class InForce
{
    private const ENDED = ['kb' => ['مؤرشف'], 'policies' => ['مؤرشفة'], 'contracts' => ['منتهي', 'ملغى']];

    /** @param list<string> $ids @return list<string> ما انتهى منها */
    public static function ended(string $module, array $ids): array
    {
        $states = self::ENDED[$module] ?? null;
        if ($states === null || $ids === []) return [];

        return DB::table((string) hub_mod($module)['table'])->whereIn('id', $ids)
            ->where(fn ($w) => $w->whereIn('status', $states)->when($module === 'contracts', fn ($q) => $q->orWhere(fn ($x) => $x
                ->where('date_end', '<', today()->toDateString())->where(fn ($r) => $r->whereNull('renewal')->orWhere('renewal', '!=', 'تلقائي')))))
            ->orderBy('id')->pluck('id')->map(fn ($x) => (string) $x)->all();
    }
}
