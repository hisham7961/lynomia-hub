<?php

namespace App\Support\Platform;

use Illuminate\Support\Facades\DB;

/** شركةُ سجلٍّ أيّاً كانت وحدتُه: عمودُها، ثم الأبُ المُعلَن في `hub_tenancy.via`، ثم مشروعُه أو عميلُه. */
final class RecordCompany
{
    /** ما يُدقَّق بمعرّف سجلِّه وليس في سجلّ الوحدات: أين سجلُّه (وقيدُ العهدة بمعرّف الموظف، أو الحركةِ حين تُعكس) */
    private const OUTSIDE = ['custody' => ['employees', 'employee_custody_moves'], 'tracks' => ['track_sessions'],
        'conversations' => ['conversations'], 'oversight' => ['conversations'], 'ai_workforce' => ['ai_deployments', 'ai_holds']];

    /** أَلسجلِّ هذه الوحدة شركةٌ تُعرف؟ */
    public static function knows(string $module): bool
    {
        return isset(self::OUTSIDE[$module]) || hub_mod($module) !== null;
    }

    /**
     * @param object|string $record السجلُّ نفسُه أو معرّفُه
     * @param ?string $open الشركةُ المفتوحةُ لمن يكتب: لا تُختار إلا لحسابٍ في عدّة شركاتٍ هي منها
     */
    public static function of(string $module, object|string $record, ?string $open = null): ?string
    {
        foreach (self::OUTSIDE[$module] ?? [] as $table) {
            if ($row = DB::table($table)->where('id', is_string($record) ? $record : $record->id)->first(['company_id'])) return filled($row->company_id) ? (string) $row->company_id : null;
        }
        $def = hub_mod($module);
        if (! $def) return null;
        if (is_string($record)) {
            $record = DB::table($def['table'])->where('id', $record)->first();
            if (! $record) return null;
        }
        if ($module === 'users') return self::ofAccount($record, $open);
        if (($col = hub_company_col($module)) && filled($record->{$col} ?? null)) return (string) $record->{$col};
        if (($via = hub_company_via($module)) && filled($record->{$via['col']} ?? null)) {
            $v = DB::table($via['table'])->where('id', $record->{$via['col']})->value($via['ref']);
            if (filled($v)) return (string) $v;
        }

        return hub_company_from_parent($module, $record);
    }

    /** الحسابُ شركاتُه في `companies` (و`company_id` فيه عمودٌ متروك): الواحدةُ هي، وعدّةٌ فالمفتوحةُ إن كانت منها، ومن يرى الكلَّ فلا شركةَ له */
    private static function ofAccount(object $u, ?string $open): ?string
    {
        $ids = $u->companies ?? null;
        $ids = array_values(array_filter(array_map('strval', is_array($ids) ? $ids : (array) json_decode((string) $ids, true))));
        if (! $ids || DB::table('roles')->where('id', $u->role_id ?? null)->value('is_owner')) return null;

        return count($ids) === 1 ? $ids[0] : (in_array($open, $ids, true) ? $open : null);
    }

    /** أقائمٌ هذا السجل، ومن هذه الشركة أو بلا شركة؟ لما يشير إليه سجلٌّ من سجلاتها */
    public static function admits(string $module, string $id, string $company): bool
    {
        $row = DB::table((string) hub_mod($module)['table'])->whereNull('deleted_at')->where('id', $id)->get()->get(0);

        return $row !== null && in_array(self::of($module, $row), [null, $company], true);
    }
}
