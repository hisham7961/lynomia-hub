<?php

namespace App\Support\Collaboration;

use App\Models\HubNotification;

/**
 * أولويةُ الإشعار مشتقّةٌ من نوعه: قرارٌ ينتظرك، ثم ما وُجِّه إليك، ثم ما يُنذر، ثم ما هو للعلم.
 * عرضٌ فقط — لا عمودَ جديداً ولا أثرَ في الإرسال، وكلُّ استعلامٍ هنا على إشعارات القارئ نفسِه.
 */
class NotificationInbox
{
    public const LANES = [
        'decide' => ['name' => 'قرارات', 'hue' => 'violet', 'kinds' => ['approval', 'approval_due', 'approval_turn', 'leave', 'ack', 'policy', 'exec_brief', 'quote_approval']],
        'me'     => ['name' => 'موجّه إليك', 'hue' => 'aqua', 'kinds' => ['mention', 'reply', 'dm', 'assign', 'task', 'ticket', 'followup', 'followup_team', 'custody', 'daily_report_missing', 'report']],
        'alert'  => ['name' => 'تنبيهات', 'hue' => 'coral', 'kinds' => ['error', 'sec', 'security', 'sla', 'flow', 'alert', 'incident']],
        'info'   => ['name' => 'للعلم', 'hue' => 'graphite', 'kinds' => []],
    ];

    public static function lane(HubNotification $n): string
    {
        $k = (string) $n->kind;
        if (str_starts_with($k, 'rule:') || str_starts_with($k, 'auditor-')) return 'alert';
        foreach (self::LANES as $lane => $def) if (in_array($k, $def['kinds'], true)) return $lane;

        return 'info';
    }

    public static function query(string $userId, ?string $lane = null)
    {
        $q = HubNotification::where('user_id', $userId);
        if (! isset(self::LANES[$lane ?? ''])) return $q;
        $rules = fn ($w) => $w->where('kind', 'like', 'rule:%')->orWhere('kind', 'like', 'auditor-%');
        if ($lane !== 'info') {
            return $q->where(function ($w) use ($lane, $rules) {
                $w->whereIn('kind', self::LANES[$lane]['kinds']);
                if ($lane === 'alert') $w->orWhere($rules);
            });
        }
        $known = array_merge(...array_values(array_column(self::LANES, 'kinds')));

        return $q->where(fn ($w) => $w->whereNull('kind')->orWhere(
            fn ($x) => $x->whereNotIn('kind', $known)->whereNot($rules)));
    }

    /** غيرُ المقروء وكلُّه في كل أولوية: استعلامٌ واحدٌ مجمّعٌ بالنوع */
    public static function counts(string $userId): array
    {
        $out = array_fill_keys(array_keys(self::LANES), ['all' => 0, 'new' => 0]);
        $rows = HubNotification::where('user_id', $userId)
            ->selectRaw('kind, count(*) as n, sum(case when ' . (new HubNotification)->getConnection()->getQueryGrammar()->wrap('read') . ' = 0 then 1 else 0 end) as fresh')
            ->groupBy('kind')->get();
        foreach ($rows as $r) {
            $l = self::lane($r);
            $out[$l]['all'] += (int) $r->n;
            $out[$l]['new'] += (int) $r->fresh;
        }

        return $out;
    }

    /** السجلُّ وراء الإشعار — بنطاق القارئ وصلاحيته اليوم، وإلا فلا شيء */
    public static function record(HubNotification $n, $user): ?object
    {
        $def = $n->module ? hub_mod((string) $n->module) : null;
        if (! $def || ! $n->record_id || ! hub_can($user, (string) $n->module, 'v')) return null;
        if ($n->module === 'endpoints' && ! hub_fleet_ok($user)) return null;   // بوّابةُ الأسطول كصفحة الجهاز نفسِها
        $class = '\\App\\Models\\' . $def['model'];

        return hub_scope($class::query(), (string) $n->module, $user)->whereKey($n->record_id)->first();
    }
}
