<?php

namespace App\Support\Insights;

use App\Models\KeyResult;
use App\Models\KpiDef;
use App\Models\Objective;
use App\Models\User;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * **مصدرُ النتيجة الرئيسية — لا يُختار ما لا يقرؤه كاتبُه.**
 *
 * القيمةُ الآليةُ يحسبها المجدولُ في سياق النظام ويكتبها في `current_value`، وهو عمودٌ يقرؤه كلُّ من
 * يرى النتيجة. فاختيارُ المصدرِ **إفشاءٌ يقرّره كاتبُه**: من يرى الفواتيرَ يقرّر أن يُعلن مجموعَها على
 * هدفٍ مشترك، ومن لا يراها لا يفتحها لنفسه بنتيجةٍ يكتبها هو. ومن يرى بعضَها كذلك: المجدولُ يقيس
 * الشركةَ كلَّها (`companyOf`) أو المنشأة، لا ما يراه الكاتب.
 */
final class KrSource
{
    private const PICKED = ['source', 'src_module', 'src_col', 'src_status', 'src_record', 'src_metric', 'kpi_id',
        'company_id', 'objective_id'];

    /** ما يقيس سجلّاتٍ كثيرة — فمداه الشركةُ أو المنشأة، لا سجلٌّ واحد */
    private const COUNTED = ['kpi', 'count', 'sum', 'avg'];

    /** سلاسلُ النظام ليست وحداتٍ في السجلّ: يختارها من تُعرض له شاشتُها، وما عداها للمالك وحدَه */
    private const SYSTEM = ['quality' => 'opsAnalytics', 'execution' => 'opsAnalytics', 'security' => 'secOps'];

    /** يُنادى قبل الحفظ من أيِّ باب (الويب والـAPI والجوال والاستيراد) — ولا يمسّ من لم يغيّر المصدر، ولا سياقَ النظام */
    public static function guard(KeyResult $kr): void
    {
        $user = auth()->user();
        if (! $user || ! $kr->isDirty(self::PICKED) || self::readable($kr, $user)) return;

        $src = hub_kr_source($kr);
        $narrow = in_array($src, self::COUNTED, true) && self::barsOf($kr, $user) === [];

        throw ValidationException::withMessages([$src === 'kpi' ? 'kpiId' : 'srcModule' => $narrow
            ? 'القياس الآلي يجمع سجلات ' . (self::companyOf($kr) === null ? 'المنشأة' : 'الشركة') . ' كلها، وأنت ترى بعضها، '
                . 'وقيمته تُعرض لكل من يرى النتيجة. اختر المصدر «يدوي»، أو اطلب ربطها ممن يراها كلها'
            : 'مصدر القياس يقرأ وحدةً أو حقلاً أو سجلاً ليس في صلاحيتك، وقيمته تُعرض لكل من يرى النتيجة. اختر مصدراً تراه']);
    }

    /** ونقلُ الهدفِ إلى شركةٍ أخرى ينقل معه نتائجَه التي لا شركةَ لها — فهو اختيارٌ لما تقيسه كذلك */
    public static function guardObjective(Objective $o): void
    {
        $user = auth()->user();
        if (! $user || ! $o->exists || ! $o->isDirty('company_id')) return;

        foreach (KeyResult::where('objective_id', $o->id)->whereNull('company_id')->orderBy('id')->get() as $kr) {
            if (self::readable($kr->setRelation('objective', $o), $user)) continue;

            throw ValidationException::withMessages(['companyId' => 'تحت هذا الهدف نتيجة تُقاس آلياً على شركته من مصدر لا تراه، '
                . 'فتغيير الشركة يغيّر ما تعلنه: «' . $kr->title . '». اطلب التغيير ممن يرى المصدر']);
        }
    }

    public static function readable(KeyResult $kr, $user): bool
    {
        if (hub_is_owner($user)) return true;
        $src = hub_kr_source($kr);

        return match (true) {
            in_array($src, self::COUNTED, true) => self::seesRange($kr, $user) && self::barsOf($kr, $user) === [],
            $src === 'metric' => self::seesSeries($kr, $user),
            default => true,
        };
    }

    /**
     * **الشركةُ التي تُقاس عليها النتيجة**: شركتُها، وإلّا فشركةُ هدفِها — نتيجةٌ تحت هدفِ شركةٍ بلا
     * شركةٍ مكتوبةٍ كانت تجمع الشركاتِ كلَّها وتُعرض للمعزول على واحدة. و`null` المنشأةُ كلُّها.
     */
    public static function companyOf(KeyResult $kr): ?string
    {
        if (filled($kr->company_id)) return (string) $kr->company_id;
        if (blank($kr->objective_id)) return null;

        $o = $kr->relationLoaded('objective') ? $kr->getRelation('objective') : null;
        $of = $o instanceof Objective && (string) $o->getKey() === (string) $kr->objective_id ? $o->company_id
            : Objective::withTrashed()->whereKey((string) $kr->objective_id)->value('company_id');

        return filled($of) ? (string) $of : null;
    }

    /** أتعذّر قياسُها لأنّ مبالغَها بأكثرَ من عملة؟ */
    public static function mixed(KeyResult $kr): bool
    {
        if (! in_array(hub_kr_source($kr), ['kpi', 'sum', 'avg'], true)) return false;

        return KpiMath::value(self::formula($kr), null, self::companyOf($kr))['why'] === KpiMath::MIXED;
    }

    /** مقياسُ النتيجة بشكلِ مقياسِ المؤشّر */
    public static function metric(KeyResult $kr): array
    {
        return ['agg' => hub_kr_source($kr), 'module' => $kr->src_module, 'col' => $kr->src_col, 'st' => $kr->src_status];
    }

    /** معادلةُ ما تقيسه: معادلةُ المؤشّر المربوط، أو مقياسُها وحدَه */
    private static function formula(KeyResult $kr): array
    {
        return hub_kr_source($kr) === 'kpi'
            ? (array) (KpiDef::query()->whereKey((string) $kr->kpi_id)->first()->formula ?? [])
            : ['a' => self::metric($kr)];
    }

    private static function barsOf(KeyResult $kr, $user): array
    {
        return KpiMath::bars(self::formula($kr), $user);
    }

    /** المجدولُ يقيس شركةَ النتيجة كلَّها (أو المنشأةَ بلا شركة) — فلا يختار مقياساً من لا يرى ذلك المدى كلَّه */
    private static function seesRange(KeyResult $kr, $user): bool
    {
        if (hub_scoped($user) || hub_client_ids($user) !== null) return false;
        $cids = hub_company_ids($user);

        return $cids === null || in_array((string) self::companyOf($kr), $cids, true);
    }

    /** أتقيس بهذا المؤشّر نتيجةٌ مداها أوسعُ ممّا يراه؟ — فتبديلُ معادلته يختار لها ما لا يرى */
    public static function wider(KpiDef $k, $user): bool
    {
        if (hub_is_owner($user)) return false;
        $reads = KeyResult::where('kpi_id', $k->id)
            ->where(fn ($q) => $q->whereNull('source')->orWhereIn('source', ['', 'kpi']))->orderBy('id')->get()->load('objective:id,company_id');
        foreach ($reads as $kr) if (! self::seesRange($kr, $user)) return true;

        return ! KpiCentre::seesOrg($user) && KeyResult::query()->where('source', 'metric')
            ->where('src_module', KpiCentre::MODULE)->where('src_record', $k->id)->exists();
    }

    /**
     * **نتائجُ آليّةٌ لا يرى كاتبُها ما تقيسه** — رُبطت قبل هذا الحارس، أو نقص حقُّ كاتبها بعدها. لا تُوقَف
     * (قد يكون المالكُ أرادها، وموظّفٌ يغادر لا يُجمّد هدفَ منشأته) بل تُعرض عليه في مركز الأمن.
     *
     * @return \Illuminate\Support\Collection<int, KeyResult>
     */
    public static function unseenByAuthor(): \Illuminate\Support\Collection
    {
        $rows = KeyResult::whereNotNull('created_by')
            ->where(fn ($q) => $q->whereIn('source', [...self::COUNTED, 'metric'])
                ->orWhere(fn ($w) => $w->where(fn ($s) => $s->whereNull('source')->orWhere('source', ''))->whereNotNull('kpi_id')))
            ->orderBy('id')->limit(500)->get()->load('objective:id,company_id');
        if ($rows->isEmpty()) return $rows;
        $authors = User::whereKey($rows->pluck('created_by')->unique()->all())->orderBy('id')->get()->load('role')->keyBy('id');

        return $rows->filter(fn (KeyResult $kr) => ($u = $authors[$kr->created_by] ?? null) !== null && ! self::readable($kr, $u))->values();
    }

    /** السلسلةُ الزمنيةُ لمن تُعرض له: سلاسلُ النظام بحارس شاشتها، والمؤشّرُ لمن يراه على المنشأة، وما عداهما بسجلِّه */
    private static function seesSeries(KeyResult $kr, $user): bool
    {
        [$module, $record] = [(string) $kr->src_module, (string) $kr->src_record];
        if ($group = self::SYSTEM[$module] ?? null) {
            return hub_monitor_group($group, $user) && ($group === 'secOps' || KpiCentre::seesOrg($user));
        }
        if ($module === KpiCentre::MODULE) {
            $k = KpiDef::query()->whereKey($record)->first();

            return $k !== null && KpiCentre::seesWhole($k, $user);
        }
        if (! self::seesMetric($module, (string) $kr->src_metric, $user)) return false;
        $def = hub_mod($module);
        if (! $def || ! hub_can($user, $module, 'v')) return false;

        return hub_scope(DB::table($def['table'])->whereNull('deleted_at'), $module, $user)->where('id', $record)->exists();
    }

    /**
     * أيقرأ هذا المقياسَ من سجلٍّ يراه؟ هامشُ المشروع (`pl_margin`) من دفاتر المالية وحقولِ تكلفته،
     * فلا يكفيه أن يرى المشروع — والقاعدةُ هي قاعدةُ شاشةِ التكاليف (`hub_can_project_finance`).
     * والمقياسُ المنسوخُ من حقلٍ في السجلّ (`Metrics::MEASURED`) محجوبٌ عمّن حُجب عنه الحقل.
     */
    public static function seesMetric(string $module, string $metric, $user): bool
    {
        $col = \App\Support\Ops\Metrics::MEASURED[$module][$metric] ?? null;
        if ($col !== null && in_array($col, FieldMask::columns($module, $user), true)) return false;

        return $module !== 'projects' || $metric !== 'pl_margin'
            || (hub_can($user, 'fin', 'v') && hub_can_project_finance($user) && ProjectEconomics::sees($user)['profit']);
    }
}
