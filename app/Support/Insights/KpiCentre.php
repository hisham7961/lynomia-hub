<?php

namespace App\Support\Insights;

use App\Models\KpiDef;
use App\Support\Finance\Currency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * مركزُ المؤشّرات (WP-8.5 · spec §6.9 · §47) — **قراءةٌ لا محرّكٌ ثانٍ**.
 *
 * القيمةُ تبقى من `hub_kpi_value` وحدَه (المحرّك القائم الذي يحترم `hub_scope`
 * و`hub_can`)، وهذا الصنفُ يضيف فوقها ما تطلبه المواصفة ولا يملكه أحد:
 * مالكاً ودورةً وانحرافاً واتّجاهاً وحالةً صحّية — وقائمةَ «خارج الهدف».
 *
 * ولماذا صنفٌ ثالث بدل توسيع `hub_kpis`؟ لأنّ `helpers.php` مِلكُ الطور الأول
 * (§٠.٤) ولأنّ الشاشاتِ القائمة تستهلك شكلَ `hub_kpis` كما هو — فالتوسيعُ هنا
 * **يستهلكه ولا يكرّره**: القيمةُ والنبرةُ والشرحُ تُقرأ منه حرفياً.
 *
 * ═══ العيبُ الذي يُغلقه هذا الصنف ═══
 * مؤشّرٌ يُرشِّح حالةً **لا وجودَ لها في السجل** يقرأ صفراً أبداً — وصفرٌ مقابل
 * هدفٍ صفرٍ باتّجاه «الأقلّ أفضل» كان يُعرض **«على الهدف»**. فالنظامُ يهنّئ
 * نفسَه على قياسٍ لم يقع. هنا: الفلترُ الميّت يُرصد ويُسمّى، والحالةُ الصحّية
 * تصير `dead` — لا «على الهدف» ولا «خارج الهدف»، بل **«لا يُقاس»**.
 */
class KpiCentre
{
    /** مفتاحُ السلسلة الزمنية للمؤشّرات في `metric_points` (§6.9) */
    public const MODULE = 'kpis';
    public const METRIC = 'value';

    /**
     * حزامُ «تحذير» حول الهدف — **نفسُ عتبة `hub_kpis`** حرفياً (٨٠٪ صعوداً،
     * ١٢٠٪ نزولاً)، فلا عتبتان لشيءٍ واحد. النبرةُ تُقرأ من هناك لا تُحسب هنا.
     */
    public const NEAR_BAND = 0.20;

    /** مدى قراءة الاتّجاه بالأيام — مطابقٌ لمدى `DataQuality::history` */
    public const TREND_DAYS = 60;

    /** ترجمةُ الحالة الصحّية إلى العربية — مفرداتٌ واحدةٌ للشاشة والاختبار */
    public const HEALTH = [
        'on'       => 'على الهدف',
        'warn'     => 'تحذير',
        'off'      => 'خارج الهدف',
        'dead'     => 'لا يُقاس — فلترٌ لا يطابق السجل',
        'nodata'   => 'لا يُحسب',
        'notarget' => 'بلا هدف',
    ];

    /**
     * **أنواعُ المؤشّرات** — لأنّ «إعداداً كاملاً» ليس واحداً لكلِّ مؤشّر.
     *
     * نسبةٌ مئويّةٌ هدفُها بين صفرٍ ومئة وتُعرض بمنزلةٍ واحدةٍ ولاحقةِ «٪»؛
     * ومبلغٌ يُعرض بفواصلِ الآلافِ وعملةِ الأساس؛ وعدٌّ رقمٌ صحيحٌ باسمِ معدوده؛
     * ومتوسّطٌ بمنزلتين. وخلطُها في قالبٍ واحد هو ما جعل الشاشةَ تقرأ
     * «١٢٥٠٠٠ · الهدف ١٢٠٠٠٠» بلا عملةٍ ولا فاصلة.
     */
    public const KIND_PCT = 'pct';
    public const KIND_MONEY = 'money';
    public const KIND_AVG = 'avg';
    public const KIND_COUNT = 'count';

    public const KIND_LABEL = [
        self::KIND_PCT   => 'نسبة مئويّة',
        self::KIND_MONEY => 'مبلغ',
        self::KIND_AVG   => 'متوسّط',
        self::KIND_COUNT => 'عدّ',
    ];

    /**
     * نوعُ المؤشّرِ من معادلته — **مشتقٌّ لا مخزَّن**: عمودٌ ثالثٌ يحمل النوعَ
     * ينحرف عن المعادلةِ يومَ تُعدَّل المعادلةُ وحدَها، فيُعرض مبلغٌ بلاحقةِ «٪».
     */
    public static function kind(array $formula, ?string $unit = null): string
    {
        if (($formula['combine'] ?? 'none') === 'ratio_pct') return self::KIND_PCT;
        if (trim((string) $unit) === '٪') return self::KIND_PCT;

        $agg = hub_str($formula['a']['agg'] ?? 'count', 'count');
        if ($agg === 'avg') return self::KIND_AVG;
        if ($agg === 'count') return self::KIND_COUNT;

        // `sum` على عمودٍ ماليّ ⇒ مبلغ. والماليّةُ تُعرف من وحدةِ المقياس لا من اسمِ عموده:
        // سجلُّ الوحدات يُعلن `money` على الحقولِ المبلغيّة، وما عداها مجموعٌ عدديّ.
        return self::isMoney($formula['a'] ?? []) ? self::KIND_MONEY : self::KIND_COUNT;
    }

    /** أهذا المقياسُ مجموعُ عمودٍ ماليّ؟ — من سجلّ الوحدة لا من تخمينِ الاسم */
    protected static function isMoney($metric): bool
    {
        if (! is_array($metric)) return false;
        if (FigureKpi::is($metric)) return true;
        $def = hub_mod(hub_str($metric['module'] ?? ''));
        if (! $def) return false;

        $ck = hub_str($metric['col'] ?? '');
        if ($ck === '') return false;

        $col = collect($def['fields'])->firstWhere('key', $ck)
            ?: collect($def['fields'])->firstWhere('col', $ck);

        return (bool) ($col['money'] ?? false);
    }

    /**
     * **إعدادُ النوع** — الوحدةُ والدورةُ ومنازلُ العرض ومدى الهدف المقبول.
     *
     * دورةُ العدّ «لحظي» لا «شهري»: عدُّ المفتوحِ الآن **رصيدٌ قائم** يُقرأ
     * لحظةَ النظر، لا تدفّقٌ يُجمَع على شهر — وتسميتُه «شهريّاً» تَعِد بجمعٍ
     * لا يقع. والمجاميعُ والنسبُ تدفّقاتٌ فدورتُها شهريّة.
     *
     * @return array{unit: ?string, period: string, decimals: int, min: ?float, max: ?float}
     */
    public static function kindDefaults(string $kind): array
    {
        return match ($kind) {
            self::KIND_PCT => ['unit' => '٪', 'period' => 'شهري', 'decimals' => 1, 'min' => 0.0, 'max' => 100.0],
            self::KIND_MONEY => ['unit' => \App\Support\Finance\Currency::base(), 'period' => 'شهري',
                                 'decimals' => 0, 'min' => null, 'max' => null],
            self::KIND_AVG => ['unit' => null, 'period' => 'شهري', 'decimals' => 2, 'min' => null, 'max' => null],
            default => ['unit' => null, 'period' => 'لحظي', 'decimals' => 0, 'min' => 0.0, 'max' => null],
        };
    }

    /**
     * عرضُ قيمةٍ بنوعها — رقمٌ واحدٌ بمنازلَ واحدةٍ ووحدةٍ واحدة في كلِّ شاشة.
     * كان كلُّ سطحٍ يقصّ أصفارَه بطريقته فاختلف الرقمُ نفسُه بين بطاقةٍ وجدول.
     *
     * **والمبلغُ بمنازل عملته** (الدينارُ ثلاثٌ دائماً). و`decimals` نوعِ المال يبقى لتقريبِ خطِّ
     * الأساس وحدَه: عمودُ الهدف بمنزلتين.
     */
    public static function format($value, string $kind, ?string $unit = null, bool $money = false): string
    {
        if ($value === null) return '—';

        $u = trim((string) ($unit ?? self::kindDefaults($kind)['unit']));
        if ($money || $kind === self::KIND_MONEY) return trim(self::figure($value, true, $u) . ' ' . $u);

        $txt = self::trimmed((float) $value, self::kindDefaults($kind)['decimals']);

        return $u === '' ? $txt : ($u === '٪' ? $txt . '٪' : $txt . ' ' . $u);
    }

    /**
     * الرقمُ **وحدَه بلا وحدته** (الانحراف، والاتجاه، والهدف داخل شارة): المبلغُ بمنازل العملةِ التي
     * تسمّيها وحدتُه («د.ك» · «د.ك/شهر» · «عميل (دولار)»)، وغيرُه بمنازل نوعه بلا أصفارٍ زائدة.
     */
    public static function figure($value, bool $money, ?string $unit = null, ?string $kind = null): string
    {
        if ($value === null) return '—';
        if (! $money) return self::trimmed((float) $value, $kind === null ? 1 : self::kindDefaults($kind)['decimals']);

        $u = trim((string) $unit);
        $parts = Currency::known($u) ? [$u] : preg_split('~[\s/()]+~u', $u, -1, PREG_SPLIT_NO_EMPTY);

        return Currency::format((float) $value, collect($parts)->first(fn ($p) => Currency::known($p)));
    }

    /** ٨٠٫٠ ⇒ ٨٠ */
    private static function trimmed(float $value, int $places): string
    {
        $txt = number_format($value, $places);

        return $places > 0 ? rtrim(rtrim($txt, '0'), '.') : $txt;
    }

    /**
     * **ما ينقص هذا المؤشّرَ ليكون مُعَدّاً** — قائمةُ نواقصَ تُقال لا حكمٌ صامت.
     *
     * «لا مؤشّرَ بلا إعداد» قاعدةٌ لا تُفرَض بالنيّة: شاشةٌ تعرض «—» في خانةِ
     * الهدفِ والدورةِ والمالك تبدو عاملةً وهي لا تُحاسِب أحداً على شيء.
     *
     * @return array<int, string>
     */
    public static function missingConfig(array $row): array
    {
        $gaps = [];

        if ($row['foreign'] ?? false) $gaps[] = 'مبالغُه كلُّها بعملة ' . $row['unit'] . ' ووحدتُه بغيرها، فلا يُقارَن بهدفه';
        if ($row['target_hidden'] ?? false) {
            $gaps[] = 'هدفُه قياسُ المنشأة كلِّها، ولا يُعرض في نطاقك';
        } elseif ($row['target'] === null) {
            // **والنقصُ يُقال بسببه**: «بلا هدف» على وحدةٍ لم يُسجَّل فيها شيءٌ بعدُ
            // ليس إهمالاً في الإعداد — لا شيءَ يُقاس منه خطُّ أساس. وخلطُهما
            // يجعل القائمةَ تطلب ما لا يُمكن فعلُه، فتُهمَل كلُّها.
            $v = $row['value'] ?? null;
            $gaps[] = ($v === null || abs((float) $v) < 0.000001)
                ? 'بلا هدف — ' . (($row['why'] ?? null) ? 'ولا قيمةَ تُقاس: ' . $row['why'] : 'ولا بياناتٍ بعدُ لقياس خطِّ أساس')
                : 'بلا هدف — يُضبط بخطِّ أساسٍ مقيس';
        }
        if (trim((string) ($row['unit'] ?? '')) === '' && ($row['kind'] ?? '') !== self::KIND_COUNT) {
            $gaps[] = 'بلا وحدة قياس';
        }
        if (trim((string) ($row['period'] ?? '')) === '') $gaps[] = 'بلا دورة';
        if ($row['target'] !== null && trim((string) ($row['target_basis'] ?? '')) === '') {
            $gaps[] = 'هدفٌ بلا نسب — لا يُعرف أمقيسٌ هو أم التزام';
        }

        return $gaps;
    }

    /**
     * الفلاترُ الميّتة في معادلة: حالةٌ مطلوبةٌ لا يعرفها سجلُّ وحدتها.
     *
     * صنفان يُرصدان معاً لأنّ أثرَهما واحد (رقمٌ كاذب):
     *  • حالةٌ **خارج خيارات** الوحدة ⇒ العدُّ صفرٌ أبداً.
     *  • حالةٌ على وحدةٍ **بلا حقل حالة** أصلاً ⇒ الفلترُ يسقط صامتاً فتُعدّ
     *    كلُّ السجلات تحت اسمٍ يعد بالتصفية (وحدةُ الموردين مثالٌ حيّ).
     *
     * @return array<int, array{side:string, module:string, label:string, status:string, why:string}>
     */
    public static function deadFilters(array $formula): array
    {
        $out = [];
        foreach (['a', 'b'] as $side) {
            $m = $formula[$side] ?? null;
            if (! is_array($m)) continue;

            $st = trim(hub_str($m['st'] ?? ''));
            if ($st === '') continue;

            $mk = hub_str($m['module'] ?? '');
            $def = hub_mod($mk);
            if (! $def) continue;                       // وحدةٌ مجهولة: `hub_kpi_value` يردّ null أصلاً

            $skey = (string) ($def['status'] ?? '');
            $opts = $skey
                ? (array) (collect($def['fields'])->firstWhere('key', $skey)['options'] ?? [])
                : [];

            if ($skey === '') {
                $out[] = ['side' => $side, 'module' => $mk, 'label' => (string) $def['label'],
                          'status' => $st,
                          'why' => 'الوحدة بلا حقل حالة — الفلتر يسقط صامتاً فتُعدّ كل السجلات'];
                continue;
            }
            if ($opts && ! in_array($st, $opts, true)) {
                $out[] = ['side' => $side, 'module' => $mk, 'label' => (string) $def['label'],
                          'status' => $st,
                          'why' => 'حالةٌ خارج خيارات الوحدة — العدّ صفرٌ أبداً'];
            }
        }

        return $out;
    }

    /**
     * صفوفُ المركز — مرتّبةً ترتيباً حتميّاً (`sort` ثم `id`؛ `created_at`
     * بدقّة الثانية قرعةٌ بين المحرّكين، انظر CLAUDE.md).
     *
     * القيمةُ والنبرةُ والشرح من `hub_kpis` حرفياً؛ والمالكُ والدورةُ والانحرافُ
     * والاتّجاهُ والحالةُ الصحّية تُضاف هنا. واستعلاماتُ الاتّجاه **واحدةٌ
     * للجميع** (`hub_metric_bulk_series`) لا واحدٌ لكل صفّ.
     */
    public static function rows($user = null, bool $withHidden = true): array
    {
        if (! Schema::hasTable('kpi_defs')) return [];
        $user = $user ?? auth()->user();

        $hasActive = hub_has_col('kpi_defs', 'active');
        $hasOwner  = hub_has_col('kpi_defs', 'owner_id');
        $hasPeriod = hub_has_col('kpi_defs', 'period');
        $hasBasis  = hub_has_col('kpi_defs', 'target_basis');

        $defs = KpiDef::when($hasActive && ! $withHidden, fn ($q) => $q->where('active', true))
            ->orderBy('sort')->orderBy('id')->get();
        if ($defs->isEmpty()) return [];

        // القيمةُ من المحرّك الواحد — نداءٌ واحدٌ لكل المؤشّرات ثم مطابقةٌ بالمعرّف
        $computed = collect(hub_kpis($user, true))->keyBy('id');

        $ownerNames = [];
        if ($hasOwner) {
            $ids = $defs->pluck('owner_id')->filter()->unique()->values()->all();
            if ($ids) {
                $ownerNames = DB::table('users')->whereIn('id', $ids)
                    ->orderBy('id')->pluck('name', 'id')->all();
            }
        }

        $org = self::seesOrg($user);
        $series = $org ? self::series($defs, self::TREND_DAYS) : [];

        $out = [];
        foreach ($defs as $k) {
            $formula = (array) $k->formula;
            $c = (array) ($computed[$k->id] ?? []);
            $value = $c['value'] ?? null;
            $money = (bool) ($c['money'] ?? false);
            $target = self::target($k, $user);
            $good = ($k->good ?? 'up') === 'down' ? 'down' : 'up';

            $dead = self::deadFilters($formula);
            $whole = $org && KpiMath::bars($formula, $user) === [];

            // الفرقُ الخام ثم **الانحرافُ بإشارة الاتجاه**: تحت الهدف سيّئٌ
            // صعوداً وحسنٌ نزولاً — والطرحُ وحده يقول العكسَ في نصف الحالات
            $foreign = self::foreign($k->unit, $c['cur'] ?? null);      // دولارٌ لا يُطرح من هدفٍ بالدينار
            $delta = ($value !== null && $target !== null && ! $foreign) ? round((float) $value - $target, 4) : null;
            $variance = $delta === null ? null : ($good === 'up' ? $delta : -$delta);
            $variancePct = ($variance !== null && $target !== null && abs($target) > 0.000001)
                ? round($variance * 100 / abs($target), 1) : null;

            // الاتّجاهُ من لقطةٍ حُسبت على المنشأة كلِّها — لا يُقال لمن يرى بعضَها أو حُجب عنه حقلُها. ولا اتّجاهَ تحت مؤشّرٍ
            // «لا يُحسب»: ما في لقطاته السابقةِ هو الرقمُ الذي رُفض اليوم
            $seen = $whole && ($c['why'] ?? null) === null ? ($series[$k->id] ?? []) : [];
            $line = self::inCurrency($seen, $c['cur'] ?? null);

            $out[] = [
                'id' => $k->id,
                'name' => $k->name,
                'unit' => $unit = $c['unit'] ?? $k->unit,      // عملةُ المال الحقيقية حين تخالف المكتوبة
                'value' => $value,
                // لِمَ لا قيمة (عملاتٌ مختلطة · حقلٌ فارغ) — يُقال حيث يظهر المؤشّر، وnull حين لا سببَ معلوم
                'why' => $c['why'] ?? null,
                'money' => $money,
                'target' => $target,
                // له هدفٌ هو قياسُ المنشأة كلِّها فلا يُقال لهذا القارئ — غيرُ «بلا هدف»
                'target_hidden' => $target === null && $k->target !== null,
                'foreign' => $foreign,
                'good' => $good,
                'active' => $hasActive ? (bool) $k->active : true,
                'tone' => (string) ($c['tone'] ?? ''),
                'explain' => (string) ($c['explain'] ?? hub_kpi_explain($formula)),
                'owner_id' => $hasOwner ? $k->owner_id : null,
                'owner' => $hasOwner && $k->owner_id ? ($ownerNames[$k->owner_id] ?? null) : null,
                'period' => $hasPeriod ? $k->period : null,
                // نوعُ المؤشّرِ وإعدادُه ونسبُ هدفه — بها تُعرض القيمةُ بوحدتها
                // وتُعرف مصادرُ الهدف، وبها تُحسب «ما ينقصه ليكون مُعَدّاً»
                'formula' => $formula,          // يقرؤها مقترِحُ المالك (Ownership)
                'kind' => $kind = self::kind($formula, $k->unit),
                'kind_label' => self::KIND_LABEL[$kind] ?? '',
                'shown' => self::format($value, $kind, $unit, $money),
                'target_shown' => self::format($target, $kind, $k->unit, $money),
                'target_basis' => $hasBasis ? $k->target_basis : null,
                'target_note' => $hasBasis && $whole ? $k->target_note : null,
                'baseline_at' => $hasBasis ? $k->baseline_at : null,
                'delta' => $delta,
                'variance' => $variance,
                'variance_pct' => $variancePct,
                'dead' => $dead,
                'health' => $health = self::health($value, $target, $dead, (string) ($c['tone'] ?? '')),
                // «بلا هدف» لا تُقال لما له هدفٌ لا يُقارَن به أو لا يُعرض لهذا القارئ
                'health_label' => match (true) {
                    $health === 'notarget' && $foreign => 'لا يُقارَن بهدفه',
                    $health === 'notarget' && $target === null && $k->target !== null => 'هدفُه خارج نطاقك',
                    default => self::HEALTH[$health],
                },
                'org' => $whole,
                'trend' => self::trend($line),
                'trend_restarts' => count($line) < count($seen),
                'cur' => $c['cur'] ?? null,
                'rule' => self::rule($k, $user),
            ];
            // «لا مؤشّرَ بلا إعداد»: النواقصُ تُحسب بعد اكتمال الصفّ فتقرأ حقولَه كلَّها
            $out[count($out) - 1]['missing'] = self::missingConfig($out[count($out) - 1]);
            // **المالكُ قرارُ إنسانٍ لا حقلٌ يُملأ آليّاً** — فلا يُخلَط بنواقصِ
            // الإعدادِ التي يسدّها أمرٌ واحد، ويُعَدّ على حدة كي لا يُغرِق القائمة
            $out[count($out) - 1]['needs_owner'] = ($k->owner_id ?? null) === null;
        }

        return $out;
    }

    /**
     * **أيرى هذا القارئُ المنشأةَ كلَّها؟** — اللقطةُ اليوميةُ وتحليلُ الذكاء محسوبان في سياق النظام، ومن
     * حُصر في شركاتٍ أو مشاريعَ أو عملاءَ قيمتُه بعضُهما؛ فعرضُهما له يقول أرقامَ غيره.
     */
    public static function seesOrg($user = null): bool
    {
        $user = $user ?? auth()->user();

        return ! $user || (! hub_scoped($user) && hub_company_ids($user) === null && hub_client_ids($user) === null);
    }

    /** أيقرأ هذا القارئُ المؤشّرَ على المنشأة كلِّها — نطاقاً وحقولاً؟ */
    public static function seesWhole(KpiDef $k, $user = null): bool
    {
        return self::seesOrg($user) && KpiMath::bars((array) $k->formula, $user ?? auth()->user()) === [];
    }

    /** أوحدةُ المؤشّر عملةٌ غيرُ عملةِ مالِه؟ — فهدفُه المكتوبُ بها لا يُطرح منه ولا يُحكم به */
    public static function foreign(?string $unit, ?string $cur): bool
    {
        return ($cur ?? '') !== '' && Currency::known((string) $unit) && Currency::canon($unit) !== $cur;
    }

    /** الهدفُ لهذا القارئ: خطُّ الأساسِ **قياسُ المنشأة** (`hub:kpis-baseline`) فلا يُقال لمن حُجب عنه بعضُه */
    public static function target(KpiDef $k, $user = null): ?float
    {
        if ($k->target === null || (($k->target_basis ?? null) === 'baseline' && ! self::seesWhole($k, $user))) return null;

        return (float) $k->target;
    }

    /**
     * الحالةُ الصحّية — بترتيبِ صدقٍ لا بترتيبِ تفاؤل:
     *  ١) فلترٌ ميّت ⇒ `dead` **قبل أي حكم** (وإلا هنّأ النظامُ نفسَه بصفرٍ كاذب).
     *  ٢) لا قيمة ⇒ `nodata`. ٣) لا هدف ⇒ `notarget` (لا هدفَ مخترَع).
     *  ٤) وإلا فنبرةُ `hub_kpis` كما هي: ok ⇒ على الهدف · wn ⇒ تحذير · bad ⇒ خارج الهدف.
     */
    public static function health($value, ?float $target, array $dead, string $tone): string
    {
        if ($dead) return 'dead';
        if ($value === null) return 'nodata';
        if ($target === null) return 'notarget';

        return match ($tone) {
            'ok' => 'on',
            'wn' => 'warn',
            'bad' => 'off',
            default => 'notarget',
        };
    }

    /**
     * نقاطُ كلِّ مؤشّرٍ **منذ بدأت قاعدتُه الحالية**: لقطةٌ حُسبت بقاعدةٍ أخرى ليست أمسَ هذا الرقم، ووصلُهما
     * بخطٍّ واحدٍ يرسم صعوداً صنعه التعديل. والمالُ **بعملةٍ واحدة** كذلك (`inCurrency`).
     *
     * @param  iterable<KpiDef>  $defs
     * @return array<string, list<array{at: \Illuminate\Support\Carbon, value: float, source: ?string, cur?: ?string}>>
     */
    public static function series(iterable $defs, int $days): array
    {
        $defs = collect($defs);
        $all = hub_metric_bulk_series(self::MODULE, $defs->pluck('id')->all(), [self::METRIC], $days);
        $out = [];
        foreach ($defs as $k) {
            $since = $k->rule_since ?? null;
            $out[$k->id] = array_values(array_filter($all[$k->id][self::METRIC] ?? [],
                fn (array $p) => $since === null || $p['at']->gte($since)));
            if (! KpiMath::isMoney((array) $k->formula)) continue;
            // لقطةٌ سبقت حفظَ العملة تُقرأ بعملة الوحدة إن لم يُكتب فيها غيرُها قطّ، وإلا لا يُعرف ما هي (`null`)
            $only = false;
            foreach ($out[$k->id] as $i => $p) {
                $out[$k->id][$i]['cur'] = $p['meta']['cur'] ?? ($only === false ? $only = KpiMath::onlyCurrency((array) $k->formula) : $only);
            }
        }

        return $out;
    }

    /**
     * **آخرُ اللقطات المتّصلة بعملة الرقم القائم**: ألفُ دولارٍ أمسَ وتسعُمئة دينارٍ اليومَ ليست نزولاً، فالخطُّ
     * يبدأ من آخر تبدّل. وصفرٌ بلا عملةٍ يوافق كلَّ عملة، وما ليس مالاً لا يُسأل.
     *
     * @param  list<array{at: \Illuminate\Support\Carbon, value: float, source: ?string, cur?: ?string}>  $points
     * @return list<array{at: \Illuminate\Support\Carbon, value: float, source: ?string, cur?: ?string}>
     */
    public static function inCurrency(array $points, ?string $cur): array
    {
        for ($i = count($points) - 1; $i >= 0; $i--) {
            $was = array_key_exists('cur', $points[$i]) ? $points[$i]['cur'] : '';
            if ($was === null || ($was !== '' && filled($cur) && ! Currency::same($was, $cur))) break;
            $cur = $was ?: $cur;
        }

        return array_slice($points, $i + 1);
    }

    /**
     * **من أين جاء هذا الرقم؟** — قاعدتُه بالكلمات، ونسختُها ومنذ متى، ومصدرُ كلِّ مقياسٍ فيها.
     *
     * والرابطُ يفتح السجلّاتِ نفسَها التي يعدّها (بحالتها حين تُرشَّح)، لمن يرى وحدتَها وحدَه.
     *
     * @return array{words: string, version: int, since: ?\Illuminate\Support\Carbon, before: list<array<string, mixed>>, sources: list<array{module: string, label: string, reads: string, url: ?string}>}
     */
    public static function rule(KpiDef $k, $user = null): array
    {
        $f = (array) $k->formula;
        $sources = [];
        foreach (($f['combine'] ?? 'none') === 'none' ? ['a'] : ['a', 'b'] as $side) {
            if (! is_array($m = $f[$side] ?? null)) continue;
            $mk = hub_str($m['module'] ?? '');
            $def = hub_mod($mk);
            $st = trim(hub_str($m['st'] ?? ''));
            // `org=1`: المؤشّرُ عدّ كلَّ ما يراه قارئه، فلا تُصفّيه شركةُ المبدّل ولا عرضُه المحفوظ
            $sources[] = ['module' => $mk, 'label' => $def ? (string) $def['label'] : 'وحدة غير معروفة',
                'reads' => hub_kpi_explain(['a' => $m]),
                'url' => FigureKpi::is($m) ? FigureKpi::url($m, $user ?? auth()->user()) : ($def && hub_can($user, $mk, 'v')
                    ? route('m.index', ['module' => $mk, 'org' => 1] + ($st !== '' && ($def['status'] ?? null) ? ['status' => $st] : [])) : null)];
        }

        return ['words' => hub_kpi_explain($f), 'version' => (int) ($k->rule_version ?? 1) ?: 1,
            'since' => $k->rule_since ?? null, 'before' => array_map(fn ($b) => is_array($b) && isset($b['was']) ? ['words' => hub_kpi_explain((array) $b['was'])] + $b : $b, array_values((array) ($k->rules_before ?? []))), 'sources' => $sources];
    }

    /**
     * الاتّجاه من السلسلة اليومية. **نقطةٌ واحدةٌ لا تصنع اتّجاهاً**: `delta`
     * تبقى null ولا يُرسم خطُّ صفرٍ كاذب (نفسُ قاعدة `DataQuality::moduleTrend`).
     */
    public static function trend(array $points): array
    {
        $out = ['points' => count($points), 'first' => null, 'last' => null,
                'delta' => null, 'dir' => null, 'series' => $points];
        if (count($points) < 1) return $out;

        $out['first'] = (float) $points[0]['value'];
        $out['last'] = (float) $points[count($points) - 1]['value'];
        if (count($points) < 2) return $out;

        $d = round($out['last'] - $out['first'], 4);
        $out['delta'] = $d;
        $out['dir'] = $d > 0 ? 'up' : ($d < 0 ? 'down' : 'flat');

        return $out;
    }

    /** المؤشّراتُ خارج الهدف (§47) — وما لا يُقاس معها، فالعمى ليس نجاحاً */
    public static function offTarget(array $rows): array
    {
        return array_values(array_filter($rows,
            fn ($r) => ($r['active'] ?? true) && in_array($r['health'], ['off', 'dead'], true)));
    }

    /** المؤشّراتُ على هدفها — للعدّ ولاختبار أنّ الميّتَ ليس منها */
    public static function onTarget(array $rows): array
    {
        return array_values(array_filter($rows,
            fn ($r) => ($r['active'] ?? true) && $r['health'] === 'on'));
    }

    /** ملخّصُ الصحّة عدداً — كلُّ مؤشّرٍ في خانةٍ واحدة، والمجموعُ هو العدد */
    public static function summary(array $rows): array
    {
        $live = array_filter($rows, fn ($r) => $r['active'] ?? true);
        $out = ['total' => count($live)] + array_fill_keys(array_keys(self::HEALTH), 0);
        foreach ($live as $r) $out[$r['health']] = ($out[$r['health']] ?? 0) + 1;

        return $out;
    }

    /**
     * لقطةٌ يومية لكل مؤشّر (§6.9): `('kpis', <id>, 'value')`.
     *
     * تُكتب في **سياق النظام** (بلا مستخدم) فالرقمُ رقمُ المنشأة لا رقمُ من فتح
     * الشاشة — كما تفعل `ExecutionStats::snapshot`. و`hub_metric_put` مفتاحُها
     * (وحدة، سجل، مقياس، لحظة) فإعادةُ التشغيل في اليوم نفسِه **تُحدِّث ولا
     * تكرّر**. والقيمةُ `null` لا تُكتب: «لا قياس» ليس صفراً.
     */
    public static function snapshot(?string $at = null): int
    {
        if (! Schema::hasTable('kpi_defs') || ! Schema::hasTable('metric_points')) return 0;

        $t = $at ? \Illuminate\Support\Carbon::parse($at)->startOfDay() : now()->startOfDay();
        $hasActive = hub_has_col('kpi_defs', 'active');
        $n = 0;

        // الترقيمُ بالمعرّف وحدَه: `chunkById` يرشّح بـ`id > الأخير`، فترتيبٌ
        // سابقٌ عليه (`sort`) يجعل الصفحةَ التالية تقفز فوق صفوفٍ لم تُكتب.
        // وترتيبُ الكتابة لا معنى له هنا — كلُّ نقطةٍ مفتاحُها سجلُّها.
        KpiDef::when($hasActive, fn ($q) => $q->where('active', true))
            ->chunkById(100, function ($chunk) use ($t, &$n) {
                foreach ($chunk as $k) {
                    ['value' => $v, 'cur' => $cur] = KpiMath::value((array) $k->formula);      // سياقُ النظام: بلا مستخدم
                    if ($v === null) continue;
                    // والعملةُ مع المبلغ: بلا ذلك لا يُعرف أيُطرح منه رقمُ الغد
                    hub_metric_put(self::MODULE, $k->id, self::METRIC, $v, $t, 'auto', $cur === null ? [] : ['cur' => $cur]);
                    $n++;
                }
            }, 'id');

        return $n;
    }
}
