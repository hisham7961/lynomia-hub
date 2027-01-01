<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\Fabric\ReconciliationCase;
use App\Support\Fabric\Identity\Bound;
use App\Support\Fabric\Identity\Said;
use App\Support\Fabric\Identity\Transfers;
use Illuminate\Support\Facades\DB;

/**
 * أيُّ حركات البنك والتحويلات قامت عليها مطابقة: رُبطت بطرفها الآخر، أو قبلها شخصٌ كما هي. لا تمنع شيئاً ({@see OpenCasesHold} يمنع ما
 * لم يُحسم)، ويُقال لمن وقّع على أيّامها إنّ ما طوبقت به تغيّر.
 */
final class Matched
{
    /**
     * @param  list<array{source: string, key: string, day: string, ...}>  $facts
     * @return list<array{source: string, key: string, day: string, ...}>
     */
    public static function among(string $company, string $dataset, array $facts): array
    {
        $is = ['movements' => Transfers::MOVEMENT, 'payouts' => Transfers::PAYOUT][$dataset] ?? null;
        if ($is === null || $facts === []) return [];

        $refs = array_map(static fn (array $one): string => "source:{$one['source']}|{$is}{$one['key']}", $facts);
        [$of, $on] = Bound::to($company, 'transfer', $refs);
        $accepted = [];
        foreach (array_chunk($facts, 500) as $some) foreach (DB::table('reconciliation_cases')->where('company_id', $company)->where('about', $dataset)->where('state', ReconciliationCase::ACCEPTED)->whereIn('about_key', array_column($some, 'key'))->get(['connect_source_id', 'about_key']) as $case) {
            $accepted["source:{$case->connect_source_id}|{$is}{$case->about_key}"] = true;
        }
        $hasBoth = static fn (array $its): bool => array_filter($its, static fn (string $ref): bool => Transfers::factOf(Said::parts($ref)[1])[0] !== $dataset) !== [];

        return array_values(array_filter($facts, static fn (array $one, int $at): bool => isset($accepted[$refs[$at]]) || $hasBoth($on[$of[$refs[$at]] ?? 0] ?? []), ARRAY_FILTER_USE_BOTH));
    }
}
