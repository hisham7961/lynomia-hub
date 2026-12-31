<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Documents\Privilege;
use App\Support\Platform\InformationArchitecture;
use App\Support\Platform\Workspaces;
use Illuminate\Support\Facades\Cache;

/**
 * صفحة مساحة العمل المركزية (CTO م2): ملخص المجال في شاشة واحدة —
 * مؤشرات حقيقية (لا نسب مزعومة)، بطاقات الوحدات بعداداتها المنطّقة،
 * إجراءات سريعة بالصلاحية، آخر النشاط من سجل التدقيق، وتنبيهات الانتهاء.
 * كل الأرقام عبر hub_scope فلا تفضح المساحةُ ما يحجبه العزل.
 */
class WorkspaceController extends Controller
{
    public function show(string $key)
    {
        $u = auth()->user();
        $ws = Workspaces::find($key, $u);
        abort_unless($ws, 404);

        // بطاقات الوحدات: عدّاد منطّق لكل وحدة — مخبأ 120 ثانية بمفتاح المستخدم
        // والشركة النشطة (تغيّر الصلاحيات أو الشركة يغيّر المفتاح فلا تسريب أرقام)
        // **والدورُ وختمُه في المفتاح** (v2.341): كان بالمستخدم والشركة وحدهما
        // والتعليقُ فوقه يَعِد بأن «تغيّر الصلاحيات يغيّر المفتاح» — ولا يغيّره.
        // فسحبُ صلاحيةِ عرضٍ عن دورٍ يُبقي الأرقامَ المعروضة على حالها دقيقتين،
        // وهي أرقامُ ما لم يعد يُرى.
        $cacheKey = 'ws:' . $key . ':u:' . $u->id . ':r:' . (string) ($u->role_id ?? '')
                  . hub_data_stamp(['roles']) . ':c:' . (string) session('hub.company', '');
        $cards = Cache::remember($cacheKey, 120, function () use ($ws) {
            $out = [];
            foreach ($ws['modules'] as $mk) {
                $def = hub_mod($mk);
                $cls = '\\App\\Models\\' . $def['model'];
                if (! class_exists($cls)) continue;
                $q = hub_scope($cls::query(), $mk);
                $out[$mk] = [
                    'count' => (clone $q)->count(),
                    'week' => (clone $q)->where('created_at', '>=', now()->subDays(7))->count(),
                ];
            }

            return $out;
        });

        // آخر النشاط في وحدات المساحة — من سجل التدقيق.
        // **العزل الصارم أولاً**: كان الترشيح بالشركة **النشطة** وحدها، فمن لم
        // يختر شركةً (وهو الوضع الافتراضي) يقرأ أسماء سجلات الشركات كلها.
        $activity = Privilege::audits(\App\Models\AuditEntry::whereIn('module', $ws['modules']), auth()->user())
            // **نطاق المشاريع أولاً**: كان الترشيح بالوحدة والشركة فقط، فالمحدود
            // بالنطاق يقرأ أسماء سجلات مشاريعَ لا يراها (نظير عزل الشركات في v2.187
            // مع إغفال المشاريع). القيد يحمل project_id منذ سمة Auditable.
            ->when(hub_scoped(auth()->user()), function ($q) {
                $u = auth()->user();
                $q->where(fn ($w) => $w->where('user_id', $u->id)
                    ->orWhereIn('project_id', $u->visibleProjectIds()));
            })
            ->when(hub_company_ids() !== null, function ($q) {
                $ids = hub_company_ids();
                $uid = auth()->id();
                $q->where(fn ($w) => $w->whereIn('company_id', $ids)
                    ->orWhere(fn ($y) => $y->whereNull('company_id')->where('user_id', $uid)));
            })
            ->when((string) session('hub.company', ''), fn ($q, $c) => $q->where(
                fn ($w) => $w->where('company_id', $c)->orWhereNull('company_id')))
            ->orderByDesc('created_at')->limit(8)->get();
        \App\Support\Insights\ActivityFeed::named($activity);
        $actors = \App\Models\User::whereIn('id', $activity->pluck('user_id')->filter())->pluck('name', 'id');

        // تنبيهات الانتهاء الخاصة بوحدات هذه المساحة — من الرادار القائم بصلاحيات المستخدم
        // الانتماءُ للمساحةِ يُسأل عن **الإعلان** لا عن الصلاحيّة (F1): الصفوفُ
        // رُشّحت في `hub_expiry` أصلاً، وفيها صفُّ صاحبِ الشأنِ بلا `hub_can`.
        $wsModules = $ws['allModules'] ?? $ws['modules'];
        /*
         * **العدّادُ يعدّ الواقعَ والمسرودُ يبقى مقصوصاً** (W-4 · الطور ١٦٧).
         * كانت إحصائيّةُ «يستحق أو ينتهي» في الأعلى تقرأ `$expiry->count()`
         * **بعد** `take(6)` — فمساحةٌ فيها عشرون انتهاءً تقول «٦»، وفوقها في
         * القالبِ تعليقٌ يَعِد: «مجاميع محسوبة فعلاً لا نسب مزعومة». وجارتاها
         * في الصفِّ مجموعان حقيقيّان، فالثالثةُ وحدَها كانت تقيس مساحةَ العرض.
         *
         * وهو صنفُ W-1 عائداً: الخطأُ في اتّجاهِ التهوينِ دائماً — كلّما ازداد
         * الواقعُ ثبت الرقمُ على سقفِه، فيعمى المؤشّرُ كلّما ازدادت الحاجةُ إليه.
         *
         * **وحدٌّ متبقٍّ مكتوب:** `hub_expiry()` تقصّ عند ٢٠٠ صفٍّ (الأقربُ
         * انتهاءً أوّلاً) قبل أن يصل الترشيحُ هنا.
         */
        $expAll = collect(hub_expiry(false, $u))
            ->filter(fn ($i) => in_array($i['module'] ?? '', $wsModules, true))
            ->values();
        $expiryN = $expAll->count();
        $expiry  = $expAll->take(6)->values();

        // شارة الانتباه لكل وحدة: كم يستحق/تأخّر فيها — القُمرة تقول أين يُنظر
        // لا كم يوجد فقط. من الرادار نفسه (مخبّأ) فلا استعلامَ إضافي.
        $attention = Workspaces::attentionByModule($u);

        // تخطيطُ IA: نفسُ وحدات/مراكز المساحة موزّعةً على أقسام مجالها (P3 — عرضٌ فقط،
        // لا مصدرٌ ثانٍ ولا إعادةُ تصفية: hub_scope/hub_can طُبّقا سلفاً في Workspaces::for)
        $layout = InformationArchitecture::make()->workspaceLayout($u, $key);

        return view('workspaces.show', [
            'ws' => $ws, 'cards' => $cards, 'activity' => $activity, 'expiryN' => $expiryN,
            'actors' => $actors, 'expiry' => $expiry, 'attention' => $attention,
            'withheld' => \App\Support\Insights\ExpiryRadar::withheld($u, $wsModules),
            'all' => Workspaces::for($u), 'layout' => $layout,
        ]);
    }
}
