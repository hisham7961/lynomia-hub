<?php

namespace App\Support\Insights;

use App\Models\User;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyJudge;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesDays;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\SalesQuestion;
use App\Support\Reports\Charts\SideBySide;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * لوحة CEO — طبقةُ القرار فوق طبقة الأرقام.
 *
 * كانت اللوحة **جدارَ أرقام**: صافي الشهر، عدد العملاء، مهام مفتوحة… كلها
 * صحيحة وكلها **لا تطلب شيئاً**. والمالك يقرؤها فيخرج بانطباعٍ لا بقرار،
 * لأنها لا تجيب الأسئلة الثلاثة التي تُقرأ لوحةٌ تنفيذية من أجلها:
 *
 *   ١) ما الذي **ينتظر قراري أنا** ولا يمضي بدونه؟
 *   ٢) أين **ينزف المال** بلا أن ينتبه أحد؟
 *   ٣) ما **الخطر المركَّز** الذي يبدو عادياً حتى يقع؟
 *
 * والأرقام هنا كلها من مصادرها القائمة — لا جدول جديد ولا حقلٌ يُطلب ملؤه.
 */
class CeoBoard
{
    public const TTL = 300;

    /** اللوحةُ تُقرأ في دقيقة: ما زاد على هذا يُفتح من شاشته، ويُقال كم بقي */
    public const SALES_COMPANIES = 4;
    public const URGENT = 5;

    /** ما لا يمضي دون قرار المالك */
    public static function awaiting($user): array
    {
        return hub_screen('ceo:await', self::TTL, fn () => self::awaitingCalc($user),
            ['approvals', 'decisions', 'decision_rounds', 'internal_requests']);
    }

    protected static function awaitingCalc($user): array
    {
        $out = [];

        // الحرّاس هنا لا في المتحكم وحده: أيُّ ودجةٍ أو موجزٍ يستدعي هذه القارئات
        // مستقبلاً يجب أن يجد البابَ مغلقاً، لا أن يعتمد على سطرٍ في شاشةٍ واحدة
        if (hub_read('approvals', $user)) {
            $pending = fn () => hub_open_scope(hub_read('approvals', $user),
                'status', ['موافق', 'موافقة', 'معتمد', 'معتمدة']);
            $n = $pending()->count();
            $old = $pending()->where('created_at', '<', now()->subDays(3))->count();
            if ($n) $out[] = ['icon' => '🔏', 'n' => $n, 'label' => 'موافقات معلّقة',
                'why' => $old ? "منها {$old} معلّقة أكثر من ٣ أيام — التأخير قرارٌ أيضاً وله ثمن." : 'بانتظار حسم.',
                'url' => route('m.index', 'approvals'), 'tone' => $old ? 'bad' : 'wn'];
        }

        if (hub_read('decisions', $user)) {
            $open = fn () => hub_read('decisions', $user)
                ->whereIn('status', ['لم يبدأ', 'قيد التنفيذ', 'متعثر']);
            $late = $open()->whereNotNull('due')->where('due', '<', now()->toDateString())->count();
            $stuck = $open()->where('status', 'متعثر')->count();
            // القرار المتعثر الذي فات موعده واحدٌ لا اثنان — الجمع كان يضاعفه
            $both = $open()->where('status', 'متعثر')
                ->whereNotNull('due')->where('due', '<', now()->toDateString())->count();
            $n = $late + $stuck - $both;
            if ($n) $out[] = ['icon' => '🧭', 'n' => $n, 'label' => 'قرارات لم تُنفَّذ',
                'why' => ($late ? "{$late} تجاوزت موعدها" : '') . ($late && $stuck ? ' و' : '')
                    . ($stuck ? "{$stuck} متعثّرة" : '') . ' — قرارٌ لا يُنفَّذ يُعلّم الفريق أن القرارات اختيارية.',
                'url' => route('m.index', 'decisions'), 'tone' => 'bad'];
            if ($n = Decisions\DecisionCase::toReview($user)) $out[] = ['icon' => '🎯', 'n' => $n, 'label' => 'قرارات حان يوم مراجعتها',
                'why' => 'سجّل ما حدث وقارنه بما كان متوقعاً، ليُعرف أي القرارات تُصيب.',
                'url' => route('m.index', 'decisions'), 'tone' => 'wn'];
        }

        if ($rq = hub_read('requests', $user)) {
            $n = hub_open_scope($rq->where(fn ($w) => $w->whereNull('decision')->orWhere('decision', '')))->count();
            if ($n) $out[] = ['icon' => '📨', 'n' => $n, 'label' => 'طلبات داخلية بلا بتّ',
                'why' => 'الطلب المعلّق يُستهلك مرتين: مرة انتظاراً ومرة تذكيراً.',
                'url' => route('m.index', 'requests'), 'tone' => 'wn'];
        }

        return $out;
    }

    /**
     * الحرجُ من «مركز التوصيات»: الصفُّ نفسُه لا نسخةٌ منه، فما أُجِّل هناك لا يظهر هنا، وما تقوله اللوحةُ في موضعٍ
     * آخر منها لا يُعاد.
     *
     * @param  list<string>  $told  أسبابٌ قالتها اللوحة (`OneCause`)
     * @return array{list: list<array<string, mixed>>, more: int}
     */
    public static function urgent(array $told, bool $fresh = false): array
    {
        $its = OneCause::besides(array_filter(ActionCenter::signals($fresh)['visible'], fn ($m) => $m['sev'] === 'حرج'), $told);

        return ['list' => array_slice($its, 0, self::URGENT), 'more' => max(0, count($its) - self::URGENT)];
    }

    /**
     * التسرّب: مالٌ يخرج أو لا يدخل بلا أن ينتبه أحد.
     * كلٌّ منها رقمٌ بالعملة — لا «عدد سجلات» يُقرأ ولا يُحرّك.
     */
    public static function leaks(): array
    {
        return hub_screen('ceo:leaks', self::TTL, fn () => self::leaksCalc(),
            ['fin_documents', 'projects', 'subscriptions']);
    }

    protected static function leaksCalc(): array
    {
        $out = [];
        $cur = setting('app.currency', 'د.ك');

        // مستحقات متقادمة: المتأخر عن استحقاقه فوق ٦٠ يوماً يقترب من كونه خسارة
        if ($fin = hub_read('fin')) {
            // ثلاثةُ تصحيحات: (١) النوع — كانت فواتير **المشتريات** تُحسب مستحقاتٍ
            // لنا؛ (٢) `total - NULL = NULL` فالفاتورة التي لم يُدفع منها شيء —
            // وهي أسوأها — كانت تسقط من المجموع؛ (٣) النطاق.
            // التعريفُ الموحَّد `hub_fin_outstanding` بعتبةِ ٦٠ يوماً — نفسُ حالات
            // «مرسلة/مدفوعة جزئياً/متأخرة» (هنّ بالضبط ما ليس مسدَّداً/ملغىً/مسودة)
            // مع اشتراطِ المتبقّي الموجب، فالمجموعُ لا يتغيّر ويُصبح تعريفاً واحداً.
            $agedQ = hub_fin_outstanding(clone $fin, 60);
            // **المتبقّي يمرّ بمحرّكِ الصرف** (v2.542): المبلغُ `total - paid`
            // تعبيرٌ لا عمود، والتجميعُ بالعملةِ وبشهرِ الاستحقاق يجعل فاتورةَ
            // يناير تُحوَّل بسعرِ يناير. وبلا سعرٍ مسجَّلٍ يُنفَّذ المجموعُ
            // القياسيُّ نفسُه ولا تُجلَب صفوف.
            $agedM = hub_money_sum_q(clone $agedQ, 'total - COALESCE(paid, 0)', 'currency', 'due', $cur);
            $aged = $agedM['total'];
            if ($aged > 0) $out[] = ['icon' => '⏳', 'amount' => $aged,
                'label' => 'مستحقات متأخرة فوق ٦٠ يوماً',
                'why' => 'كلما طال التقادم قلّت فرصة التحصيل — هذا أقرب ما يكون إلى خسارة مؤجّلة.',
                'url' => route('m.index', 'fin'), 'tone' => 'bad']
                + self::money($agedM);
        }

        // مشاريع تجاوزت ميزانيتها: الفرق هو النزف نفسه
        if ($pj = hub_read('projects')) {
            $over = hub_open_scope($pj)
                ->whereNotNull('budget')->where('budget', '>', 0)
                ->whereColumn('cost', '>', 'budget')
                ->get(['name', 'budget', 'cost', 'currency']);
            // الفجوةُ مبلغٌ مشتقٌّ (تكلفة − ميزانية) فتُشكَّل صفوفاً بعملاتها ثمّ
            // تُجمَع بالمحرّك. ولا تاريخَ للمشروعِ يصلح سعراً، فبسعرِ اليوم.
            $gapRows = $over->map(fn ($p) => ['amount' => (float) $p->cost - (float) $p->budget,
                                              'currency' => $p->currency])->all();
            $gapM = hub_money_sum($gapRows, 'amount', 'currency', null, $cur);
            if ($over->count()) $out[] = ['icon' => '📉', 'amount' => $gapM['total'],
                'label' => $over->count() . ' مشروع تجاوز ميزانيته',
                'why' => 'أكبرها: ' . ($over->sortByDesc(fn ($p) => $p->cost - $p->budget)->first()->name ?? '—'),
                'url' => route('m.index', 'projects'), 'tone' => 'bad']
                + self::money($gapM);
        }

        // اشتراكات تتجدد تلقائياً خلال شهر: تُدفع بصمت ما لم تُراجَع قبل موعدها
        if ($sb = hub_read('subs')) {
            $subs = hub_open_scope($sb)
                ->whereNotNull('renew')
                ->whereBetween('renew', [now()->toDateString(), now()->addDays(30)->toDateString()])
                ->get(['service', 'amount', 'auto_renew', 'currency', 'renew']);
            $auto = $subs->where('auto_renew', 1);
            $autoM = hub_money_sum($auto, 'amount', 'currency', 'renew', $cur);
            if ($auto->count()) $out[] = ['icon' => '🔁', 'amount' => $autoM['total'],
                'label' => $auto->count() . ' اشتراك يتجدد تلقائياً خلال شهر',
                'why' => 'التجديد التلقائي يُدفع بلا قرار — راجع الحاجة قبل أن يُخصم.',
                'url' => route('m.index', 'subs'), 'tone' => 'wn']
                + self::money($autoM);
        }

        return $out;
    }

    /**
     * صدقُ اللصيقة: بطاقةٌ تجمع مبالغَ صفوفٍ قد تحمل عملاتٍ مختلفة. لا محرّكَ
     * تحويلٍ في النظام (`app.currency` تسميةٌ لا تحويل)، فإن اتّحدت عملاتُ
     * الصفوف عُنوِنت البطاقةُ بعملتها الحقيقية؛ وإن اختلفت رُفع علمُ `mixed`
     * كي يُقرأ الرقمُ المخلوط مؤشّراً لا رقماً دقيقاً — بدل عنونةِ كلِّ شيءٍ
     * بعملة النظام الافتراضية زوراً. القيمُ الفارغة تُنسَب للعملة الافتراضية.
     */
    protected static function curLabel($currencies, string $default): array
    {
        // المنطقُ نفسُه صار مساعداً عامّاً (v2.327) تستعمله التقاريرُ ولوحةُ
        // التكاليف والمركزُ القانونيّ — نسخةٌ واحدةٌ من الحقيقة لا أربع.
        $l = hub_cur_label($currencies, $default);

        return ['cur' => $l['cur'], 'mixed' => $l['mixed']];
    }

    /**
     * لصيقةُ بطاقةٍ من جوابِ محرّكِ الصرف — `converted` تُنقَل كما هي كي
     * **تُعلَن** في الشاشة: المحوَّلُ لا يُقدَّم أصليّاً (v2.542).
     *
     * @param  array{cur: string, mixed: bool, converted: bool, missing: array<int, string>}  $m
     */
    protected static function money(array $m): array
    {
        return ['cur' => $m['cur'], 'mixed' => $m['mixed'],
                'converted' => $m['converted'], 'missing' => $m['missing']];
    }

    /**
     * **مبيعاتُ الشركات المربوطة بأودو** — من السجلِّ الذي تقرؤه شاشةُ «مبيعات الشركة» وتقاريرُها، فلا رقمان لسؤالٍ واحد.
     * كلُّ شركةٍ وحدَها بعملتها: لا يُجمع بينهما هنا. والمجهولُ يقول سببَه.
     *
     * @param  ?string  $only  الشركةُ المختارةُ في المبدّل
     * @return array{rows: list<array{id: string, name: string, cards: list<array<string, mixed>>}>, more: int, period: string, before: string}
     */
    public static function sales(User $u, ?string $only = null): array
    {
        $companies = SalesScreen::companies($u);
        if ($only !== null) $companies = array_intersect_key($companies, [$only => true]);

        $rows = [];
        $range = SalesScreen::preset('month');
        foreach (array_slice($companies, 0, self::SALES_COMPANIES, true) as $id => $name) {
            $rows[] = ['id' => (string) $id, 'name' => $name, 'cards' => array_map(fn (string $metric) => SalesMetrics::compare($u,
                new SalesQuestion($metric, $id, $range->from(), $range->to(), DateRange::PREVIOUS, null, 1, $range->kind))->toArray(), array_keys(MetricRegistry::all()))];
        }

        // أوّلَ يومٍ في الشهر الفترةُ شهرٌ مضى كاملاً، ومقابلُه الذي قبله كاملاً: فتُسمّى باسمها لا «من أول الشهر»
        $begun = $range->start->isSameMonth(now(config('app.timezone')));

        return ['rows' => $rows, 'more' => max(0, count($companies) - self::SALES_COMPANIES),
            'period' => $begun ? 'من أول الشهر إلى أمس' : $range->start->locale('ar')->translatedFormat('F Y') . ' كاملاً',
            'before' => $begun ? 'الشهر السابق للأيام نفسها' : 'الشهر الذي قبله كاملاً'];
    }

    /**
     * مبيعاتُ كلِّ شركةٍ أسبوعاً أسبوعاً جنباً إلى جنب، من أيّام شاشة المبيعات نفسِها. وما لا يُعرف له يومٌ يُسمّى ولا يُرسم فارغاً.
     *
     * @return array{weeks: list<array{from: string, to: string}>, sets: list<array<string, mixed>>, silent: list<string>}|null  `sets` فارغةٌ لأقلَّ من شركتين، و`silent` تُقال مع ذلك
     */
    public static function weeks(User $u, ?string $only = null): ?array
    {
        if ($only !== null) return null;   // شركةٌ واحدةٌ لا تُقارَن
        $metric = MetricRegistry::get(MetricRegistry::CONFIRMED);
        $items = $silent = [];
        foreach (array_slice(SalesScreen::companies($u), 0, self::SALES_COMPANIES, true) as $id => $name) {
            $d = SalesDays::for($u, $id, $metric);
            $d === null || array_filter($d['days'], fn ($v) => $v !== null) === [] ? $silent[] = $name : $items[] = ['key' => $id, 'name' => $name] + $d;
        }
        $drawn = SideBySide::of($items);

        return $drawn === null && $silent === [] ? null : ($drawn ?? ['weeks' => [], 'sets' => []]) + ['silent' => $silent];
    }

    /**
     * التركّز: الخطر الذي يبدو نجاحاً.
     * عميلٌ واحد نصفُ إيرادك ليس «عميلاً كبيراً» — هو نصفُ شركتك في يد غيرك.
     */
    public static function concentration(): array
    {
        return hub_screen('ceo:conc2', self::TTL, fn () => self::concentrationCalc(), ['fin_documents', 'clients']);
    }

    protected static function concentrationCalc(): array
    {
        if (! ($fin = hub_read('fin'))) return [];

        $income = (array) config('hub.fin.income', []);
        $dead = (array) config('hub.fin.dead', []);
        $base = $fin->whereIn('kind', $income ?: ['فاتورة مبيعات'])
            // NOT IN تُسقط NULL صامتةً — ومستندٌ بلا حالة مستندٌ قائم
            ->where(fn ($w) => $w->whereNull('state')->orWhereNotIn('state', $dead ?: ['ملغاة']))
            ->where('date', '>=', now()->subMonths(12)->toDateString())
            ->whereNotNull('client_id');

        // التجميعُ بالعميلِ **وبالعملةِ وبالشهر**: الشهرُ لازمٌ كي تُحوَّل فاتورةُ
        // يناير بسعرِ يناير لا بسعرِ اليوم (v2.542)
        $ym = hub_ym_expr($base->getConnection(), 'date');
        $rows = (clone $base)
            ->select('client_id', 'currency', DB::raw("{$ym} as ym"), DB::raw('SUM(total) as t'))
            ->groupBy('client_id', 'currency')->groupBy(DB::raw($ym))->get();

        /*
         * **الحكمُ لا يُبنى على مقامٍ مخلوط**: نسبةُ «عميلٌ واحد ٤٠٪ من إيرادك»
         * مشتقّةٌ من قسمةِ مجموعٍ على مجموع — فإن اختلفت عملاتُ الصفوف فالنسبةُ
         * نفسُها مُخترَعة، والحكمُ القاطع فوقها («أزمة سيولة») أخطرُ من الرقم.
         *
         * **ومحرّكُ الصرفِ موصولٌ هنا** (v2.542): بسعرٍ مسجَّلٍ يُوحَّد البسطُ
         * والمقامُ بعملةِ الأساسِ معاً — فتصير النسبةُ رقماً لا مؤشّراً، ويُرفع
         * الاعتذارُ من الحكم. وبلا سعرٍ يبقى كلُّ شيءٍ كما كان حرفاً بحرف.
         *
         * **والبسطُ والمقامُ من مصدرٍ واحد:** لا يُحوَّل مجموعُ عميلٍ ويُترَك
         * المجموعُ الكلّيُّ خاماً — تلك نسبةٌ أسوأُ من المخلوطة.
         */
        $shape = fn ($g) => $g->map(fn ($r) => ['amount' => (float) $r->t,
            'currency' => $r->currency, 'date' => hub_ym_date($r->ym)])->all();
        $all = hub_money_sum($shape($rows), 'amount', 'currency', 'date',
            (string) setting('app.currency', 'د.ك'));
        $label = ['cur' => $all['cur'], 'mixed' => $all['mixed']];

        // الصفوفُ مجمّعةٌ بالعميلِ والعملةِ والشهر — تُطوى على العميل لحساب
        // التركّز، بالأساسِ حين حُوِّل المجموعُ الكلّيّ وبالخامِ حين لم يُحوَّل
        $rows = $rows->groupBy('client_id')->map(fn ($g, $cid) => (object) [
            'client_id' => $cid,
            't' => $all['converted']
                ? (float) (hub_money_base_total($shape($g), 'amount', 'currency', 'date') ?? $g->sum('t'))
                : (float) $g->sum('t'),
        ])->sortByDesc('t')->values();

        $total = $all['converted'] ? (float) $all['total'] : (float) $rows->sum('t');
        if ($total <= 0 || $rows->count() < 2) return [];

        $cq = hub_read('clients');
        $names = $cq ? $cq->whereIn('id', $rows->pluck('client_id'))->pluck('name', 'id') : collect();

        $top = $rows->take(5)->map(fn ($r) => [
            'id' => isset($names[$r->client_id]) ? (string) $r->client_id : null,
            'name' => $names[$r->client_id] ?? 'عميل محذوف',
            'amount' => (float) $r->t, 'pct' => (int) round($r->t / $total * 100),
        ])->all();

        $first = $top[0]['pct'] ?? 0;
        $top3 = collect($top)->take(3)->sum('pct');

        return ['top' => $top, 'total' => $total, 'n' => $rows->count(),
            'firstPct' => $first, 'top3Pct' => $top3,
            'cur' => $label['cur'], 'mixed' => $label['mixed'],
            'converted' => $all['converted'], 'missing' => $all['missing'],
            'tone' => $label['mixed'] ? 'wn' : ($first >= 40 ? 'bad' : ($first >= 25 ? 'wn' : 'ok')),
            // مع الاختلاط يُكتم الحكمُ القاطع ويُستبدَل بما هو صحيحٌ فعلاً: النسبةُ
            // مؤشّرٌ لا رقم، والسبيلُ إلى رقمٍ صادقٍ توحيدُ عملة الفوترة.
            'verdict' => $label['mixed']
                ? "أكبر عميل {$first}٪ تقريباً — والفواتير بأكثر من عملة بلا تحويل، "
                  . 'فاقرأ النسبة مؤشّراً لا رقماً: وحّد عملة الفوترة ليصحّ الحكم.'
                : ($first >= 40
                    ? "عميلٌ واحد {$first}٪ من إيراد سنة — فقدانه ليس تراجعاً، هو أزمة سيولة."
                    : ($first >= 25
                        ? "أكبر عميل {$first}٪ من الإيراد — راقب، وابدأ بتنويعٍ مقصود."
                        : "التوزيع صحّي: أكبر عميل {$first}٪ فقط.")),
        ];
    }

    /** مخاطر مفتوحة: مشاكل وحوادث لم تُغلق، بترتيب الشدّة */
    public static function risks(): array
    {
        return hub_screen('ceo:risks', self::TTL, fn () => self::risksCalc(), ['issues', 'incidents']);
    }

    protected static function risksCalc(): array
    {
        $out = [];

        if ($iq = hub_read('issues')) {
            $rows = hub_open_scope($iq)
                ->orderByRaw("CASE severity WHEN 'حرجة' THEN 0 WHEN 'عالية' THEN 1 WHEN 'متوسطة' THEN 2 ELSE 3 END")
                ->orderByDesc('id')   // فاصلُ تعادلٍ: severity من أربع قيمٍ يُقرَع قصُّها بين المحرّكين
                ->limit(6)->get(['id', 'title', 'severity', 'status', 'found']);
            foreach ($rows as $r) {
                $age = $r->found ? (int) \Illuminate\Support\Carbon::parse($r->found)->diffInDays(now()) : null;
                $out[] = ['icon' => '⚠️', 'title' => $r->title, 'sev' => $r->severity ?: 'غير مصنّفة',
                    'status' => $r->status, 'age' => $age, 'module' => 'issues', 'id' => $r->id,
                    'tone' => in_array($r->severity, ['حرجة', 'عالية'], true) ? 'bad' : 'wn'];
            }
        }

        if ($nq = hub_read('incidents')) {
            $rows = hub_open_scope($nq)
                ->orderByDesc('id')   // كانت بلا ترتيبٍ البتّة — قصُّ ٤ من غير المرتَّب قرعةٌ صريحة
                ->limit(4)->get(['id', 'title', 'severity', 'status', 'started_at']);
            foreach ($rows as $r) {
                $age = $r->started_at ? (int) \Illuminate\Support\Carbon::parse($r->started_at)->diffInDays(now()) : null;
                $out[] = ['icon' => '🚨', 'title' => $r->title, 'sev' => $r->severity ?: 'غير مصنّف',
                    'status' => $r->status, 'age' => $age, 'module' => 'incidents', 'id' => $r->id,
                    'tone' => 'bad'];
            }
        }

        return $out;
    }

    /**
     * الاتجاه: هل الشهر أفضل من الذي قبله؟ رقمٌ بلا اتجاه لا يُقرَّر عليه.
     *
     * `$toDate` بترتيب `$months`: مجموعُ كلِّ شهرٍ **إلى يومنا منه** (`MonthToDate`). بلا هذا يُقارَن
     * شهرٌ لم يكتمل بشهرٍ كاملٍ فيبدو أضعفَ كلَّ أول شهر.
     */
    public static function trend(array $months, ?array $toDate = null): array
    {
        $months = $toDate ?? $months;
        $n = count($months);
        if ($n < 2) return [];

        $net = fn ($m) => (float) $m['i'] - (float) $m['e'];
        $now = $net($months[$n - 1]);
        $prev = $net($months[$n - 2]);
        // المقارِنُ الموحّد (WP-1.6): pct=null حين الأساس صفر، والقسمة على |prev|
        $cmp = hub_compare($now, $prev);
        $delta = $cmp['delta'];
        $pct = $cmp['pct'];

        // متوسط الأشهر السابقة كخطّ أساس — شهرٌ واحد قد يكون صدفة
        $base = collect(array_slice($months, 0, $n - 1))->avg($net);

        return [
            'now' => $now, 'prev' => $prev, 'delta' => $delta, 'pct' => $pct,
            'dir' => $delta > 0 ? 'up' : ($delta < 0 ? 'down' : 'flat'),
            'vsBase' => $base !== null ? $now - (float) $base : null,
            'sameDays' => $toDate !== null,
            'verdict' => ($delta >= 0 ? 'الشهر أفضل من ' : 'الشهر أضعف من ')
                . ($toDate !== null ? 'الأيام نفسها من الذي قبله' : 'الذي قبله')
                . ($pct !== null ? ' بـ' . abs($pct) . '٪' : ''),
        ];
    }

    /** الحوكمة: ما يقع على المالك ولو لم يكن مالكه — عقودٌ وامتثال */
    public static function governance(): array
    {
        return hub_screen('ceo:gov', self::TTL, fn () => self::governanceCalc(),
            ['contracts', 'compliance_items', 'contract_obligations', ...DutyBook::TABLES]);
    }

    private static function judgedLate(string $module): int
    {
        return DutyBook::counts(DutyBook::everywhere($module, auth()->user()))[DutyJudge::LATE];
    }

    protected static function governanceCalc(): array
    {
        $out = [];

        if ($cq = hub_read('contracts')) {
            $soon = hub_open_scope($cq)
                ->whereNotNull('date_end')
                ->whereBetween('date_end', [now()->toDateString(), now()->addDays(60)->toDateString()])
                ->count();
            if ($soon) $out[] = ['icon' => '📜', 'n' => $soon, 'label' => 'عقود تنتهي خلال ٦٠ يوماً',
                'why' => 'قرار التجديد يحتاج مهلةً تفاوضية — بعد الانتهاء لا تفاوض.',
                'url' => route('legal'), 'tone' => 'wn'];
        }

        if ($mq = hub_read('compliance')) {
            // «معفى» ليس متأخراً — شاشةُ الامتثال تستثنيه واللوحة كانت تعدّه
            // والشركةُ التي تُحسب حالتُها من الدليل تُعدّ بحكمها لا بموعدها المكتوب
            $late = hub_open_scope(DutyBook::unjudged($mq, 'compliance', auth()->user()), 'status', ['معفى'])
                ->whereNotNull('due')->where('due', '<', now()->toDateString())->count() + self::judgedLate('compliance');
            if ($late) $out[] = ['icon' => '⚖️', 'n' => $late, 'label' => 'التزامات نظامية متأخرة',
                'why' => 'المخالفة النظامية تُغرَّم ولا تُناقَش — وهي أرخص ما يُعالَج قبل موعدها.',
                'url' => route('m.index', 'compliance'), 'tone' => 'bad'];
        }

        if ($oq = hub_read('obligations')) {
            $late = hub_open_scope(DutyBook::unjudged($oq, 'obligations', auth()->user()))
                ->whereNotNull('due')->where('due', '<', now()->toDateString())->count() + self::judgedLate('obligations');
            if ($late) $out[] = ['icon' => '📑', 'n' => $late, 'label' => 'التزامات تعاقدية متأخرة',
                'why' => 'إخلالٌ بعقدٍ وقّعته الشركة — يُقاس بالغرامة أو بالسمعة.',
                'url' => route('legal'), 'tone' => 'bad'];
        }

        return $out;
    }
}
