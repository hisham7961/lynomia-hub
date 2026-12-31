<?php

namespace App\Support\Insights;

use App\Models\Document;
use App\Support\Documents\DocumentPolicy;
use App\Support\Finance\Currency;
use App\Support\Platform\Modules\ModuleGate;
use App\Support\Platform\Modules\ModuleTenancy;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;

/**
 * **حسابُ المؤشّرِ — قيمتُه، أو لِمَ لا قيمةَ له.** (`hub_kpi_metric` و`hub_kpi_value` غلافاه.)
 *
 * ثلاثُ أكاذيبَ كان يقولها `SUM()` العاري: ألفُ دينارٍ وألفُ دولارٍ «ألفان»؛ وعمودٌ لم يُملأ
 * في صفٍّ واحدٍ «صفر» كأنّ أحداً قاسه؛ و١٢٫٣٤٥ ديناراً «١٢٫٣٥». فالآن:
 *
 *  · **مالٌ بأكثرَ من عملة ⇒ لا قيمة**، وسببُه يُقال حيث يظهر المؤشّر.
 *  · **صفوفٌ موجودةٌ وحقلُها فارغٌ كلُّها ⇒ لا قيمة** — ولا صفوفَ أصلاً ⇒ صفرٌ كما كان. إلّا حقلاً
 *    يعلن السجلُّ أنّ فراغَه صفر: «المدفوع» فارغٌ حتى أوّلِ دفعة، فنسبةُ التحصيل صفرٌ لا «لا تُحسب».
 *  · **والمالُ بثلاثِ خانات** — الدينارُ ألفُ فلس.
 *  · **وحقلٌ محجوبٌ عن القارئ لا يُحسب له** — المجموعُ والمتوسّطُ يقولان ما حُجب.
 *
 * والاستعلامُ واحدٌ لكلِّ مقياسٍ كما كان: التجميعُ بالعملةِ في SQL، لا صفٌّ صفّ.
 */
final class KpiMath
{
    public const MIXED = 'مبالغ بأكثر من عملة';

    public const BLANK = 'الحقل فارغ في كل السجلات';

    public const HIDDEN = 'حقل محجوب عن دورك';

    /**
     * **ما يمنع هذا القارئَ من قراءة المعادلة** — لكلِّ مقياسٍ فيها، وفارغةٌ حين يقرؤها كلَّها.
     *
     * وحدةٌ لا يراها `''`، وحقلٌ محجوبٌ عن دوره `HIDDEN`: حقلُ المجموعِ والمتوسّط، وحقلُ الحالة حين
     * يُرشَّح به (عددُ «المدفوع» يقول حالةً حُجبت). ومتوسّطُ راتبٍ هو الراتبُ حين يكون الموظفُ واحداً.
     *
     * @return array<int, string>
     */
    public static function bars(array $formula, $user): array
    {
        if (! $user) return [];                      // سياقُ النظام: لقطةُ المنشأة والمجدول
        $metrics = [$formula['a'] ?? null, ($formula['combine'] ?? 'none') === 'none' ? null : ($formula['b'] ?? null)];

        return array_values(array_filter(
            array_map(fn ($m) => is_array($m) ? self::bar($m, $user) : null, $metrics), fn ($why) => $why !== null));
    }

    private static function bar(array $m, $user): ?string
    {
        $mk = hub_str($m['module'] ?? '');
        if (! hub_can($user, $mk, 'v')) return '';
        if (FigureKpi::is($m)) return FigureKpi::bar($m, $user);

        $keys = [];
        if (in_array(hub_str($m['agg'] ?? ''), ['sum', 'avg'], true)) $keys[] = hub_str($m['col'] ?? '');
        if (trim(hub_str($m['st'] ?? '')) !== '') $keys[] = hub_str(hub_mod($mk)['status'] ?? '');
        foreach (array_filter($keys) as $key) {
            if (hub_field_mode($user, $mk, $key) === 'hide') return self::HIDDEN;
        }

        return null;
    }

    /**
     * مقياسٌ واحدٌ بأمان: count/sum/avg فوق جدول وحدةٍ مسجّلة مع فلترِ حالةٍ اختياريّ —
     * كلُّ المدخلات محقّقةٌ ضدّ سجلِّ الوحدة، لا نصَّ حرّاً يُقيَّم. و`$company` تحصره في سجلّاتِ شركةٍ
     * كما يراها معزولٌ عليها (نتيجةٌ رئيسيةٌ لشركة) — فوق نطاقِ القارئ لا بدله.
     *
     * @return array{value: ?float, why: ?string, cur: ?string}  `cur` عملةُ المال، و`null` لغيره
     */
    public static function metric(array $m, $user = null, ?string $company = null): array
    {
        $none = ['value' => null, 'why' => null, 'cur' => null];
        $mk = hub_str($m['module'] ?? '');
        $def = hub_mod($mk);
        if (! $def) return $none;
        // احترام الصلاحية — على الوحدة وعلى الحقل
        if ($user && ($bar = self::bar($m, $user)) !== null) return ['why' => $bar ?: null] + $none;
        if (FigureKpi::is($m)) return FigureKpi::metric($m, $company);

        $aggIn = hub_str($m['agg'] ?? '');
        $agg = in_array($aggIn, ['count', 'sum', 'avg'], true) ? $aggIn : 'count';
        $q = DB::table($def['table'])->whereNull('deleted_at');
        if ($user) $q = hub_scope($q, $mk, $user);
        else {
            // رقمٌ يُحفظ للجميع: لا يعدّ شركةً أُطفئت قدرتُها، ولا يقول بالطرح إن هنا ورقةً سرية
            $q = ModuleGate::enabled($q, $mk);
            if ($mk === Document::MODULE) $q = DocumentPolicy::outward($q, 'documents');
        }
        if ($company !== null) $q = ModuleTenancy::within($q, $mk, [$company]);

        // فلتر الحالة: عمود الحالة **الفيزيائي** لا مفتاحه — في وحدة الوثائق
        // المفتاح docStatus والعمود doc_status، فالفحص بالمفتاح كان يُسقط الفلتر بصمت
        if (($st = trim(hub_str($m['st'] ?? ''))) !== '' && ($skey = $def['status'] ?? null)) {
            $sfield = collect($def['fields'])->firstWhere('key', $skey);
            $scol = $sfield['col'] ?? $skey;
            if (SchemaCache::hasColumn($def['table'], $scol)) $q->where($scol, $st);
        }

        if ($agg === 'count') return ['value' => (float) $q->count()] + $none;
        // موازنةُ مؤشّرٍ (مبيعاتٌ مثلاً) لا تُجمع على سقوف الإنفاق. والعمودُ قد لا يكون وصل بعد: كودٌ جديدٌ قبل هجرته
        if ($mk === 'budgets' && SchemaCache::hasColumn('budgets', 'basis')) $q->whereNull('basis');

        // sum/avg يتطلبان عموداً رقمياً من حقول الوحدة
        $f = collect($def['fields'])->firstWhere('key', hub_str($m['col'] ?? ''));
        if (! $f || ! in_array($f['type'], ['num', 'big'], true)) return $none;

        $money = (bool) ($f['money'] ?? false);
        $byCur = $money && SchemaCache::hasColumn($def['table'], 'currency');
        $c = $q->getGrammar()->wrap($f['col']);
        $q->select(DB::raw("COUNT(*) as n, COUNT({$c}) as filled, SUM({$c}) as s, MIN({$c}) as lo, MAX({$c}) as hi"));
        if ($byCur) $q->addSelect('currency')->groupBy('currency');

        $n = $filled = 0;
        $sum = 0.0;
        $curs = [];
        foreach ($q->get() as $r) {
            $n += (int) $r->n;
            $filled += (int) $r->filled;
            $sum += (float) $r->s;
            // مجموعةٌ كلُّها فارغةٌ أو صفرٌ لا مالَ فيها — فلا تُخالِط غيرَها
            if ((float) $r->lo != 0.0 || (float) $r->hi != 0.0) $curs[Currency::canon($r->currency ?? null)] = true;
        }

        if (count($curs) > 1) return ['why' => self::MIXED] + $none;
        // حقلٌ فراغُه صفرٌ معلَنٌ في السجلّ (`'empty' => 0`: المدفوعُ لا يكتبه إلّا إجراءُ الدفعة) تُعَدّ صفوفُه كلُّها
        if (array_key_exists('empty', $f)) $filled = $n;
        if ($n > 0 && $filled === 0) return ['why' => self::BLANK] + $none;
        // متوسط بلا صفوف = لا بيانات (null)، لا صفر مضلِّل
        if ($agg === 'avg' && $filled === 0) return $none;

        return ['value' => $agg === 'avg' ? round($sum / $filled, 4) : ($money ? round($sum, 3) : $sum),
                'why' => null, 'cur' => $money ? (string) (array_key_first($curs) ?? '') : null];
    }

    /**
     * مؤشّرٌ مركّبٌ من معادلته المُهيكَلة. و`cur` عملةُ الناتجِ حين يكون مبلغاً (`isMoney`)، و`null` لغيره.
     *
     * @return array{value: ?float, why: ?string, cur: ?string}
     */
    public static function value(array $formula, $user = null, ?string $company = null): array
    {
        $no = fn (?string $why) => ['value' => null, 'why' => $why, 'cur' => null];
        $a = isset($formula['a']) && is_array($formula['a']) ? self::metric($formula['a'], $user, $company) : null;
        if (($a['value'] ?? null) === null) return $no($a['why'] ?? null);

        $money = self::isMoney($formula);
        $places = $money ? 3 : 2;
        $combine = $formula['combine'] ?? 'none';
        if ($combine === 'none') return ['value' => round($a['value'], $places), 'why' => null, 'cur' => $money ? $a['cur'] : null];

        // المقياس الثاني تعذّر (عمود غير رقمي مثلاً): لا نُظهر المقياس الأول
        // خام تحت وحدة العملية — «—» أصدق من رقمٍ ليس ما وعدت به المعادلة
        $b = isset($formula['b']) && is_array($formula['b']) ? self::metric($formula['b'], $user, $company) : null;
        if (($b['value'] ?? null) === null) return $no($b['why'] ?? null);

        // ومقياسان كلٌّ بعملةٍ واحدةٍ والعملتان مختلفتان: مخلوطٌ كذلك — طرحاً وجمعاً ونسبة
        if (($a['cur'] ?? '') !== '' && ($b['cur'] ?? '') !== '' && $a['cur'] !== $b['cur']) return $no(self::MIXED);

        [$x, $y] = [$a['value'], $b['value']];

        return ['why' => null, 'cur' => $money ? ($a['cur'] ?: $b['cur']) : null, 'value' => match ($combine) {
            'ratio_pct' => $y != 0.0 ? round($x / $y * 100, 1) : null,
            'ratio'     => $y != 0.0 ? round($x / $y, $places) : null,
            'diff'      => round($x - $y, $places),
            'sum'       => round($x + $y, $places),
            default     => round($x, $places),
        }];
    }

    /**
     * **الوحدةُ التي يُقرأ بها الرقم**: وحدةُ المؤشّر نصٌّ كتبه إنسان، والمبالغُ قد تكون كلُّها بعملةٍ أخرى —
     * ألفُ دولارٍ كانت تُطبع «١٬٠٠٠ د.ك». فعملةٌ كُتبت غيرَ عملةِ المال تُبدَّل بها، وغيرُ العملةِ تُذكر معه.
     */
    public static function unit(?string $unit, ?string $cur): ?string
    {
        $u = trim((string) $unit);
        if (($cur ?? '') === '' || Currency::canon($u) === $cur || str_contains($u, (string) $cur)) return $unit;
        if ($u === '' || Currency::known($u)) return $cur;

        return $cur === Currency::canon(null) ? $unit : $u . ' (' . $cur . ')';
    }

    /** أهي المعادلةُ نفسُها؟ — الخانةُ الفارغةُ والغائبةُ سواء، وترتيبُ المفاتيح لا يُنظَر، ولا المقياسُ الثاني حين لا يُجمَع به */
    public static function same(array $x, array $y): bool
    {
        $flat = function (array $f): array {
            $op = hub_str($f['combine'] ?? 'none', 'none');
            $out = [$op];
            foreach ($op === 'none' ? ['a'] : ['a', 'b'] as $side) {
                foreach (['agg' => 'count', 'module' => '', 'col' => '', 'st' => '', 'company' => '', 'span' => ''] as $key => $empty) {
                    $v = trim(hub_str($f[$side][$key] ?? ''));
                    $out[] = $v === '' ? $empty : $v;
                }
            }

            return $out;
        };

        return $flat($x) === $flat($y);
    }

    /**
     * **العملةُ الوحيدةُ التي كُتبت بها مبالغُ هذه المعادلة قطّ** (والمحذوفُ منها)، و`null` إن تعدّدت: بها تُقرأ لقطةٌ
     * قديمةٌ لم تُحفظ عملتُها. و`''` حين لا مبلغَ فيها أصلاً.
     */
    public static function onlyCurrency(array $formula): ?string
    {
        $seen = [];
        foreach (($formula['combine'] ?? 'none') === 'none' ? ['a'] : ['a', 'b'] as $side) {
            $m = (array) ($formula[$side] ?? []);
            $def = hub_mod(hub_str($m['module'] ?? ''));
            $f = collect($def['fields'] ?? [])->firstWhere('key', hub_str($m['col'] ?? ''));
            if (! $def || ! ($f['money'] ?? false)) continue;
            $curs = SchemaCache::hasColumn($def['table'], 'currency')
                ? DB::table($def['table'])->where($f['col'], '!=', 0)->distinct()->pluck('currency')->all() : [null];
            foreach ($curs as $c) $seen[Currency::canon($c)] = true;
        }

        return count($seen) > 1 ? null : (string) array_key_first($seen);
    }

    /** أناتجُ هذه المعادلةِ **مبلغ**؟ — مالٌ وحدَه أو يُجمَع ويُطرَح أو يُقسَم على عدد، لا نسبةٌ بين مالَين */
    public static function isMoney(array $formula): bool
    {
        $is = function ($m): bool {
            if (FigureKpi::is($m)) return true;
            if (! is_array($m) || ! in_array(hub_str($m['agg'] ?? ''), ['sum', 'avg'], true)) return false;
            $def = hub_mod(hub_str($m['module'] ?? ''));

            return $def && (bool) (collect($def['fields'])->firstWhere('key', hub_str($m['col'] ?? ''))['money'] ?? false);
        };

        return $is($formula['a'] ?? null) && match ($formula['combine'] ?? 'none') {
            'ratio_pct' => false,
            'ratio' => ! $is($formula['b'] ?? null),
            default => true,
        };
    }
}
