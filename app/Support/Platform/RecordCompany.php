<?php

namespace App\Support\Platform;

use App\Models\User;
use App\Support\Platform\Modules\ModuleGate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** شركةُ سجلٍّ أيّاً كانت وحدتُه: عمودُها، ثم الأبُ المُعلَن في `hub_tenancy.via`، ثم مشروعُه أو عميلُه. */
final class RecordCompany
{
    /** ما يُدقَّق بمعرّف سجلِّه وليس في سجلّ الوحدات: أين سجلُّه (وقيدُ العهدة بمعرّف الموظف، أو الحركةِ حين تُعكس) */
    private const OUTSIDE = ['custody' => ['employees', 'employee_custody_moves'], 'tracks' => ['track_sessions'],
        'conversations' => ['conversations'], 'oversight' => ['conversations'], 'ai_workforce' => ['ai_deployments', 'ai_offices', 'ai_holds', 'ai_plans', 'ai_skill_stops', 'ai_knowledge', 'ai_reviews', 'ai_trials', 'ai_voices', 'ai_mandates']];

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

    /**
     * ما صار منها خارج ما يقرؤه هذا الحساب: لشركةٍ ليست من شركاته، أو أُطفئت فيها قدرةُ الوحدة. وما لا شركةَ معروفةً له ليس منها، ولا ما كتبه هو أو طلبه.
     *
     * @param  list<string>  $ids
     * @return array<string, true>
     */
    public static function strayed(User $u, string $module, array $ids): array
    {
        [$mine, $on, $ids] = [hub_company_ids($u), ModuleGate::companies($module), array_values(array_unique($ids))];
        $table = (string) (hub_mod($module)['table'] ?? '');
        if ($table === '' || ! SchemaCache::hasTable($table)) return [];
        // طلبٌ على سجلٍّ أُطفئت قدرتُه يسمّيه
        $shut = $module !== 'approvals' ? [] : array_diff(DB::table($table)->whereIn('id', $ids)->orderBy('id')->pluck('id')->map('strval')->all(),
            ModuleGate::requests(DB::table($table), $u)->whereIn('approvals.id', $ids)->orderBy('approvals.id')->pluck('approvals.id')->map('strval')->all());
        $gone = [];
        foreach ($shut as $id) $gone[(string) $id] = true;
        if ($mine === null && $on === null) return $gone;
        $out = fn ($w, string $col) => $w->whereNotNull($col)->where(fn ($x) => $x->when($mine !== null, fn ($y) => $y->orWhereNotIn($col, $mine))->when($on !== null, fn ($y) => $y->orWhereNotIn($col, $on)));
        $q = DB::table($table)->whereIn('id', $ids);
        if ($on === null) foreach (['created_by', ...($module === 'approvals' ? ['requested_by'] : [])] as $c) if (SchemaCache::hasColumn($table, $c)) $q->where(fn ($w) => $w->whereNull($c)->orWhere($c, '!=', $u->id));
        if ($col = hub_company_col($module)) $out($q, $col);
        elseif ($via = hub_company_via($module)) $q->whereIn($via['col'], $out(DB::table($via['table'])->select('id'), $via['ref']));
        else return $gone;

        foreach ($q->orderBy('id')->pluck('id') as $id) $gone[(string) $id] = true;

        return $gone;
    }

    /** الحسابُ شركاتُه في `companies` (و`company_id` فيه عمودٌ متروك): الواحدةُ هي، وعدّةٌ فالمفتوحةُ إن كانت منها، ومن يرى الكلَّ فلا شركةَ له */
    private static function ofAccount(object $u, ?string $open): ?string
    {
        $ids = $u->companies ?? null;
        $ids = array_values(array_filter(array_map('strval', is_array($ids) ? $ids : (array) json_decode((string) $ids, true))));
        if (! $ids || DB::table('roles')->where('id', $u->role_id ?? null)->value('is_owner')) return null;

        return count($ids) === 1 ? $ids[0] : (in_array($open, $ids, true) ? $open : null);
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

    /**
     * شركاتُ ما رُبط به السجلُّ في هذه الكتابة: مشروعٌ أو أبٌ جديدٌ له شركة. والعميلُ لا يُسأل، تخدمه أكثرُ من شركة.
     *
     * @return list<string>
     */
    public static function joined(string $module, Model $m): array
    {
        $out = [];
        foreach (self::parents($module) as [$key, $table, $ref]) {
            if ($table === 'clients' || ! $m->isDirty($key) || ! filled($m->getAttribute($key))) continue;
            $of = DB::table($table)->where('id', $m->getAttribute($key))->value($ref);
            if (filled($of)) $out[] = (string) $of;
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

    /** أقائمٌ هذا السجل، ومن هذه الشركة أو بلا شركة؟ لما يشير إليه سجلٌّ من سجلاتها */
    public static function admits(string $module, string $id, string $company): bool
    {
        $row = DB::table((string) hub_mod($module)['table'])->whereNull('deleted_at')->where('id', $id)->get()->get(0);

        return $row !== null && in_array(self::of($module, $row), [null, $company], true);
    }
}
