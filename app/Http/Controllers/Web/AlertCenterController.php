<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Ops\AlertFindings;
use App\Support\Platform\Severity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **مركزُ التنبيهات** (WP-6.3 · §9.3) — حالةُ التنبيه لا سيلُ إشعاراته.
 *
 * الجرسُ يقول «حدث شيء» ثم يُقلَّم؛ وهنا **ذاكرةُ الشرط** (`alert_instances`):
 * متى ظهر أولَ مرة، كم تكرّر، من أقرّ به، ومتى تعافى — صفٌّ واحد لكل شرطٍ حيّ.
 *
 * التفويض (ق١): القراءةُ للمالك أو حامل monitor؛ والفعلُ (إقرار/فتحُ حادثة)
 * للمالك وحدَه + قيدُ تدقيق. **الإقرارُ سكّةٌ واحدة** (ق٣ + critic #5): يعيش في
 * `alert_instances.acknowledged_by/at` وحدَه — لا صفَّ ثانياً في `signal_states`.
 *
 * الاسمُ `alerts.center` — فالاسم `alerts` مملوكٌ لرادار «ينتهي قريباً» القائم.
 */
class AlertCenterController extends Controller
{
    protected function readGate(): void
    {
        abort_unless(hub_is_owner() || hub_monitor_group('secOps'), 403, 'مركزُ التنبيهات للمالك أو حامل علم المراقبة');
    }

    protected function gate(): void
    {
        abort_unless(hub_is_owner(), 403, 'الفعلُ على التنبيه للمالك وحدَه');
    }

    public function index(Request $r)
    {
        $this->readGate();
        abort_unless(Schema::hasTable('alert_instances'), 404);

        $st = hub_str($r->query('st'));
        $sev = in_array($r->query('sev'), Severity::LEVELS, true) ? $r->query('sev') : '';

        // الصفوفُ والعدّادات من مصدرٍ واحدٍ منطَّقٍ بشركة القارئ ووحداته
        $seen = fn () => AlertFindings::visible(DB::table('alert_instances'));
        $q = $seen()
            ->when($st !== '', fn ($w) => $w->where('status', $st))
            ->when($sev !== '', fn ($w) => $w->where('severity', $sev));

        // الأحدثُ رصداً أولاً — والفهرسُ (status, severity, last_at) يخدم التصفية
        $rows = $q->orderByDesc('last_at')->orderByDesc('id')->paginate(25)->withQueryString();

        // غيرُ المالك (monitor) يقرأ مطموسَ البريد — العناوينُ تُعرض <bdi> كما في مركز الأمن
        if (! hub_is_owner()) {
            $rows->getCollection()->transform(function ($i) {
                AlertFindings::redact($i);
                $i->body = filled($i->body ?? null) ? \App\Support\Security\SecurityFindings::maskPII((string) $i->body) : null;
                $i->title = \App\Support\Security\SecurityFindings::maskPII((string) $i->title);
                $i->subject = $i->subject !== null ? \App\Support\Security\SecurityFindings::maskPII((string) $i->subject) : null;

                return $i;
            });
        }

        $kpi = [
            'triggered'    => (int) $seen()->where('status', 'triggered')->count(),
            'acknowledged' => (int) $seen()->where('status', 'acknowledged')->count(),
            'critical'     => (int) $seen()->where('status', '!=', 'resolved')->where('severity', 'critical')->count(),
            'resolved7'    => (int) $seen()->where('status', 'resolved')->where('resolved_at', '>=', now()->subDays(7))->count(),
        ];

        // أسماءُ القواعد للربط — دفعةً واحدة لا لكل صف
        $ruleNames = DB::table('alert_rules')
            ->whereIn('id', $rows->getCollection()->pluck('rule_id')->filter()->unique()->values()->all() ?: ['-'])
            ->pluck('name', 'id');

        return view('alerts.center', [
            'rows' => $rows, 'kpi' => $kpi, 'st' => $st, 'sev' => $sev,
            'ruleNames' => $ruleNames, 'isOwner' => hub_is_owner(),
        ]);
    }

    /** إقرارُ تنبيه: triggered → acknowledged — يوقف تكرارَ الإشعار والعدّادُ يستمرّ */
    public function ack(string $id)
    {
        $this->gate();
        abort_unless(Schema::hasTable('alert_instances'), 404);

        $i = DB::table('alert_instances')->where('id', $id)->first();
        abort_unless($i, 404);
        if ($i->status !== 'triggered') {
            return back()->with('ok', $i->status === 'resolved' ? 'التنبيهُ تعافى أصلاً — لا إقرارَ يلزم' : 'التنبيهُ مُقَرٌّ به أصلاً');
        }

        DB::table('alert_instances')->where('id', $id)->update([
            'status' => 'acknowledged', 'acknowledged_by' => auth()->id(),
            'acknowledged_at' => now(), 'updated_at' => now(),
        ]);
        // سجلُّ النشاط يقرؤه كلُّ الفريق بلا وحدة: وعنوانُ تنبيهِ شركةٍ قد يسمّي عميلاً أو صنفاً
        hub_audit('إقرار تنبيه', null, null, $i->rule_id === null && $i->company_id !== null ? 'تنبيهٌ يخصّ شركةً واحدة' : mb_substr((string) $i->title, 0, 290));

        return back()->with('ok', '👁️ أُقرّ بالتنبيه — الجرسُ يصمت والعدّادُ يستمرّ حتى يزول الشرط');
    }

    /** فتحُ حادثةٍ من تنبيه — عبر hub_open_incident (الناقلُ الواحد) ببصمة مفتاح التنبيه */
    public function incident(string $id)
    {
        $this->gate();
        abort_unless(Schema::hasTable('alert_instances'), 404);

        $i = DB::table('alert_instances')->where('id', $id)->first();
        abort_unless($i, 404);
        if ($i->incident_id && DB::table('incidents')->where('id', $i->incident_id)->whereNull('deleted_at')->exists()) {
            return back()->with('ok', 'للتنبيه حادثةٌ مرتبطةٌ أصلاً');
        }

        // الحوادثُ يقرؤها كلُّ من يملك وحدتَها في كلِّ شركة: فلا يُنقل إليها ما يخصّ شركةً واحدة
        if ($i->rule_id === null && $i->company_id !== null) {
            return back()->with('err', 'هذا تنبيهٌ يخصّ شركةً واحدة، والحوادثُ يراها فريقُ كلِّ الشركات — تابِعه من شاشته');
        }

        $kind = in_array((string) $i->domain, ['system', 'error', 'quality', 'execution', 'business'], true) ? 'ops' : 'security';
        $sevAr = ['critical' => 'حرج', 'high' => 'عالي', 'medium' => 'متوسط', 'low' => 'منخفض', 'info' => 'منخفض'][Severity::normalize($i->severity)];
        $inc = hub_open_incident((string) $i->title, $sevAr, $kind, 'alert:' . $i->dedup_key,
            ['dedup_key' => $i->dedup_key, 'subject' => $i->subject, 'count' => (int) $i->count, 'by' => (string) auth()->id()], 24);
        if (! $inc) {
            return back()->with('err', 'تعذّر فتحُ الحادثة — راجع مركز الأخطاء');
        }

        DB::table('alert_instances')->where('id', $id)->update(['incident_id' => $inc->id, 'updated_at' => now()]);
        hub_audit('فتح حادثة من تنبيه', 'incidents', (string) $inc->id, mb_substr((string) $i->title, 0, 290));

        return redirect()->route('m.show', ['module' => 'incidents', 'id' => $inc->id])
            ->with('ok', '🚨 فُتحت الحادثةُ وربُطت بالتنبيه');
    }
}
