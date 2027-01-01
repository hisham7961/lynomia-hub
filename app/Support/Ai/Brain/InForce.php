<?php

namespace App\Support\Ai\Brain;

use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;

/**
 * **أما زال سارياً؟** (C-044) — ما انتهى سريانُه لا يُفهرَس ولا يُسترجع بالمعنى، ولو بقي متّجهُه من قبل.
 *
 * الحكمُ من السجلّ وقتَ السؤال: وثيقةٌ مؤرشفة أو فات آخرُ يومٍ للعمل بها، وعقدٌ منتهٍ أو ملغى أو فات يومُ انتهائه وهو لا يتجدّد وحدَه، وملفٌّ فات `expires_at`.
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

        $day = $module === 'contracts' ? 'date_end' : 'ends_on';
        if (! SchemaCache::hasColumn((string) hub_mod($module)['table'], $day)) $day = null;

        return DB::table((string) hub_mod($module)['table'])->whereIn('id', $ids)
            ->where(fn ($w) => $w->whereIn('status', $states)->when($day !== null, fn ($q) => $q->orWhere(fn ($x) => $x->where($day, '<', today()->toDateString())
                ->when($module === 'contracts', fn ($c) => $c->where(fn ($r) => $r->whereNull('renewal')->orWhere('renewal', '!=', 'تلقائي'))))))
            ->orderBy('id')->pluck('id')->map(fn ($x) => (string) $x)->all();
    }
}
