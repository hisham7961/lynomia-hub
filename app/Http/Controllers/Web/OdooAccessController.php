<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\OdooConnection;
use App\Support\Sources\Odoo\ConnectionPurge;
use App\Support\Sources\Odoo\PrivateRoute;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * **ما يلزمه تأكيدُ الهوية على اتصال أودو**: الإذنُ بوجهةٍ داخل شبكةٍ خاصة، ومسحُ ما استُورد منه.
 *
 * والمعرّفُ معرّفُ خادم، أو `default` لاتصال الإعدادات. والإغلاقُ بلا تأكيد: يمنع ولا يفتح.
 *
 * والقيدُ يحمل رقمَ الإذن لا عنوانَه: يقرأ السجلَّ من ليس مالكاً، والعنوانُ في بطاقة الاتصال برقمه.
 */
class OdooAccessController extends Controller
{
    public const AUDIT_ALLOW = 'إذن وجهة خاصة لاتصال أودو';
    public const AUDIT_CLOSE = 'إغلاق وجهة خاصة لاتصال أودو';

    private function gate(): void
    {
        abort_unless(hub_is_owner(), 403, 'إدارة اتصالات أودو للمالكين فقط');
    }

    /** الاسمُ للتدقيق والرسالة، و404 لما ليس اتصالاً قائماً */
    private function name(string $id): string
    {
        return (string) (OdooConnection::byRoute($id)->name ?? abort(404));
    }

    public function allow(Request $r, string $id): RedirectResponse
    {
        $this->gate();
        if ($stop = hub_require_stepup(route('integrations.odoo', ['allow' => $id], false))) return $stop;
        $name = $this->name($id);
        $route = PrivateRoute::of($id) ?? abort(404);
        $again = redirect()->route('integrations.odoo', ['allow' => $id]);

        // الشهادةُ لا تعود إلى النموذج عبر الجلسة: قد يُلصق مكانَها مفتاحٌ خاصٌّ بالخطأ
        $v = Validator::make($r->all(), ['reason' => ['required', 'string', 'max:300'], 'certificate' => ['nullable', 'string', 'max:20000'], 'seen' => ['required', 'string', 'size:64']],
            [], ['reason' => 'السبب', 'certificate' => 'الشهادة', 'seen' => 'الوجهة المعروضة']);
        if ($v->fails()) return $again->withErrors($v)->withInput($r->only('reason'));
        $d = $v->validated();
        if (($why = PrivateRoute::allow($route, $d['seen'], $d['reason'], $d['certificate'] ?? null, $r->user())) !== null) {
            return $again->withErrors(['route' => $why])->withInput($r->only('reason'));
        }
        $route->refresh();
        hub_audit(self::AUDIT_ALLOW, 'settings', null, $name, ['company_id' => null, 'after' => array_filter(['route' => $route->id, 'reason' => $route->reason, 'certificate' => $route->fingerprint])]);

        return redirect()->route('integrations.odoo')->with('ok', 'أُذن لاتصال «' . $name . '» وحدَه أن يبلغ ' . $route->origin() . ' — اختبره الآن');
    }

    public function close(string $id): RedirectResponse
    {
        $this->gate();
        $name = $this->name($id);
        $route = PrivateRoute::of($id);
        if (PrivateRoute::drop($id)) hub_audit(self::AUDIT_CLOSE, 'settings', null, $name, ['company_id' => null, 'before' => ['route' => $route?->id, 'allowed' => $route?->allowed_at !== null]]);

        return redirect()->route('integrations.odoo')->with('ok', $route !== null && $route->allowed_at === null ? 'أُلغي طلبُ الإذن لاتصال «' . $name . '»'
            : 'أُغلقت الوجهةُ الخاصة لاتصال «' . $name . '»، ويُرفض النداءُ التالي إليها');
    }

    public function purge(Request $r, string $id): RedirectResponse
    {
        $this->gate();
        if ($stop = hub_require_stepup(route('integrations.odoo', ['purge' => $id], false))) return $stop;
        $c = ConnectionPurge::target($id);
        if ($c === null) return redirect()->route('integrations.odoo')->with('ok', 'لا بياناتَ مستوردةً باقيةٌ لهذا الاتصال');
        $again = redirect()->route('integrations.odoo', ['purge' => $id]);
        if (trim(hub_str($r->input('name'))) !== trim((string) $c->name)) return $again->withErrors(['purge' => 'لم يُمسح شيء: اكتب اسمَ الاتصال كما هو «' . $c->name . '»']);

        $default = $c->fromSettings();

        return match (ConnectionPurge::order($c)) {
            'busy' => $again->withErrors(['purge' => 'استيرادٌ جارٍ من «' . $c->name . '» الآن، فلم يُمسح شيء. أعد المحاولة بعد انتهائه (دقائق)']),
            'partial' => redirect()->route('integrations.odoo')->with('ok', 'بدأ مسحُ ما استُورد من «' . $c->name . '» وخرج من الأرقام، وتُكمله المهمّةُ المجدولة خلال ربع ساعة'),
            default => redirect()->route('integrations.odoo')->with('ok', 'مُسح ما استُورد من «' . $c->name . '»' . ($default ? '. وبقي الاتصالُ الافتراضي وبطاقاتُه كما هي' : ' وحُذف الاتصال')),
        };
    }
}
