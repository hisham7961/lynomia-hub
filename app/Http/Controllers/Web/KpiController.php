<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\KpiDef;
use App\Support\Insights\FigureKpi;
use App\Support\Insights\KpiMath;
use Illuminate\Http\Request;

/**
 * باني معادلات KPI: مؤشرات مخصصة بمعادلة **مُهيكَلة آمنة** — بدائل مُحدَّدة
 * (عدد/مجموع/متوسط) فوق وحدة بفلتر حالة، وعملية بين مقياسين. لا نص حر يُقيَّم.
 *
 * وما بُني يُعدَّل ويُوقَف ويُرتَّب: مؤشرٌ لا يُصحَّح إلا بحذفه وإعادة بنائه من
 * الذاكرة ليس أداةَ قياس — هو ورقةٌ تُمزَّق كلما أخطأتَ رقمَ الهدف.
 */
class KpiController extends Controller
{
    protected function gate(): void
    {
        abort_unless(hub_monitor_group('opsAnalytics'),
            403, 'باني المؤشرات للمالكين ومن يحمل صلاحية المتابعة');
    }

    /**
     * الوحدات المتاحة وأعمدتها الرقمية لبناء المقاييس — **وهي مرجعُ الحالات
     * الوحيد** (WP-8.5): ما ليس في `states` هنا لا يُكتب في معادلة. كانت
     * القائمةُ تُملأ للواجهة وحدَها بينما الكاتبُ يقبل أيّ نصّ، فوُلدت مؤشّراتٌ
     * تُرشِّح حالاتٍ لا وجودَ لها («متأخرة» في المهامّ، «مفتوحة» في التذاكر)
     * فتقرأ صفراً أبداً — وصفرٌ مقابل هدفٍ صفرٍ نزولاً يُعرض «على الهدف».
     */
    protected function catalog(): array
    {
        $mods = [];
        foreach (hub_modules() as $mk => $md) {
            if (! hub_can(auth()->user(), $mk, 'v')) continue;
            // حقلٌ محجوبٌ عن الدور لا يُعرض للبناء — ولا يُحسب ولا يُحفظ (`KpiMath::bars`)
            $seen = fn ($f) => hub_field_mode(auth()->user(), $mk, (string) $f['key']) !== 'hide';
            $nums = collect($md['fields'])->whereIn('type', ['num', 'big'])->filter($seen)
                ->map(fn ($f) => ['key' => $f['key'], 'label' => $f['label']])->values()->all();
            $status = collect($md['fields'])->where('key', $md['status'] ?? '')->filter($seen)->first();
            $mods[$mk] = [
                'label'  => $md['label'],
                'nums'   => $nums,
                'states' => $status['options'] ?? [],
            ];
        }

        return $mods;
    }

    /**
     * الحالةُ المطلوبة موجودةٌ في سجلّ وحدتها.
     *
     * وحدةٌ **بلا حقل حالة** تُرفض كذلك: `hub_kpi_metric` يُسقط الفلترَ صامتاً
     * فتعدّ البطاقةُ كلَّ السجلات تحت اسمٍ يعد بالتصفية (وحدةُ الموردين مثالٌ حيّ).
     */
    protected function stateOk(string $module, ?string $state): bool
    {
        if (($state = trim(hub_str($state ?? ''))) === '') return true;

        $states = (array) ($this->catalog()[$module]['states'] ?? []);

        return $states !== [] && in_array($state, $states, true);
    }

    public function index(Request $r)
    {
        $this->gate();

        // `?edit=` يحمّل المؤشر في الباني نفسه — لا شاشة ثانية ولا نموذج مكرّر
        // `?edit[]=` كان يُمرَّر مصفوفةً إلى find() فتعود Collection ثم تسقط الشاشة
        $editing = ($id = hub_str($r->query('edit'))) ? KpiDef::find($id) : null;

        // صفوفُ المركز (WP-8.5): القيمةُ من `hub_kpi_value` كما كانت، ومعها
        // المالكُ والدورةُ والانحرافُ والاتّجاهُ والحالةُ الصحّية — قراءةٌ واحدة
        $rows = \App\Support\Insights\KpiCentre::rows(auth()->user());

        // والنموذجُ بما في الصفّ: هدفٌ وملاحظةٌ لا يُقالان لهذا القارئ لا يُكتبان في خانتيه
        if ($editing && ($x = collect($rows)->firstWhere('id', $editing->id))) {
            $editing->target = $x['target'];
            $editing->target_note = $x['target_note'];
        }

        return view('kpis.index', [
            'kpis'    => hub_kpis(null, true),
            'rows'    => $rows,
            // **المرشَّحُ ودليلُه** لما لا مالكَ له — يُعرَض ولا يُعتمَد تلقائيّاً
            'suggest' => collect($rows)->filter(fn ($x) => ($x['owner_id'] ?? null) === null)
                ->mapWithKeys(fn ($x) => [$x['id'] => \App\Support\Insights\Ownership::suggestForKpi(
                    (array) ($x['formula'] ?? []))])->all(),
            'summary' => \App\Support\Insights\KpiCentre::summary($rows),
            'off'     => \App\Support\Insights\KpiCentre::offTarget($rows),
            // مؤشّراتٌ ذكيّة (المرحلة ٦): تفسيرٌ وإجراءاتٌ وهدفٌ مقترح لكلِّ مؤشّر، ومؤشّراتٌ ناقصة
            // والتحليلُ يذكر أرقامَ المنشأة كلِّها — فلا يُعرض إلا لمن يراها كلَّها لذلك المؤشّر
            'insights' => array_intersect_key(\App\Support\Ai\Kpi\KpiInsights::byKpi(),
                array_flip(array_column(array_filter($rows, fn ($x) => $x['org']), 'id'))),
            'org'      => \App\Support\Insights\KpiCentre::seesOrg(),
            'ideas'    => \App\Support\Ai\Kpi\KpiInsights::ideas(),
            'aiKpi'    => \App\Support\Ai\Kpi\KpiInsights::ready(),
            'catalog' => $this->catalog(),
            'figures' => FigureKpi::offers(auth()->user()),
            'editing' => $editing,
            // Permissions 360 · 06.3 — دليلُ أسماءِ المستخدمين صلاحيةُ الموارد (hr:v) لا
            // لوحاتِ KPI: حاملُ المجموعةِ التحليليّةِ بلا hr:v يرى الأرقامَ لا دليلَ الأسماء
            'people'  => hub_can(auth()->user(), 'hr', 'v')
                ? \Illuminate\Support\Facades\DB::table('users')->whereNull('deleted_at')
                    ->where('status', '!=', 'موقوف')->orderBy('name')->orderBy('id')
                    ->limit(200)->get(['id', 'name'])
                : collect(),
        ]);
    }

    public function store(Request $r)
    {
        $this->gate();
        $d = $this->validated($r);

        $k = KpiDef::create($this->attrs($d) + [
            'sort' => (int) KpiDef::max('sort') + 1,
            'created_by' => auth()->id(),
        ]);
        hub_audit('إضافة مؤشر KPI', null, $k->id, $k->name,
            ['after' => ['name' => $k->name, 'formula' => hub_kpi_explain((array) $k->formula)]]);

        return back()->with('ok', '📈 أُضيف المؤشر — قيمته محسوبة الآن من بياناتك');
    }

    /** تعديل مؤشر قائم — الاسم والهدف والاتجاه والمعادلة كلها */
    public function update(Request $r, string $id)
    {
        $this->gate();
        $k = KpiDef::findOrFail($id);
        // النموذجُ لا يعرض له الحقلَ المحجوب، فحفظُه كان سيُسقطه من معادلةٍ يقرؤها غيرُه
        abort_if(array_intersect([KpiMath::HIDDEN, FigureKpi::HIDDEN], KpiMath::bars((array) $k->formula, auth()->user())) !== [], 422,
            'هذا المؤشر محسوب مما لا تراه، فلا يُعدَّل من حسابك');
        $d = $this->validated($r);
        // هدفٌ لم يُعرض عليه لا يمحوه حفظُه فارغاً
        if (blank($d['target'] ?? null) && $k->target !== null && \App\Support\Insights\KpiCentre::target($k) === null) {
            $d['target'] = $k->target;
            $d['target_note'] = $k->target_note;
        }
        $attrs = $this->attrs($d, $k);
        // ومعادلةٌ تقيس بها نتيجةٌ رئيسيةٌ مدىً أوسعَ من نطاقه لا يبدّلها هو — واسمُها وهدفُها له
        abort_if(! KpiMath::same($attrs['formula'], (array) $k->formula)
            && \App\Support\Insights\KrSource::wider($k, auth()->user()), 422,
            'تقيس نتيجةٌ رئيسية بهذا المؤشر أكثر مما في نطاقك، فلا تُبدَّل معادلته من حسابك');

        $before = ['name' => $k->name, 'target' => $k->target,
                   'formula' => hub_kpi_explain((array) $k->formula)];
        $k->update($attrs);
        $after = ['name' => $k->name, 'target' => $k->target,
                  'formula' => hub_kpi_explain((array) $k->formula)];

        hub_audit('تعديل مؤشر KPI', null, $k->id, $k->name, ['before' => $before, 'after' => $after]);

        return redirect()->route('kpis.index')->with('ok', '✏️ حُدّث المؤشر «' . $k->name . '»');
    }

    /**
     * **إسنادُ المالكِ المقترَح — نقرةٌ لا تأليف** (قرارُ المالك · بعد v2.539.0).
     *
     * تركُ إحدى وخمسين قائمةً منسدلةً فارغةً ليس احتراماً لقرارِ الإنسان بل
     * **تركٌ له بلا عون**: يفتح الشاشةَ فيجد واحداً وخمسين حقلاً فارغاً وثلاثين
     * اسماً في كلٍّ، فيغلقها — ويبقى «خارج الهدف» بلا من يُسأل عنه.
     *
     * فالاقتراحُ يُعرَض بدليله، وهذا البابُ يعتمده. **والقرارُ باقٍ للإنسان**:
     * لا يقع إسنادٌ بفتحِ الشاشة، ولا يُعتمَد مرشّحٌ لم يُطلَب.
     *
     * ويُقبل `owner_id` صريحاً (اختارَ القارئُ غيرَ المرشَّح) — ويمرّ **بالحارسِ
     * نفسِه**: لا يُسنَد المؤشّرُ لمن لا يبلغ الوحدةَ التي يقيسها. وإلّا أُعيد
     * عيبُ M-A1: كُلِّف بالمساءلةِ من لا يفتح الباب.
     */
    public function adopt(Request $r, string $id)
    {
        $this->gate();
        $k = KpiDef::findOrFail($id);
        abort_unless(hub_has_col('kpi_defs', 'owner_id'), 422, 'عمودُ المالك غيرُ مُرحَّل');

        $formula = (array) $k->formula;
        $module  = hub_str($formula['a']['module'] ?? '');

        $uid = trim(hub_str($r->input('owner_id')));
        if ($uid === '') {
            $s = \App\Support\Insights\Ownership::suggestForKpi($formula);
            abort_if($s['user_id'] === null, 422, (string) $s['why']);
            $uid = (string) $s['user_id'];
            $why = (string) $s['why'];
        } else {
            $why = 'اختيارٌ صريحٌ من شاشة المؤشّرات';
        }

        $u = \App\Models\User::find($uid);
        abort_unless($u && $u->isActive(), 422, 'المستخدَمُ غيرُ موجودٍ أو موقوف');
        abort_unless($module === '' || hub_can($u, $module, 'v'), 422,
            '«' . $u->name . '» لا يبلغ الوحدةَ التي يقيسها هذا المؤشّر — ولا يُسأل عمّا لا يراه');

        $k->update(['owner_id' => (string) $u->id]);
        hub_audit('إسناد مالك مؤشر', null, (string) $k->id, $k->name,
            ['after' => ['owner' => $u->name, 'why' => $why]]);

        return back()->with('ok', '👤 صار «' . $u->name . '» مالكَ «' . $k->name . '»');
    }

    /**
     * **اعتمادُ المرشَّحين المؤكَّدين جملةً** — وما دونهم يبقى للنظر.
     *
     * ولا يمسّ هذا البابُ ثلاثةً: مؤشّراً **له مالكٌ** سلفاً (قرارٌ سابقٌ لا
     * يُداس)، ومرشّحاً ثقتُه **ضعيفة** (يُعرَض ولا يُعتمَد جملةً)، ومؤشّراً
     * **لا دليلَ** على صاحبه (الفراغُ أصدقُ من أوّلِ اسمٍ في الدليل).
     */
    public function adoptAll(Request $r)
    {
        $this->gate();
        abort_unless(hub_has_col('kpi_defs', 'owner_id'), 422, 'عمودُ المالك غيرُ مُرحَّل');

        $done = 0; $left = 0;
        // ترتيبٌ حتميّ فلا يختلف ما يُعتمَد بين محرّكٍ ومحرّك
        foreach (KpiDef::orderBy('sort')->orderBy('id')->get() as $k) {
            if (trim((string) $k->owner_id) !== '') continue;        // قرارٌ سابقٌ لا يُداس

            $formula = (array) $k->formula;
            $s = \App\Support\Insights\Ownership::suggestForKpi($formula);
            if ($s['user_id'] === null || $s['confidence'] !== 'strong') { $left++; continue; }

            $u = \App\Models\User::find($s['user_id']);
            $module = hub_str($formula['a']['module'] ?? '');
            if (! $u || ! $u->isActive() || ($module !== '' && ! hub_can($u, $module, 'v'))) { $left++; continue; }

            $k->update(['owner_id' => (string) $u->id]);
            hub_audit('إسناد مالك مؤشر', null, (string) $k->id, $k->name,
                ['after' => ['owner' => $u->name, 'why' => (string) $s['why'], 'bulk' => true]]);
            $done++;
        }

        return back()->with('ok', "👥 أُسنِد {$done} مؤشّراً بمرشَّحٍ مؤكَّد"
            . ($left ? " — وبقي {$left} للنظر: دليلُه ضعيفٌ أو لا دليلَ له" : ''));
    }

    /**
     * إيقاف/تشغيل — الموقوف يختفي من اللوحات والملخّص ويبقى في الباني بمعادلته.
     * حملةٌ انتهت لا تُحذف كي تُبعث في موسمها القادم كما كانت.
     */
    public function toggle(string $id)
    {
        $this->gate();
        $k = KpiDef::findOrFail($id);
        $k->update(['active' => ! $k->active]);
        hub_audit($k->active ? 'تشغيل مؤشر KPI' : 'إيقاف مؤشر KPI', null, $k->id, $k->name);

        return back()->with('ok', $k->active
            ? '▶️ عاد «' . $k->name . '» إلى اللوحات'
            : '⏸ أُوقف «' . $k->name . '» — بقي هنا بمعادلته ولا يظهر في اللوحات');
    }

    /** ترتيب العرض: المؤشر الذي تنظر إليه أولاً يجب أن يكون أولاً */
    public function move(Request $r, string $id)
    {
        $this->gate();
        $dir = $r->input('dir') === 'down' ? 1 : -1;

        $all = KpiDef::orderBy('sort')->orderBy('created_at')->get();
        $i = $all->search(fn ($x) => $x->id === $id);
        if ($i === false) abort(404);
        $j = $i + $dir;
        if ($j < 0 || $j >= $all->count()) return back();

        // الترتيب يُعاد ترقيمه كاملاً: قيم `sort` المتساوية القديمة كانت تُبطل التبديل
        $order = $all->values()->all();
        [$order[$i], $order[$j]] = [$order[$j], $order[$i]];
        foreach ($order as $n => $one) $one->update(['sort' => $n]);

        return back()->with('ok', '↕️ أُعيد الترتيب');
    }

    public function destroy(string $id)
    {
        $this->gate();
        $k = KpiDef::findOrFail($id);
        $name = $k->name;
        hub_audit('حذف مؤشر KPI', null, $k->id, $name,
            ['before' => ['name' => $name, 'formula' => hub_kpi_explain((array) $k->formula)]]);
        $k->delete();

        return back()->with('ok', 'حُذف المؤشر «' . $name . '» — وبقي أثره في التدقيق');
    }

    /* ────────── داخلي ────────── */

    protected function validated(Request $r): array
    {
        return $r->validate([
            'name'     => ['required', 'string', 'max:190'],
            'unit'     => ['nullable', 'string', 'max:30'],
            // `1e400` عددٌ صالح نحوياً ولانهائيٌّ فعلاً — يُرفض قبل الكتابة لا بعدها
            // وحدٌّ أدنى معه (v2.325): السالبُ الضخم كان يمرّ ثم يُسقط MySQL بـ22003
            'target'   => ['nullable', 'numeric', 'min:-999999999999', 'max:999999999999'],
            'good'     => ['required', 'in:up,down'],
            // (WP-8.5) مالكٌ ودورة: «خارج الهدف» لا تصير فعلاً حتى يُعرف من يُسأل
            'owner_id' => ['nullable', 'uuid', \Illuminate\Validation\Rule::exists('users', 'id')],
            'period'   => ['nullable', 'string', 'max:20'],
            // نسبُ الهدف: من أين جاء الرقم؟ `baseline` لا يُكتب من الشاشة —
            // خطُّ الأساس **قياسٌ** يضبطه `hub:kpis-baseline` لا اختيارٌ يُدَّعى
            'target_basis' => ['nullable', 'in:policy,manual'],
            'target_note'  => ['nullable', 'string', 'max:300'],
            'a_agg'    => ['required', 'in:count,sum,avg,figure'],
            'a_module' => ['nullable', 'required_unless:a_agg,figure', 'string', 'max:60'],
            'a_col'    => ['nullable', 'string', 'max:60'],
            'a_st'     => ['nullable', 'string', 'max:120'],
            'combine'  => ['required', 'in:none,ratio_pct,ratio,diff,sum'],
            'b_agg'    => ['nullable', 'in:count,sum,avg,figure'],
            'b_module' => ['nullable', 'string', 'max:60'],
            'b_col'    => ['nullable', 'string', 'max:60'],
            'b_st'     => ['nullable', 'string', 'max:120'],
            'a_fig' => $fig = ['nullable', 'string', 'max:60'], 'a_company' => $fig, 'a_span' => $fig,
            'b_fig' => $fig, 'b_company' => $fig, 'b_span' => $fig,
        ]);
    }

    /** مقياسٌ واحد من مدخلاته: وحدتُه مسجَّلةٌ ومرئية، وحالتُه من سجلّها (فلترٌ ميّتٌ يُولد رقماً كاذباً) */
    private function side(array $d, string $p, string $state): array
    {
        if (($d["{$p}_agg"] ?? null) === FigureKpi::AGG) return FigureKpi::side(auth()->user(), (string) ($d["{$p}_fig"] ?? ''), (string) ($d["{$p}_company"] ?? ''), (string) ($d["{$p}_span"] ?? ''));
        $module = (string) ($d["{$p}_module"] ?? '');
        abort_unless(hub_mod($module) && hub_can(auth()->user(), $module, 'v'), 422, $p === 'a' ? 'اختر وحدة المقياس الأول' : 'اختر وحدة المقياس الثاني');
        $st = (string) ($d["{$p}_st"] ?? '');
        abort_unless($this->stateOk($module, $st), 422, $state . ' «' . trim(hub_str($st)) . '» ليست من خيارات هذه الوحدة — اختر حالةً من قائمتها');

        return ['agg' => $d["{$p}_agg"] ?: 'count', 'module' => $module, 'col' => $d["{$p}_col"] ?? null, 'st' => $st];
    }

    /** الحقول المحفوظة من مدخلاتٍ محقّقة — واحدةٌ للإضافة والتعديل فلا يفترقان */
    protected function attrs(array $d, ?KpiDef $existing = null): array
    {
        $formula = ['a' => $this->side($d, 'a', 'الحالة'), 'combine' => $d['combine']];
        if ($d['combine'] !== 'none') $formula['b'] = $this->side($d, 'b', 'حالةُ المقياس الثاني');

        abort_unless(KpiMath::bars($formula, auth()->user()) === [], 422, 'الحقل المختار محجوب عن دورك — اختر حقلاً تراه');

        $out = ['name' => $d['name'], 'unit' => $d['unit'] ?? null,
                'target' => hub_num($d['target'] ?? null), 'good' => $d['good'], 'formula' => $formula];

        /*
         * **نسبُ الهدفِ يتبع الرقم** (v2.539): هدفٌ كُتب في الشاشة نسبُه ما
         * أعلنه كاتبُه (`policy` التزامٌ · `manual` تقدير)، و«خطُّ الأساس»
         * (`baseline`) **لا يُدَّعى من الشاشة** — هو قياسٌ يضبطه أمرُه.
         * ورقمٌ لم يتغيّر يحتفظ بنسبه: تعديلُ اسمِ المؤشّرِ وحدَه كان يمحو
         * أنّ هدفَه مقيسٌ فيصير رقماً صامتاً بلا سند.
         */
        if (hub_has_col('kpi_defs', 'target_basis')) {
            $target = $out['target'];
            $same = $existing !== null && $existing->target !== null && $target !== null
                && abs((float) $existing->target - (float) $target) < 0.000001;

            if ($target === null) {
                $out['target_basis'] = null;
                $out['target_note'] = null;
            } elseif ($same && trim((string) $existing->target_basis) !== ''
                && ! ($existing->target_basis === 'baseline' && ! KpiMath::same($formula, (array) $existing->formula))) {
                $out['target_basis'] = $existing->target_basis;
                $out['target_note'] = ($n = trim(hub_str($d['target_note'] ?? ''))) !== ''
                    ? mb_substr($n, 0, 300) : $existing->target_note;
            } elseif ($same && $existing->target_basis === 'baseline') {
                // خطُّ أساسٍ قيس بقاعدةٍ أخرى ليس قياساً لهذه: يبقى الرقمُ ويسقط عنه وصفُ «مقيس»
                $out['target_basis'] = 'manual';
                $out['target_note'] = ($n = trim(hub_str($d['target_note'] ?? ''))) !== '' && $n !== trim((string) $existing->target_note)
                    ? mb_substr($n, 0, 300) : 'قيس بالقاعدة السابقة، ولم يُقس بالقاعدة الحالية.';
                if (hub_has_col('kpi_defs', 'baseline_at')) $out['baseline_at'] = null;
            } else {
                $out['target_basis'] = ($d['target_basis'] ?? '') === 'policy' ? 'policy' : 'manual';
                $out['target_note'] = ($n = trim(hub_str($d['target_note'] ?? ''))) !== ''
                    ? mb_substr($n, 0, 300) : null;
                if (hub_has_col('kpi_defs', 'baseline_at')) $out['baseline_at'] = null;
            }
        }

        // **وإعدادُ النوعِ يُكمل النواقص**: نسبةٌ بلا «٪»، أو مبلغٌ بلا عملة،
        // أو مؤشّرٌ بلا دورة — كلُّها تُملأ من نوعِ المعادلة لا تُترك «—»
        $kindDef = \App\Support\Insights\KpiCentre::kindDefaults(
            \App\Support\Insights\KpiCentre::kind($formula, $out['unit']));
        if (trim((string) $out['unit']) === '' && $kindDef['unit'] !== null) $out['unit'] = $kindDef['unit'];

        // العمودان مضافان في هجرة الطور ٨ — يُكتبان بحارسٍ فلا تسقط الكتابة
        // على نسخةٍ لم تُرحَّل بعد (الإضافةُ لا الكسر)
        if (hub_has_col('kpi_defs', 'owner_id')) $out['owner_id'] = $d['owner_id'] ?? null;
        if (hub_has_col('kpi_defs', 'period')) {
            $out['period'] = ($p = trim(hub_str($d['period'] ?? ''))) === ''
                ? $kindDef['period']                // لا «—»: دورةُ النوعِ افتراضاً
                : mb_substr($p, 0, 20);             // القصُّ بعرض العمود الصريح عند الكاتب
        }

        return $out;
    }
}
