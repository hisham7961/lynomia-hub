<?php

namespace App\Support\Workforce;

use App\Models\Employee;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **الموظف 360** (الكيان 360 · §6–18) — نموذجُ قراءةٍ يُكمِّل الملفَّ الشاملَ القائم
 * (`PortalController`) بشريطِ نظرةٍ وتاريخِ محطةٍ وتاريخِ عهدةٍ ونشاطٍ منطَّق. **لا محرّكَ
 * موظفٍ ثانٍ، ولا مسحٌ شامل** (§18): مجالاتُ الأعمالِ المصرَّحةُ وحدَها.
 *
 * جسرُ الهويّتَين: `phones/custody/servers` بـ`employees.id`، و`assets/stations/endpoints`
 * بـ`employees.user_id` — كما في `PortalController`. كلُّ حقلٍ خلف `hub_can`+`hub_scope`+field-mode.
 */
class Employee360
{
    /** نظرةٌ خاطفة (§6): عدّاداتٌ ورؤوسٌ منطَّقةٌ — كلُّ حقلٍ خلف صلاحيّته، وإلا null (غائبٌ لا صفر) */
    public function overview(Employee $emp, $u): array
    {
        $uid = $this->account($emp, $u);
        // وما حُجب ربطُه بالموظّف لا يُعَدّ له
        $may = fn (string $m, $by) => hub_can($u, $m, 'v') && ! FieldMask::hidden($m, $by, $u);

        $station = null;
        $stationHid = ($uid === null && $emp->user_id) || FieldMask::hidden('stations', ['code', 'currentEmployeeId'], $u);
        if ($uid && ! $stationHid && hub_can($u, 'stations', 'v')) {
            $station = hub_scope(DB::table('stations')->whereNull('deleted_at'), 'stations')
                ->where('current_employee_id', $uid)->orderBy('code')->value('code');
        }

        $assets = ($uid && $may('assets', 'holderId'))
            ? (int) hub_scope(DB::table('assets')->whereNull('deleted_at'), 'assets')->where('holder_id', $uid)->count()
            : null;

        $projects = null;
        if ($uid && $may('projects', ['managerId', 'members'])) {
            $projects = (int) hub_scope(DB::table('projects')->whereNull('deleted_at'), 'projects')
                ->where(fn ($w) => $w->where('manager_id', $uid)->orWhere('members', 'LIKE', '%"' . $uid . '"%'))
                ->count();
        }

        $tasks = null;
        if ($uid && $may('tasks', ['assigneeId', 'status'])) {
            $tasks = (int) hub_open_scope(hub_scope(DB::table('tasks')->whereNull('deleted_at'), 'tasks')
                ->where('assignee_id', $uid))->count();
        }

        $sim = $may('phones', 'employeeId')
            ? (int) hub_scope(DB::table('phone_numbers')->whereNull('deleted_at'), 'phones')->where('employee_id', (string) $emp->id)->count()
            : null;

        $endpoints = ($uid && $may('endpoints', 'employeeId') && \Illuminate\Support\Facades\Schema::hasTable('endpoint_devices'))
            ? (int) hub_scope(DB::table('endpoint_devices')->whereNull('deleted_at'), 'endpoints')->where('employee_id', $uid)->count()
            : null;

        // الرصيدُ الماليُّ خلف صلاحيّةِ العهدة **وحقلِ المبلغ** — لا يظهر لمجرّد رؤية الملفّ (§14/§70)
        $balance = null;
        if (hub_can($u, 'custody', 'v') && hub_field_mode($u, 'custody', 'amount') !== 'hide') {
            $balance = (float) $emp->custody_balance;
        }

        return compact('station', 'stationHid', 'assets', 'projects', 'tasks', 'sim', 'endpoints', 'balance');
    }

    /** حسابُ الموظف الذي تُجمع به محطاتُه وعهدتُه ومهامُّه — أو `null` إن حُجب الربطُ عن القارئ وليس الملفُّ ملفَّه */
    private function account(Employee $emp, $u): ?string
    {
        if (! $emp->user_id) return null;

        return (string) $emp->user_id === (string) $u?->id || ! FieldMask::hidden('hr', 'userId', $u) ? (string) $emp->user_id : null;
    }

    /** تاريخُ المحطات (§9) — من `station_assignments` (assign/vacate) بحساب الموظف */
    public function stationHistory(Employee $emp, $u, int $limit = 20): Collection
    {
        if (! $this->account($emp, $u) || ! hub_can($u, 'stations', 'v') || FieldMask::hidden('stations', 'currentEmployeeId', $u)) return collect();

        $rows = hub_scope(DB::table('station_assignments')->whereNull('deleted_at'), 'stations')
            ->where('user_id', (string) $emp->user_id)
            ->orderByDesc('at')->orderByDesc('id')->limit($limit)
            ->get(['id', 'station_id', 'action', 'at', 'by_id', 'note']);

        $stationNames = hub_ref_labels('stations', $rows->pluck('station_id')->filter()->unique()->all());
        $actorNames = hub_ref_labels('users', $rows->pluck('by_id')->filter()->unique()->all());

        return $rows->map(function ($r) use ($stationNames, $actorNames) {
            $r->station_code = $stationNames[$r->station_id] ?? '—';
            $r->actor_name = $actorNames[$r->by_id] ?? null;

            return $r;
        });
    }

    /** تاريخُ العهدة (§11) — من `asset_custody` بحساب الموظف (استلام/إعادة/نقل) */
    public function custodyHistory(Employee $emp, $u, int $limit = 20): Collection
    {
        $own = (string) $emp->user_id === (string) $u?->id;
        if (! $this->account($emp, $u) || ! hub_can($u, 'assets', 'v') || (! $own && FieldMask::hidden('assets', 'holderId', $u))) return collect();

        $rows = hub_scope(DB::table('asset_custody')->whereNull('deleted_at'), 'assets')
            ->where('user_id', (string) $emp->user_id)
            ->orderByDesc('at')->orderByDesc('id')->limit($limit)
            ->get(['id', 'asset_id', 'action', 'at', 'by_id', 'note']);

        $assetNames = hub_ref_labels('assets', $rows->pluck('asset_id')->filter()->unique()->all());
        $actorNames = hub_ref_labels('users', $rows->pluck('by_id')->filter()->unique()->all());

        return $rows->map(function ($r) use ($assetNames, $actorNames) {
            $r->asset_name = $assetNames[$r->asset_id] ?? '—';
            $r->actor_name = $actorNames[$r->by_id] ?? null;

            return $r;
        });
    }

    /**
     * النشاطُ المنطَّق (§17) — أحداثٌ تشغيليّةٌ **مصرَّحةٌ لكلِّ نوع** (محطة/عهدة)، مدموجةٌ
     * ومرتّبةٌ زمنيّاً ومقيَّدة. **ليس مسحاً شاملاً** (§461): لا زياراتِ صفحاتٍ ولا تخابر.
     */
    public function activity(Employee $emp, $u, int $limit = 15): Collection
    {
        $events = collect();

        foreach ($this->stationHistory($emp, $u, $limit) as $s) {
            $events->push(['at' => $s->at, 'icon' => '🪑', 'kind' => 'محطة',
                'text' => ($s->action === 'assign' ? 'أُسنِد لمحطة ' : 'أُخلي من محطة ') . $s->station_code,
                'actor' => $s->actor_name]);
        }
        foreach ($this->custodyHistory($emp, $u, $limit) as $c) {
            $events->push(['at' => $c->at, 'icon' => '💻', 'kind' => 'عهدة',
                'text' => $c->action . ' — ' . $c->asset_name, 'actor' => $c->actor_name]);
        }

        return $events->sortByDesc('at')->values()->take($limit);
    }

    /**
     * (§21/§61) تاريخُ التقارير اليوميّة للموظّف — آخرُ N يومٍ مقيَّدةً (لا مسحٌ شامل):
     * لكلِّ يومٍ حالةُ الحضورِ والتقريرِ والأثرِ المحتسَب من المُحلِّلِ المركزيّ (§101).
     * محروسٌ بـ`updates:v` عند التبويب (كسائرِ تبويبات ٣٦٠)؛ القراءةُ عبرَ الموظّفِ نفسِه.
     */
    public function dailyReports(Employee $emp, $u, int $days = 14): array
    {
        if (! hub_can($u, 'updates', 'v')) return [];
        // **بياناتُ الحضورِ خلفَ صلاحيتِها** (Permissions 360 · 09.1): التبويبُ محروسٌ بـ
        // updates:v، لكنّ وقتَ الحضور/الانصرافِ والحضورَ الفعليَّ والتأخّرَ بياناتُ حضورٍ —
        // تُحجَبُ عمّن لا يملكُ attend:v (تُصفَّرُ لا تُحذَفُ الصفَّ كي يبقى سجلُّ التقرير).
        $seeAttend = hub_can($u, 'attend', 'v');
        $mask = new DayMask($u);   // ومن حُجبت عنه حقولٌ من اليوم يقرؤه بلاها، إلا يومَ نفسِه
        $out = [];
        $cursor = \App\Support\Platform\BusinessDate::now();
        for ($i = 0; $i < max(1, min(60, $days)); $i++) {
            $date = $cursor->copy()->subDays($i)->toDateString();
            $c = $mask->cell(\App\Support\Workforce\DailyWorkCompliance::resolve($emp, $date));
            // أيامٌ بلا حضورٍ ولا تقريرٍ ولا إجازةٍ تُتخطّى (لا صفوفَ فارغة) — وتُتخطّى بما يراه القارئ:
            // صفٌّ يظهر ليومٍ حُجبت أسبابُه يقول «كان في إجازة»
            if (! $c['checked_in'] && ! $c['report_submitted'] && ! $c['on_leave']) continue;
            $out[] = [
                'date' => $date,
                'hid' => $c['hid'],
                'physical' => $seeAttend ? $c['labels']['physical'] : null,
                'time_in' => $seeAttend ? $c['time_in'] : null,
                'time_out' => $seeAttend ? $c['time_out'] : null,
                'compliance' => $c['labels']['compliance'],
                'effective' => $c['labels']['effective'],
                'effective_key' => $c['effective'],
                'report_count' => $c['report_count'],
                'reported_hours' => $c['reported_hours'],
                'projects' => $c['projects'],
                'late' => $seeAttend ? $c['late'] : null,
                'review' => $c['review'],
            ];
        }
        return $out;
    }
}
