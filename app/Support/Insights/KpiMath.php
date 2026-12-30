<?php

namespace App\Support\Insights;

use App\Support\Finance\Currency;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;

/**
 * **حسابُ المؤشّرِ — قيمتُه، أو لِمَ لا قيمةَ له.** (`hub_kpi_metric` و`hub_kpi_value` غلافاه.)
 *
 * ثلاثُ أكاذيبَ كان يقولها `SUM()` العاري: ألفُ دينارٍ وألفُ دولارٍ «ألفان»؛ وعمودٌ لم يُملأ
 * في صفٍّ واحدٍ «صفر» كأنّ أحداً قاسه؛ و١٢٫٣٤٥ ديناراً «١٢٫٣٥». فالآن:
 *
 *  · **مالٌ بأكثرَ من عملة ⇒ لا قيمة**، وسببُه يُقال حيث يظهر المؤشّر.
 *  · **صفوفٌ موجودةٌ وحقلُها فارغٌ كلُّها ⇒ لا قيمة** — ولا صفوفَ أصلاً ⇒ صفرٌ كما كان.
 *  · **والمالُ بثلاثِ خانات** — الدينارُ ألفُ فلس.
 *
 * والاستعلامُ واحدٌ لكلِّ مقياسٍ كما كان: التجميعُ بالعملةِ في SQL، لا صفٌّ صفّ.
 */
final class KpiMath
{
    public const MIXED = 'مبالغ بأكثر من عملة';

    public const BLANK = 'الحقل فارغ في كل السجلات';

    /**
     * مقياسٌ واحدٌ بأمان: count/sum/avg فوق جدول وحدةٍ مسجّلة مع فلترِ حالةٍ اختياريّ —
     * كلُّ المدخلات محقّقةٌ ضدّ سجلِّ الوحدة، لا نصَّ حرّاً يُقيَّم.
     *
     * @return array{value: ?float, why: ?string, cur: ?string}  `cur` عملةُ المال، و`null` لغيره
     */
    public static function metric(array $m, $user = null): array
    {
        $none = ['value' => null, 'why' => null, 'cur' => null];
        $mk = hub_str($m['module'] ?? '');
        $def = hub_mod($mk);
        if (! $def) return $none;
        if ($user && ! hub_can($user, $mk, 'v')) return $none;   // احترام الصلاحية

        $aggIn = hub_str($m['agg'] ?? '');
        $agg = in_array($aggIn, ['count', 'sum', 'avg'], true) ? $aggIn : 'count';
        $q = DB::table($def['table'])->whereNull('deleted_at');
        if ($user) $q = hub_scope($q, $mk, $user);

        // فلتر الحالة: عمود الحالة **الفيزيائي** لا مفتاحه — في وحدة الوثائق
        // المفتاح docStatus والعمود doc_status، فالفحص بالمفتاح كان يُسقط الفلتر بصمت
        if (($st = trim(hub_str($m['st'] ?? ''))) !== '' && ($skey = $def['status'] ?? null)) {
            $sfield = collect($def['fields'])->firstWhere('key', $skey);
            $scol = $sfield['col'] ?? $skey;
            if (SchemaCache::hasColumn($def['table'], $scol)) $q->where($scol, $st);
        }

        if ($agg === 'count') return ['value' => (float) $q->count()] + $none;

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
        if ($n > 0 && $filled === 0) return ['why' => self::BLANK] + $none;
        // متوسط بلا صفوف = لا بيانات (null)، لا صفر مضلِّل
        if ($agg === 'avg' && $filled === 0) return $none;

        return ['value' => $agg === 'avg' ? round($sum / $filled, 4) : ($money ? round($sum, 3) : $sum),
                'why' => null, 'cur' => $money ? (string) (array_key_first($curs) ?? '') : null];
    }

    /**
     * مؤشّرٌ مركّبٌ من معادلته المُهيكَلة.
     *
     * @return array{value: ?float, why: ?string}
     */
    public static function value(array $formula, $user = null): array
    {
        $a = isset($formula['a']) && is_array($formula['a']) ? self::metric($formula['a'], $user) : null;
        if (($a['value'] ?? null) === null) return ['value' => null, 'why' => $a['why'] ?? null];

        $places = self::isMoney($formula) ? 3 : 2;
        $combine = $formula['combine'] ?? 'none';
        if ($combine === 'none') return ['value' => round($a['value'], $places), 'why' => null];

        // المقياس الثاني تعذّر (عمود غير رقمي مثلاً): لا نُظهر المقياس الأول
        // خام تحت وحدة العملية — «—» أصدق من رقمٍ ليس ما وعدت به المعادلة
        $b = isset($formula['b']) && is_array($formula['b']) ? self::metric($formula['b'], $user) : null;
        if (($b['value'] ?? null) === null) return ['value' => null, 'why' => $b['why'] ?? null];

        // ومقياسان كلٌّ بعملةٍ واحدةٍ والعملتان مختلفتان: مخلوطٌ كذلك — طرحاً وجمعاً ونسبة
        if (($a['cur'] ?? '') !== '' && ($b['cur'] ?? '') !== '' && $a['cur'] !== $b['cur']) {
            return ['value' => null, 'why' => self::MIXED];
        }

        [$x, $y] = [$a['value'], $b['value']];

        return ['why' => null, 'value' => match ($combine) {
            'ratio_pct' => $y != 0.0 ? round($x / $y * 100, 1) : null,
            'ratio'     => $y != 0.0 ? round($x / $y, $places) : null,
            'diff'      => round($x - $y, $places),
            'sum'       => round($x + $y, $places),
            default     => round($x, $places),
        }];
    }

    /** أناتجُ هذه المعادلةِ **مبلغ**؟ — مالٌ وحدَه أو يُجمَع ويُطرَح أو يُقسَم على عدد، لا نسبةٌ بين مالَين */
    public static function isMoney(array $formula): bool
    {
        $is = function ($m): bool {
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
