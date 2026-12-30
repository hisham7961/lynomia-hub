<?php

namespace App\Support\Platform;

use Illuminate\Support\Facades\DB;

/** شركةُ سجلٍّ أيّاً كانت وحدتُه: عمودُها، ثم الأبُ المُعلَن في `hub_tenancy.via`، ثم مشروعُه أو عميلُه. */
final class RecordCompany
{
    /** @param object|string $record السجلُّ نفسُه أو معرّفُه */
    public static function of(string $module, object|string $record): ?string
    {
        $def = hub_mod($module);
        if (! $def) return null;
        if (is_string($record)) {
            $record = DB::table($def['table'])->where('id', $record)->first();
            if (! $record) return null;
        }
        if (($col = hub_company_col($module)) && filled($record->{$col} ?? null)) return (string) $record->{$col};
        if (($via = hub_company_via($module)) && filled($record->{$via['col']} ?? null)) {
            $v = DB::table($via['table'])->where('id', $record->{$via['col']})->value($via['ref']);
            if (filled($v)) return (string) $v;
        }

        return hub_company_from_parent($module, $record);
    }
}
