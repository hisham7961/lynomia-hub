<?php

namespace App\Support\Collaboration;

use App\Models\AlertRule;
use App\Models\Approval;
use App\Models\HubNotification;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Support\Mobile\PushService;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\Approvals\ApprovalChain;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;

/**
 * **رسالةٌ أُجّلت إلى نهاية الهدوء**: يُسأل عند الإفراج عنها هل بقي سببُها، وتُرسل بالشرط الذي تُرسل به نهاراً:
 * ما يحمل نصَّه يُسأل عن حقِّ صاحبه فيه، وما يحمل عنوانَ نوعه ورابطَه وحدهما (الدفعُ، وما طلبه صاحبُه على تلجرامه
 * أو بريده) يُسأل عن قناته المختارة. وما زال سببُه لا يُرسل ويُقال لماذا، والجرسُ يحمله كما هو.
 */
final class HeldMessage
{
    /** لماذا لا تُرسل؟ null إن بقي سببُها */
    public static function moot(OutboxMessage $m): ?string
    {
        $n = $m->notification_id === null ? null : HubNotification::find($m->notification_id);
        if ($m->notification_id !== null && $n === null) return 'حُذف إشعارُها';
        $to = $n === null ? $m->user_id : $n->user_id;
        $u = $to === null ? null : User::with('role')->find($to);
        if ($to !== null && ($u === null || ! $u->isActive())) return 'حسابُ صاحبها غيرُ نشط';
        if ($n !== null && $u !== null) {
            $bare = $m->channel === 'push' || $m->isPersonal();
            if ($bare && ! NotificationChannels::wants($u, $n->kind, (string) $m->channel)) return 'أطفأ صاحبُها هذه القناة لهذا النوع';
            if ($m->channel !== 'push' && $bare && ($shut = NotificationChannels::closed($u, (string) $m->channel)) !== null) return $shut;
            if ($n->read) return 'قرأها صاحبُها في الجرس';
            if (! $bare && hub_notification_text($u, $n) !== (string) $n->text) return 'لم يعد لصاحبها أن يراها';
            if (($why = self::gone($n)) !== null) return $why;
        }

        return str_starts_with((string) $m->kind, 'rule:') ? self::ruleOff(substr((string) $m->kind, 5), $n, $u) : null;
    }

    /** الإفراجُ عن دفعٍ مؤجَّل: يعيد سببَ ما لم يُدفع */
    public static function push(OutboxMessage $m): ?string
    {
        $n = HubNotification::find($m->notification_id);

        return $n !== null && PushService::release($n) > 0 ? null : 'لا جهازَ مسجَّلاً لصاحبها الآن';
    }

    /** ما وراء الإشعار: تنبيهٌ تعافى، أو طلبٌ حُسم وقد كان ينتظر صاحبَ الإشعار، أو سجلٌّ حُذف */
    private static function gone(HubNotification $n): ?string
    {
        if ($n->alert_id !== null && DB::table('alert_instances')->where('id', $n->alert_id)->value('status') === 'resolved') return 'زال سببُها';
        $def = $n->module && $n->record_id ? hub_mod((string) $n->module) : null;
        if (! $def) return null;
        if ($n->module === 'approvals' && NotificationChannels::typeOf($n->kind) === 'approval') {
            $a = Approval::find($n->record_id);
            if ($a !== null && $a->requester() !== (string) $n->user_id && ! $a->isPending()) return 'حُسم الطلب';
            if ($a !== null && $n->kind === ApprovalChain::TURN && $a->turn_id !== (string) $n->user_id) return 'انتقل الدورُ إلى غيره';
        }
        $row = DB::table($def['table'])->where('id', $n->record_id);
        if (SchemaCache::hasColumn($def['table'], 'deleted_at')) $row->whereNull('deleted_at');

        return $row->exists() ? null : 'حُذف ما كُتبت عنه';
    }

    /** قاعدةٌ أُوقفت، أو لم يعد شرطُها قائماً على ذلك السجل، أو خرج السجلُّ من نطاق من يصله نصُّها */
    private static function ruleOff(string $ruleId, ?HubNotification $n, ?User $u): ?string
    {
        $rule = AlertRule::find($ruleId);
        if ($rule === null || $rule->status !== 'مفعّلة') return 'أُوقفت قاعدتُها';
        if (filled($rule->source) || ! $n?->record_id) return null;
        if (! (new AlertEngine())->stillTrue($rule, (string) $n->record_id)) return 'زال سببُها';
        $table = hub_mod((string) $rule->mod)['table'] ?? null;

        return $u === null || $table === null || hub_scope(DB::table($table)->where('id', $n->record_id), (string) $rule->mod, $u)->exists() ? null : 'لم يعد لصاحبها أن يراها';
    }
}
