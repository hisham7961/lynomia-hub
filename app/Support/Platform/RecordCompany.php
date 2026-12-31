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

    /**
     * شركاتُ صفوف قائمةٍ دفعةً، بجواب `of` نفسِه: عمودُها، ثم أبٌ بعد أبٍ لما بقي. استعلامٌ لكلِّ أبٍ لا لكلِّ صف.
     *
     * @param  iterable<object>  $records
     * @return array<string, ?string>
     */
    public static function many(string $module, iterable $records): array
    {
        $col = hub_company_col($module);
        $out = $left = [];
        foreach ($records as $r) {
            $id = (string) $r->id;
            $out[$id] = $col && filled($r->{$col} ?? null) ? (string) $r->{$col} : null;
            if ($out[$id] === null) $left[$id] = $r;
        }
        foreach (self::parents($module) as [$key, $table, $ref]) {
            $up = array_filter(array_map(fn (object $r): string => (string) ($r->{$key} ?? ''), $left));
            if ($up === []) continue;
            $of = DB::table($table)->whereIn('id', array_values(array_unique($up)))->pluck($ref, 'id');
            foreach ($up as $id => $parent) {
                if (! filled($of[$parent] ?? null)) continue;
                $out[$id] = (string) $of[$parent];
                unset($left[$id]);
            }
        }
        // العميلُ أبوه مشاريعُه: شركتُها إن كانت واحدة (`hub_company_from_parent`)
        if ($module === 'clients' && $left !== []) {
            $cos = DB::table('projects')->whereIn('client_id', array_map('strval', array_keys($left)))->whereNotNull('company_id')->distinct()->get(['client_id', 'company_id']);
            foreach ($cos->groupBy('client_id') as $id => $of) $out[$id] = count($of) === 1 ? (string) $of[0]->company_id : null;
        }

        return $out;
    }

    /** @return list<array{string, string, string}> الآباءُ بترتيب `of`: العمودُ والجدولُ وعمودُ الشركة فيه */
    private static function parents(string $module): array
    {
        $via = hub_company_via($module);

        return [...$via ? [[$via['col'], $via['table'], $via['ref']]] : [], ...match ($module) {
            'clients' => [],
            'krs' => [['objective_id', 'objectives', 'company_id'], ['project_id', 'projects', 'company_id'], ['client_id', 'clients', 'company_id']],
            default => [['project_id', 'projects', 'company_id'], ['client_id', 'clients', 'company_id']],
        }];
    }
}
