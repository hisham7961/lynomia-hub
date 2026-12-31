<?php

namespace App\Support\Platform;

use App\Support\Insights\ProjectProgress;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * سجل ودجات اللوحة.
 *
 * كانت اللوحة مكتوبة بالكود في موضعين لا يعرف أحدهما الآخر: `DashboardController`
 * يحمل الاستعلامات، و`PrefController::DASH_CARDS` يحمل الأسماء — فإضافة ودجة تعني
 * تعديل ملفين، ونسيان أحدهما يعطي بطاقةً بلا اسم أو اسماً بلا بطاقة.
 *
 * هنا تعريفٌ واحد لكل ودجة: مفتاحها واسمها وشرط رؤيتها ومُحضِّر بياناتها وحجمها
 * الافتراضي. اللوحة الحالية تُبنى منه بسلوك مطابق، وباني اللوحات (المرحلة ٦) يُبنى
 * عليه بلا تغيير في الودجات نفسها.
 *
 * `gate`     من يرى الودجة — يُفحص قبل تشغيل أي استعلام.
 * `resolver` يُعيد بيانات الودجة؛ لا يُنادى إلا بعد اجتياز البوابة.
 * `size`     الحجم الافتراضي بوحدات الشبكة — يستعمله باني اللوحات.
 */
class WidgetRegistry
{
    /** ودجات يسجّلها الملحقون وقت التشغيل */
    protected static array $extra = [];

    /** تسجيل ودجة إضافية أو استبدال قائمة */
    public static function register(string $key, array $def): void
    {
        static::$extra[$key] = $def;
    }

    /** إفراغ المسجَّل يدوياً (للاختبارات) */
    public static function forgetRegistered(): void
    {
        static::$extra = [];
    }

    /** كل التعريفات: المدمجة ثم المسجَّلة */
    public static function definitions(): array
    {
        return array_merge(static::builtin(), static::$extra);
    }

    /** `مفتاح => اسم` — مصدر قائمة الإخفاء في التخصيص */
    public static function labels(): array
    {
        return array_map(fn ($d) => $d['label'], static::definitions());
    }

    public static function get(string $key): ?array
    {
        return static::definitions()[$key] ?? null;
    }

    /** الودجات التي أخفاها المستخدم */
    public static function hiddenFor($user = null): array
    {
        return (array) hub_pref('dash.hidden', [], $user ?? auth()->user());
    }

    /** هل يرى هذا المستخدم هذه الودجة؟ الإخفاء أولاً فلا يُشغَّل استعلامٌ لمخفيّة */
    public static function isVisible(string $key, $user = null): bool
    {
        $user = $user ?? auth()->user();
        $def  = static::get($key);
        if (! $def) return false;
        if (in_array($key, static::hiddenFor($user), true)) return false;

        $gate = $def['gate'] ?? null;

        return $gate ? (bool) $gate($user) : true;
    }

    /** بيانات ودجة، أو `null` إن كانت مخفيّة أو ممنوعة. و`$config` إعدادُ نسختها في لوحةٍ بعينها */
    public static function resolve(string $key, $user = null, array $config = [])
    {
        $user = $user ?? auth()->user();
        if (! static::isVisible($key, $user)) return null;

        $def = static::get($key);

        return isset($def['resolver']) ? ($def['resolver'])($user, $config) : null;
    }

    /** الودجات المرئية لهذا المستخدم: `مفتاح => تعريف` */
    public static function visibleFor($user = null): array
    {
        $user = $user ?? auth()->user();

        return array_filter(static::definitions(),
            fn ($d, $k) => static::isVisible($k, $user), ARRAY_FILTER_USE_BOTH);
    }

    /* ── الودجات المدمجة: نُقلت من DashboardController بلا تغيير في سلوكها ── */

    protected static function builtin(): array
    {
        return [
            // بطاقةُ يوم العمل: حضورٌ وانصرافٌ وبنودُ اليوم — لمن له ملفُّ موظفٍ مربوط
            'checkin' => [
                'label' => '🕗 يومي — الحضور والتقرير',
                'size' => ['w' => 12, 'h' => 1],
                'gate' => fn ($u) => \App\Support\Workforce\Workday::emp($u) !== null,
                'resolver' => fn ($u) => \App\Support\Workforce\Workday::mine($u),
            ],
            // رقمُ تقريرٍ من الكتالوج: يُضاف من صفحته باختياراته، ويُقرأ بحقِّ من ينظر لا من أضاف
            \App\Support\Reports\MetricTile::KEY => [
                'label' => '📊 مؤشرٌ من تقرير',
                'size'  => ['w' => 4, 'h' => 1],
                'gate'  => fn ($u) => $u !== null,
                'configured' => true,
                'resolver' => fn ($u, array $config = []) => \App\Support\Reports\MetricTile::read($u, $config),
            ],
            // صفُّ القرار: أولُ ما ينتظرني فعلاً من الصندوق الموحّد نفسِه (بنطاقه وبوّاباته) — ومنه يُحسم
            'inbox' => [
                'label' => '📥 دورك الآن',
                'size'  => ['w' => 8, 'h' => 2],
                'gate'  => fn ($u) => true,
                'resolver' => function ($u) {
                    $all = \App\Support\Collaboration\Inbox::items($u);

                    // من أين جاء العمل وإلى متى: المصدرُ (التسمية) × الحاوية، للرسم في صدر اللوحة. والموعدُ المحجوبُ طرفٌ وحدَه لا «بعد ذلك»
                    $weave = [];
                    foreach ($all as $i) $weave[$i['label']][$b = empty($i['veil']) ? min(3, $i['bucket']) : 4] = ($weave[$i['label']][$b] ?? 0) + 1;
                    uasort($weave, fn ($a, $b) => array_sum($b) <=> array_sum($a));

                    return ['rows' => array_slice($all, 0, 6), 'total' => count($all), 'weave' => $weave,
                        'today' => count(array_filter($all, fn ($i) => $i['bucket'] === 1)), 'veil' => count(array_filter($all, fn ($i) => ! empty($i['veil']))),
                        'late' => count(array_filter($all, fn ($i) => $i['bucket'] === 0))];
                },
            ],
            // نبضُ الأتمتة من سجلّ التشغيل — لمن يرى شاشةَ المسارات وحدَه
            'flows' => [
                'label' => '🪄 نبض الأتمتة',
                'size'  => ['w' => 4, 'h' => 2],
                'gate'  => fn ($u) => hub_is_owner($u),
                'resolver' => fn ($u) => FlowMonitor::daily(14),
            ],
            'counts' => [
                'label' => 'بطاقات العدّ العلوية',
                'size'  => ['w' => 12, 'h' => 1],
                'gate'  => fn ($u) => true,
                // ١٨ عدّاً كاملاً في كل تحميلٍ للوحة (PERF-07): تُخبَّأ دقيقةً لكل مستخدم — النطاقُ يتبع المستخدم (v2.399)
                'resolver' => fn ($u) => \Illuminate\Support\Facades\Cache::remember('dash:counts:' . $u->id . hub_data_stamp(['roles', 'users']), 60, function () use ($u) {
                    $out = [];
                    foreach (['projects', 'clients', 'tasks', 'tickets', 'fin', 'contracts'] as $key) {
                        $def = hub_mod($key);
                        if (! $def || ! hub_can($u, $key, 'v')) continue;
                        $q = fn () => hub_scope(DB::table($def['table'])->whereNull('deleted_at'), $key);

                        // اتجاه الأسبوع: الجديد في ٧ أيام مقابل الـ٧ التي قبلها —
                        // بالمقارِن الموحّد (WP-1.6): نسبة فقط حين يوجد أساسٌ حقيقي
                        $thisW = $q()->where('created_at', '>=', now()->subDays(7))->count();
                        $prevW = $q()->whereBetween('created_at', [now()->subDays(14), now()->subDays(7)])->count();
                        $cmp = hub_compare((float) $thisW, (float) $prevW);

                        $out[] = [
                            'key'   => $key,
                            'label' => $def['label'],
                            'count' => $q()->count(),
                            'trend' => $cmp['pct'],
                            'fresh' => $cmp['n_ok'] ? null : $thisW,   // جديد بلا أساس مقارنة
                        ];
                    }

                    return $out;
                }),
            ],

            'kpis' => [
                'label' => '📈 ودجات مؤشرات KPI',
                'size'  => ['w' => 12, 'h' => 1],
                // مؤشرات الأداء حساسة — لمن يبنيها وحده
                'gate'  => fn ($u) => hub_monitor($u) && Schema::hasTable('kpi_defs'),
                'resolver' => fn ($u) => hub_kpis($u),
            ],

            'expiry' => [
                'label' => '🔔 ينتهي قريباً',
                'size'  => ['w' => 6, 'h' => 2],
                'gate'  => fn ($u) => true,
                // **الترشيحُ عند السلطةِ الواحدة** (PROD-05): كان هنا ترشيحٌ ثانٍ
                // بـ`hub_can` فوق ما يرجع من `hub_expiry()` — زائدٌ يومَ كُتب، ثمّ صار
                // يُسقط صفَّ صاحبِ الشأنِ الذي تُرجعه السلطةُ قصداً بلا `hub_can`.
                // والمستخدمُ يُمرَّر صراحةً الآن فلا يُعتمد على سياقٍ ضمنيّ.
                'resolver' => fn ($u) => collect(hub_expiry(false, $u))->take(5)->values(),
            ],

            'apps' => [
                'label' => '📱 تقدم التطبيقات',
                'size'  => ['w' => 6, 'h' => 2],
                // التقدّمُ هو البطاقة: من حُجب عنه ما يُحسب منه، أو ربطُ التطبيق بمشروعه، لا بطاقةَ له
                'gate'  => fn ($u) => hub_can($u, 'apps', 'v') && ! ProjectProgress::hidden($u) && ! FieldMask::hidden('apps', ['projectId', 'status'], $u),
                'resolver' => fn ($u) => FieldMask::rows('apps', hub_scope(DB::table('applications')->whereNull('deleted_at'), 'apps')
                    ->whereNotNull('project_id')
                    ->tap(fn ($q) => hub_open_scope($q, 'status', ['موقوف']))   // «موقوف» دلالة التطبيقات وحدها
                    // فاصلُ تعادلٍ ثابت: `created_at` بدقّة الثانية تتساوى في الإدراج الدفعيّ
                    ->orderByDesc('created_at')->orderByDesc('id')->limit(6)
                    ->get(['id', 'name', 'ver', 'status', 'project_id']), $u)
                    ->map(function ($a) {
                        $a->progress = hub_progress($a->project_id)['pct'];

                        return $a;
                    }),
            ],

            'donut' => [
                'label' => '✅ المهام بالحالة',
                'size'  => ['w' => 4, 'h' => 2],
                'gate'  => fn ($u) => hub_can($u, 'tasks', 'v') && ! FieldMask::hidden('tasks', 'status', $u),
                'resolver' => fn ($u) => hub_scope(DB::table('tasks')->whereNull('deleted_at'), 'tasks')
                    ->select('status', DB::raw('COUNT(*) c'))->groupBy('status')
                    // تعادلُ العدّ يُقطع بالحالة لا بالقرعة — حالتان بالعدد نفسِه تتبادلان الظهور
                    ->orderByDesc('c')->orderBy('status')->limit(6)->get()
                    ->map(fn ($r) => ['label' => $r->status ?: 'بلا حالة', 'value' => (int) $r->c])->all(),
            ],

            'due' => [
                'label' => '⏰ مهام تقترب مواعيدها',
                'size'  => ['w' => 6, 'h' => 2],
                'gate'  => fn ($u) => hub_can($u, 'tasks', 'v') && hub_mod('tasks') && ! FieldMask::hidden('tasks', 'due', $u),
                'resolver' => function ($u) {
                    $tdef = hub_mod('tasks');
                    $dueF = collect($tdef['fields'])->firstWhere('key', 'due');
                    $st   = $tdef['status'] ?? null;
                    $disp = hub_display_col('tasks');
                    if ($st && FieldMask::hidden('tasks', hub_status_field('tasks')['key'] ?? 'status', $u)) $st = null;
                    if (! $dueF) return ['rows' => collect(), 'dueCol' => null, 'stCol' => $st, 'disp' => $disp];

                    $col = $dueF['col'];

                    return [
                        'rows' => hub_scope(DB::table($tdef['table'])->whereNull('deleted_at'), 'tasks')
                            ->whereNotNull($col)->whereDate($col, '>=', now()->toDateString())
                            // `due` تاريخٌ بلا وقت فالتعادلُ هو القاعدة: الأقدمُ إنشاءً أولاً، والـid فاصلٌ حاسم
                            ->orderBy($col)->orderBy('created_at')->orderBy('id')->limit(6)
                            ->get(array_values(array_unique(array_filter(['id', $disp, $col, $st])))),
                        'dueCol' => $col, 'stCol' => $st, 'disp' => $disp,
                    ];
                },
            ],

            'audits' => [
                'label' => '🕘 آخر النشاطات',
                'size'  => ['w' => 6, 'h' => 2],
                'gate'  => fn ($u) => true,
                // القارئُ الواحد `ActivityFeed` (تقرؤه شاشةُ النشاط على الجوال أيضاً) — `audits.id` فاصلٌ دلاليّ
                'resolver' => fn ($u) => \App\Support\Insights\ActivityFeed::named(\App\Support\Insights\ActivityFeed::query($u)
                    ->orderByDesc('audits.created_at')->orderByDesc('audits.id')->limit(10)->get(), $u),
            ],

            'links' => [
                'label' => '⚡ روابط سريعة',
                'size'  => ['w' => 4, 'h' => 2],
                'gate'  => fn ($u) => true,
                // بلاطات ملونة لأكثر الوجهات استعمالاً — تُفلتر بصلاحيات المستخدم
                'resolver' => fn ($u) => collect([
                    ['t' => 'التقويم',          'r' => 'calendar',        'i' => '📅', 'c' => '#0E7C66', 'ok' => true],
                    ['t' => 'بوابتي',           'r' => 'portal.me',       'i' => '👤', 'c' => '#4C6FA5', 'ok' => true],
                    ['t' => 'تشغيل اليوم',      'r' => 'morning',         'i' => '☀️', 'c' => '#C08A3E', 'ok' => true],
                    ['t' => 'الرسائل',          'r' => 'dm.inbox',        'i' => '💬', 'c' => '#7C6FB0', 'ok' => true],
                    // Permissions 360 · 04.2 — البلاطةُ تتبع بوّابةَ متحكّمِها لا true ثابتة
                    ['t' => 'صندوق الوثائق',    'r' => 'inboxdocs.index', 'i' => '📥', 'c' => '#2FB79A', 'ok' => hub_can($u, 'inboxdocs', 'v') || hub_can($u, 'files', 'v')],
                    ['t' => 'التقارير المالية', 'r' => 'reports.finance', 'i' => '📊', 'c' => '#B0568E', 'ok' => hub_can($u, 'fin', 'v')],
                ])->filter(fn ($l) => $l['ok'])->values()->all(),
            ],

            // تُعرض في المتصفح من تخزينه المحلي — بلا مُحضِّر، لكنها تبقى في السجل
            // كي تظهر في قائمة الإخفاء وفي باني اللوحات مثل أخواتها
            'recent' => [
                'label' => '📌 آخر ما فتحت',
                'size'  => ['w' => 4, 'h' => 2],
                'gate'  => fn ($u) => true,
                'resolver' => fn ($u) => null,
                'client' => true,
            ],
        ];
    }
}
