<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Application;
use Illuminate\Support\Facades\DB;

/**
 * مركز التطبيق: النسخة وحالات مراجعة المتاجر، نسبة الإنجاز الحية،
 * خط زمني للإصدارات، الأعطال والتذاكر المفتوحة، وبنود الخطة بأوزانها.
 */
class AppCenterController extends Controller
{
    public function show(string $id)
    {
        abort_unless(hub_can(auth()->user(), 'apps', 'v'), 403);
        $app = hub_scope(Application::query(), 'apps')->findOrFail($id);
        \App\Support\Access\RecordReads::saw('apps', (string) $app->id, 'page');

        // نسبة الإنجاز من مشروع التطبيق
        $progress = $app->project_id ? hub_progress($app->project_id) : null;
        $project  = $app->project_id
            ? DB::table('projects')->where('id', $app->project_id)->first(['id', 'name'])
            : null;

        // **الصلاحيةُ قبل النطاق** (v2.317): كان النطاقُ وحده مفروضاً على الأبناء،
        // فيكفي `apps:v` لقراءة عناوينِ أربع وحداتٍ لا رايةَ للمستخدم عليها —
        // ورؤيةُ التطبيق ليست رؤيةَ إصداراته وأعطاله وتذاكره وبنود خطته.
        // العدّادُ يُحجب كذلك: الرقمُ وحده يفضح المحجوب.
        $may = fn (string $mk) => hub_can(auth()->user(), $mk, 'v');

        // **والعدُّ منفصلٌ عن العرضِ هنا كما لجارَيه** (W-5): كان `$issuesN`
        // و`$ticketsN` أدناه يفعلانها، و`$releases` تُطبع شارتُها من طولِ
        // الثلاثين المعروضة — فتطبيقُ القاعدةِ في سطرٍ وإغفالُها في الذي يليه
        // شاهدُ أنّه سهوٌ لا اصطلاح.
        $releasesQ = $may('code')
            ? hub_scope(DB::table('code_releases')->whereNull('deleted_at'), 'code')->where('app_id', $app->id)
            : null;
        $releasesN = $releasesQ ? (clone $releasesQ)->count() : 0;
        $releases = $releasesQ
            ? $releasesQ->orderByDesc('date')->orderByDesc('created_at')->limit(30)->get()
            : collect();

        // الأعطال والتذاكر المفتوحة على هذا التطبيق — «مفتوح» من التعريف الموحَّد
        // كل استعلام يُبنى من جديد ومُنطَّقاً — والعدّاد يُنطَّق كذلك وإلا فضح الرقمُ المخفيَّ
        $scoped = fn (string $table, string $mk) => hub_open_scope(
            hub_scope(DB::table($table)->whereNull('deleted_at'), $mk)->where('app_id', $app->id)
        );
        $issues = $may('issues')
            ? $scoped('issues', 'issues')->orderByDesc('created_at')->orderByDesc('id')
                ->limit(6)->get(['id', 'title', 'severity', 'status'])
            : collect();
        $issuesN = $may('issues') ? $scoped('issues', 'issues')->count() : null;
        $tickets = $may('tickets')
            ? $scoped('tickets', 'tickets')->orderByDesc('created_at')->orderByDesc('id')
                ->limit(6)->get(['id', 'subject', 'priority', 'status'])
            : collect();
        $ticketsN = $may('tickets') ? $scoped('tickets', 'tickets')->count() : null;

        // أثقل بنود الخطة — مصدر النسبة أمام الفريق
        $feats = ($app->project_id && $may('feats'))
            ? hub_scope(DB::table('plan_items')->whereNull('deleted_at'), 'feats')
                ->where('project_id', $app->project_id)
                ->tap(fn ($q) => hub_open_scope($q))
                ->orderByDesc('weight')->limit(10)
                ->get(['id', 'title', 'type', 'weight', 'progress', 'status', 'test'])
            : collect();

        // ما يراه المستخدمُ في المتجر: لقطاتُه ووصفُه وما ينقص قبل النشر
        $shots = \App\Support\Apps\AppStudio::shots($app);
        $desc = \App\Support\Apps\AppStudio::description($app);
        $ready = \App\Support\Apps\AppStudio::readiness($app, $shots);

        return view('app-center.show', compact('app', 'progress', 'project', 'releases', 'releasesN',
            'issues', 'issuesN', 'tickets', 'ticketsN', 'feats', 'shots', 'desc', 'ready'));
    }
}
