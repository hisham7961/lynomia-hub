<?php

namespace App\Support\Apps;

use App\Support\Platform\Modules\FieldMask;
use App\Support\Platform\Modules\ProjectLens;

/**
 * محرّكاتٌ نُقلت من `helpers.php` (docs/REORG_PLAN.md §R5) — والدوالُّ العامّةُ بأسمائها
 * باقيةٌ هناك أغلفةً من سطرٍ واحد، فلا Blade ولا متحكّمَ يتغيّر.
 */
final class AppQuality
{
    /** ممَّ يُحسب كلُّ مقياس: حقلٌ واحدٌ محجوبٌ منها يحجب المقياسَ — `null` لا صفر */
    private const FROM = [
        'openBugs' => ['issues' => ['appId', 'status']],
        'critBugs' => ['issues' => ['appId', 'status', 'severity']],
        'fixDays' => ['issues' => ['appId', 'found', 'closed']],
        'tested' => ['feats' => ['projectId', 'test'], 'apps' => ['projectId']],
        'passRate' => ['feats' => ['projectId', 'test'], 'apps' => ['projectId']],
        'incidents' => ['incidents' => ['appId']],
        'mttr' => ['incidents' => ['appId', 'downtimeMin']],
        'deploys' => ['deploys' => ['appId']],
        'rollback' => ['deploys' => ['appId', 'status']],
        'lastDeploy' => ['deploys' => ['appId', 'deployedAt']],
    ];

    /** المقاييسُ المحجوبةُ عن القارئ @return list<string> */
    public static function hides($user = null): array
    {
        return array_keys(array_filter(self::FROM, function (array $from) use ($user) {
            foreach ($from as $module => $keys) if (FieldMask::hidden($module, $keys, $user)) return true;

            return false;
        }));
    }

    /**
     * جودة البرمجيات لكل تطبيق — تجميع فوق ما يُسجَّل أصلاً:
     * الأخطاء المفتوحة والحرجة وزمن حلها، نجاح الاختبارات من خطة العمل،
     * الأعطال بعد النشر من سجل الحوادث، ومعدل التراجع من سجل النشر.
     */
    public static function perApp(bool $fresh = false, ?string $projectId = null): array
    {
        // صلاحية الوحدة أولاً: hub_scope يُنطّق بالمشاريع ولا يقرأ مصفوفة
        // الصلاحيات، فمن يحمل عَلَم «المتابعة» بلا صلاحية رؤية التطبيقات كان
        // يرى أسماءها وأرقامها كاملةً في هذه اللوحة.
        $u = auth()->user();
        if ($u && ! hub_can($u, 'apps', 'v')) return [];

        // ومفتاحٌ عامّ فوق استعلامٍ مُنطَّق بـhub_scope كان يُقدّم أرقام مستخدمٍ
        // لآخر. والمفتاحُ يحمل ختمَ الدور: تعديلُ حقوله المحجوبة يُسقط ما خُبِّئ قبله
        $key = hub_scope_key('quality:apps') . hub_lens_key($projectId);
        if ($fresh) \Illuminate\Support\Facades\Cache::forget($key);

        return \Illuminate\Support\Facades\Cache::remember($key, 300, function () use ($projectId) {
            $DB = \Illuminate\Support\Facades\DB::class;
            $closed = hub_closed_states();
            // الترشيح **داخل** الاستعلام قبل القصّ: ترشيحٌ بعده يُخفي تطبيقات
            // المشروع الواقعة خارج أول ٨٠ اسماً أبجدياً بلا أثر
            $apps = hub_scope(\Illuminate\Support\Facades\DB::table('applications')->whereNull('deleted_at'), 'apps')
                ->when($projectId && ! ProjectLens::blind('apps'), fn ($q) => $q->where('project_id', $projectId))
                ->orderBy('name')->limit(80)->get(['id', 'name', 'ver', 'status', 'project_id',
                    'downloads', 'rating', 'reviews', 'auto_store']);
            if ($apps->isEmpty()) return [];
            FieldMask::rows('apps', $apps);
            $hides = self::hides();

            $ids = $apps->pluck('id')->all();
            $pids = $apps->pluck('project_id')->filter()->all();

            $iss = \Illuminate\Support\Facades\DB::table('issues')->whereNull('deleted_at')
                ->whereIn('app_id', $ids)->get(['app_id', 'severity', 'status', 'found', 'closed']);

            // الحوادث ٩٠ يوماً: عدّها ومتوسط زمن تعافيها (MTTR) — كان زمن التعطل
            // المسجَّل لا يُحوَّل إلى مؤشرٍ واحد رغم توفره في كل حادثة
            $inc = \Illuminate\Support\Facades\Schema::hasTable('incidents')
                ? \Illuminate\Support\Facades\DB::table('incidents')->whereNull('deleted_at')
                    ->whereIn('app_id', $ids)->where('created_at', '>=', now()->subDays(90))
                    ->selectRaw('app_id, COUNT(*) n, AVG(downtime_min) mttr')
                    ->groupBy('app_id')->get()->keyBy('app_id')
                : collect();

            $dep = \Illuminate\Support\Facades\Schema::hasTable('deployments')
                ? \Illuminate\Support\Facades\DB::table('deployments')->whereNull('deleted_at')
                    ->whereIn('app_id', $ids)->get(['app_id', 'status', 'deployed_at'])
                : collect();

            $feats = $pids ? \Illuminate\Support\Facades\DB::table('plan_items')->whereNull('deleted_at')
                ->whereIn('project_id', $pids)->whereNotNull('test')->where('test', '!=', '')
                ->get(['project_id', 'test']) : collect();

            // كل سلاسل المتاجر باستعلامٍ واحد بدل ~١٠ لكل تطبيق
            $preMetrics = hub_metric_bulk_series('apps', $ids, ['downloads', 'rating', 'reviews'], 30);

            $out = [];
            foreach ($apps as $a) {
                $mine = $iss->where('app_id', $a->id);
                $open = $mine->filter(fn ($i) => ! in_array((string) $i->status, $closed, true));

                // متوسط زمن الحل بالأيام للأخطاء المغلقة بتاريخين
                $days = $mine->filter(fn ($i) => $i->found && $i->closed && (string) $i->closed >= (string) $i->found)
                    ->map(fn ($i) => \Illuminate\Support\Carbon::parse($i->found)
                        ->diffInDays(\Illuminate\Support\Carbon::parse($i->closed)));

                $ft = $a->project_id ? $feats->where('project_id', $a->project_id) : collect();
                $pass = $ft->filter(fn ($f) => in_array((string) $f->test, ['نجح', 'ناجح', 'مرّ'], true))->count();

                $dp = $dep->where('app_id', $a->id);
                $rolled = $dp->filter(fn ($d) => in_array((string) $d->status, ['متراجع عنه', 'فشل'], true))->count();

                $row = [
                    'id' => $a->id, 'name' => FieldMask::title('apps', $a), 'ver' => $a->ver, 'status' => $a->status,
                    'openBugs' => $open->count(),
                    'critBugs' => $open->filter(fn ($i) => in_array((string) $i->severity, ['حرجة', 'حرج', 'عالية'], true))->count(),
                    'fixDays'  => $days->count() ? round($days->avg(), 1) : null,
                    'tested'   => $ft->count(),
                    'passRate' => $ft->count() ? (int) round($pass / $ft->count() * 100) : null,
                    'incidents' => (int) ($inc[$a->id]->n ?? 0),
                    'mttr' => isset($inc[$a->id]->mttr) && $inc[$a->id]->mttr !== null
                        ? (int) round((float) $inc[$a->id]->mttr) : null,
                    'deploys'  => $dp->count(),
                    'rollback' => $dp->count() ? (int) round($rolled / $dp->count() * 100) : null,
                    'lastDeploy' => $dp->max('deployed_at'),
                    // واقع المتاجر: جودةٌ داخلية بلا تحميلٍ ولا تقييمٍ نصفُ صورة.
                    // السلاسل مُجهَّزة دفعةً واحدة أعلاه — لا استعلام لكل صف.
                    'store' => hub_app_store($a, 30, $preMetrics[$a->id] ?? []),
                    'hidden' => $hides,
                ];
                foreach ($hides as $m) $row[$m] = null;
                $out[] = $row;
            }

            return $out;
        });
    }
}
