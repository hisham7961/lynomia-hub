<?php

namespace App\Support\Insights\Strategy\Worth;

use App\Models\Project;
use App\Models\User;
use App\Support\Platform\Modules\ModuleTenancy;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * السجلُّ الذي عُلِّق به التحسين: أبدأ؟ أنُفِّذ ومتى؟ ومن عمل فيه؟ كلُّ ذلك من السجل نفسِه وسجلِّ التدقيق، فلا حالَ
 * ثانية تُكتب هنا.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Value/{Hands,ImprovementWork}.php
 */
final class Work
{
    /** الوحدةُ ⇒ اسمُها، وحالاتُ ما نُفِّذ وما بدأ وما لن يُنفَّذ، وعمودُ يوم التنفيذ إن وُجد، وأعمدةُ من يعمل فيه، وما يُقال في كلِّ حال */
    public const KINDS = [
        'tasks' => ['label' => 'مهمة', 'done' => ['مكتملة', 'منجزة'], 'begun' => ['قيد التنفيذ', 'متوقفة'], 'off' => ['ملغاة'], 'at' => 'completed_at', 'people' => ['assignee_id', 'parts'],
            'said' => ['waiting' => 'لم تُنفَّذ المهمةُ بعد', 'begun' => 'بدأ العملُ على المهمة', 'done' => 'نُفِّذت المهمة', 'off' => 'أُلغيت المهمة', 'gone' => 'حُذفت المهمة']],
        'changes' => ['label' => 'تغيير', 'done' => ['منفّذ'], 'begun' => ['قيد التنفيذ'], 'off' => ['متراجع عنه', 'ملغى'], 'at' => 'done_at', 'people' => ['owner_id'],
            'said' => ['waiting' => 'لم يُنفَّذ التغييرُ بعد', 'begun' => 'بدأ تنفيذُ التغيير', 'done' => 'نُفِّذ التغيير', 'off' => 'أُلغي التغييرُ أو تُراجع عنه', 'gone' => 'حُذف التغيير']],
        'ideas' => ['label' => 'فكرة', 'done' => ['مُنجزة'], 'begun' => ['قيد التنفيذ'], 'off' => ['مرفوضة'], 'at' => null, 'people' => ['by_id'],
            'said' => ['waiting' => 'لم تُنفَّذ الفكرةُ بعد', 'begun' => 'بدأ تنفيذُ الفكرة', 'done' => 'نُفِّذت الفكرة', 'off' => 'رُفضت الفكرة', 'gone' => 'حُذفت الفكرة']],
    ];

    /** @param 'waiting'|'begun'|'done'|'off'|'gone' $state */
    private function __construct(public readonly string $module, public readonly string $id, public readonly string $state, public readonly ?string $status, public readonly ?string $doneOn)
    {
    }

    /**
     * @param  array<string, list<string>>  $ids  بوحدتها
     * @return array<string, self> بـ«الوحدة:المعرّف»
     */
    public static function many(array $ids): array
    {
        $out = [];
        foreach ($ids as $module => $some) {
            $kind = self::KINDS[$module];
            $rows = DB::table(hub_mod($module)['table'])->whereIn('id', $some)->whereNull('deleted_at')->orderBy('id')->get(array_values(array_filter(['id', 'status', $kind['at']])))->keyBy('id');
            $dates = self::dates($module, $rows->filter(fn ($r) => self::is($r->status, $kind['done']) && ($kind['at'] === null || $r->{$kind['at']} === null))->keys()->map('strval')->all());
            foreach ($some as $id) {
                $r = $rows[$id] ?? null;
                $state = match (true) {
                    $r === null => 'gone',
                    self::is($r->status, $kind['done']) => 'done',
                    self::is($r->status, $kind['off']) => 'off',
                    self::is($r->status, $kind['begun']) => 'begun',
                    default => 'waiting',
                };
                $at = $state === 'done' ? ($kind['at'] === null ? null : $r->{$kind['at']}) ?? $dates[$id] ?? null : null;
                $out["{$module}:{$id}"] = new self($module, $id, $state, $r?->status, $at === null ? null : Carbon::parse($at)->toDateString());
            }
        }

        return $out;
    }

    public function said(): string
    {
        return self::KINDS[$this->module]['said'][$this->state];
    }

    public static function one(string $module, string $id): self
    {
        return self::many([$module => [$id]])["{$module}:{$id}"];
    }

    /** ألم يبدأ تنفيذُ ما هذه حالُه؟ */
    public static function waits(string $module, ?string $status): bool
    {
        $kind = self::KINDS[$module];

        return ! self::is($status, [...$kind['done'], ...$kind['begun'], ...$kind['off']]);
    }

    /** أنُفِّذ هذا السجلُّ يوماً، ولو أُعيد فتحُه؟ */
    public static function everDone(string $module, string $id): bool
    {
        return self::dates($module, [$id]) !== [];
    }

    /** ما يقرؤه هذا الحسابُ من سجلات الوحدة في الشركة، أو null لوحدةٍ لا يقرؤها */
    public static function open(User $u, string $module, string $companyId): ?Builder
    {
        $q = isset(self::KINDS[$module]) ? hub_read($module, $u) : null;

        return $q === null ? null : ModuleTenancy::within($q, $module, [$companyId]);
    }

    /**
     * أيقرأ هذا الحسابُ السجلَّ وحالَه؟ التحسينُ يقول إنه نُفِّذ أو لم يُنفَّذ، فلا يراه من لا يقرأ ذلك في سجله. وما
     * حُذف يبقى لمن كان يقرؤه.
     *
     * @param  array<string, list<string>>  $ids  بوحدتها
     * @return array<string, bool> بـ«الوحدة:المعرّف»
     */
    public static function seen(User $u, array $ids): array
    {
        $out = [];
        foreach ($ids as $module => $some) {
            $ok = hub_can($u, $module, 'v') && hub_field_mode($u, $module, 'status') !== 'hide'
                ? hub_scope(DB::table(hub_mod($module)['table']), $module, $u)->whereIn('id', $some)->pluck('id')->flip()->all() : [];
            foreach ($some as $id) $out["{$module}:{$id}"] = isset($ok[$id]);
        }

        return $out;
    }

    /** أسماءُ السجلات كما يقرؤها هذا الحساب، وnull لما حُجب عنه اسمُه @param array<string, list<string>> $ids @return array<string, ?string> */
    public static function names(User $u, array $ids): array
    {
        $out = [];
        foreach ($ids as $module => $some) {
            $names = hub_field_mode($u, $module, 'title') === 'hide' ? [] : DB::table(hub_mod($module)['table'])->whereIn('id', $some)->pluck('title', 'id')->all();
            foreach ($some as $id) $out["{$module}:{$id}"] = filled($names[$id] ?? null) ? (string) $names[$id] : null;
        }

        return $out;
    }

    /**
     * كلُّ من عمل في كلِّ سجل: من هو بيده اليوم، ومن كان بيده يوماً، ومن حرّك حالَه، ومن أنشأه. تسليمُه لغيره لا يمحو يدَ من سلّم.
     *
     * @param  array<string, list<string>>  $ids  بوحدتها
     * @return array<string, list<string>> بـ«الوحدة:المعرّف»
     */
    public static function hands(array $ids): array
    {
        $out = [];
        foreach ($ids as $module => $some) {
            $kind = self::KINDS[$module];
            $by = array_fill_keys($some, []);
            $rows = DB::table(hub_mod($module)['table'])->whereIn('id', $some)->orderBy('id')->get(['id', ...$kind['people'], ...($module === 'ideas' ? ['project_id'] : [])]);
            foreach ($rows as $r) $by[$r->id] = self::people((array) $r, $kind['people']);
            // فكرةٌ نفّذها مشروع: مديرُه ممّن نفّذ
            if ($module === 'ideas') {
                $managers = Project::withTrashed()->whereIn('id', $rows->pluck('project_id')->filter()->all())->pluck('manager_id', 'id');
                foreach ($rows as $r) $by[$r->id][] = $managers[$r->project_id] ?? null;
            }
            foreach (DB::table('audits')->where('module', $module)->whereIn('record_id', $some)->orderBy('id')->get(['record_id', 'user_id', 'before', 'after', 'action']) as $a) {
                // من كتب السجلَّ طلب العملَ: لا يصدّق قيمةَ ما طلبه
                if ($a->action === 'إضافة') $by[$a->record_id][] = $a->user_id;
                $now = (array) json_decode((string) $a->after, true);
                array_push($by[$a->record_id], ...self::people((array) json_decode((string) $a->before, true), $kind['people']), ...self::people($now, $kind['people']));
                if (isset($now['status']) && self::is((string) $now['status'], [...$kind['begun'], ...$kind['done']])) $by[$a->record_id][] = $a->user_id;
            }
            foreach ($by as $id => $who) $out["{$module}:{$id}"] = array_values(array_unique(array_map('strval', array_filter($who))));
        }

        return $out;
    }

    /** @param array<string, mixed> $row @param list<string> $cols @return list<mixed> */
    private static function people(array $row, array $cols): array
    {
        $out = [];
        foreach ($cols as $c) {
            $v = $row[$c] ?? null;
            if (is_string($v) && str_starts_with($v, '[')) $v = json_decode($v, true);
            $out = [...$out, ...(is_array($v) ? $v : [$v])];
        }

        return $out;
    }

    /** آخرُ يومٍ نُفِّذ فيه كلٌّ منها كما في سجل التدقيق @param list<string> $ids @return array<string, string> */
    private static function dates(string $module, array $ids): array
    {
        $out = [];
        if ($ids === []) return $out;
        foreach (DB::table('audits')->where('module', $module)->whereIn('record_id', $ids)->whereNotNull('after')->orderBy('id')->get(['record_id', 'after', 'created_at']) as $a) {
            $to = ((array) json_decode((string) $a->after, true))['status'] ?? null;
            if (is_string($to) && self::is($to, self::KINDS[$module]['done'])) $out[(string) $a->record_id] = (string) $a->created_at;
        }

        return $out;
    }

    /** @param list<string> $some */
    private static function is(?string $status, array $some): bool
    {
        return $status !== null && in_array(hub_ar_norm($status), array_map(hub_ar_norm(...), $some), true);
    }
}
