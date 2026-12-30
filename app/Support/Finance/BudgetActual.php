<?php

namespace App\Support\Finance;

use Illuminate\Support\Facades\DB;

/**
 * **المصروفُ الفعليُّ مقابل ميزانية — بعملةِ الميزانية وحدَها.** (`hub_budget_actual` غلافُه.)
 *
 * كان يجمع `total` بلا نظرٍ في العملة: ألفُ دولارٍ وخمسُمئةِ دينارٍ «١٥٠٠ د.ك»، وينطلق تنبيهُ
 * الحدّ على رقمٍ لا عملةَ له. فالآن يُجمَع ما هو بعملةِ الميزانية، وما بغيرها إمّا **يُحوَّل كلُّه**
 * بأسعارِ الصرف المسجَّلة (بشرطِ `ProjectEconomics::pl` نفسِه: لكلِّ مبلغٍ سعرٌ في شهره، وإلّا
 * فلا يُحوَّل شيء) وإمّا **يُعاد منفصلاً ويُقال** — لا يُجمَع ولا يُسكَت عنه.
 */
final class BudgetActual
{
    /**
     * @param  object  $b  صفُّ الميزانية (نموذجٌ أو صفُّ `DB`)
     * @return array{spent: float, amount: float, remain: float, pct: ?int, currency: string,
     *               converted: bool, other: array<string, float>}
     *               `other`: ما بعملةٍ أخرى — خارج `spent` حين `converted=false`، وداخلَه محوَّلاً حين `true`
     */
    public static function of(object $b): array
    {
        $q = hub_fin_not_dead(DB::table('fin_documents')->whereNull('deleted_at')
            ->whereIn('kind', config('hub.fin.expense')));
        foreach (['company_id', 'project_id', 'cc_id'] as $col) {
            if (! empty($b->{$col})) $q->where($col, $b->{$col});
        }
        if (! empty($b->cat) && $b->cat !== 'الكل') $q->where('cat', $b->cat);
        if (! empty($b->date_from)) $q->whereDate('date', '>=', substr((string) $b->date_from, 0, 10));
        if (! empty($b->date_to)) $q->whereDate('date', '<=', substr((string) $b->date_to, 0, 10));

        $own = Currency::canon($b->currency ?? null);
        $ym = hub_ym_expr($q->getConnection(), 'date');
        $rows = $q->select('currency', DB::raw("{$ym} as ym"), DB::raw('COALESCE(SUM(total),0) as t'))
            ->groupBy('currency')->groupBy(DB::raw($ym))->get();

        $spent = 0.0;
        $other = [];
        $conv = 0.0;
        $can = Currency::enabled();
        foreach ($rows as $r) {
            $t = (float) $r->t;
            $cur = Currency::canon($r->currency);
            if ($cur === $own) { $spent += $t; continue; }
            if ($t == 0.0) continue;                       // صفرٌ بعملةٍ أخرى لا يُخالط
            $other[$cur] = round(($other[$cur] ?? 0.0) + $t, 3);
            $c = $can ? Currency::convert($t, $cur, $own, hub_ym_date($r->ym)) : null;
            if ($c === null) $can = false;                 // مبلغٌ بلا سعرٍ ⇒ لا يُحوَّل شيء
            else $conv += $c;
        }
        ksort($other);
        $converted = $can && $other !== [];
        $spent = round($spent + ($converted ? $conv : 0.0), 3);
        $amount = (float) ($b->amount ?? 0);

        return [
            'spent'  => $spent,
            'amount' => $amount,
            'remain' => round($amount - $spent, 3),
            'pct'    => $amount > 0 ? (int) round($spent / $amount * 100) : null,
            'currency' => $own,
            'converted' => $converted,
            'other'  => $other,
        ];
    }

    /** ما يُقال عن العملات الأخرى — نصٌّ واحدٌ للبطاقة وللوجه وللتنبيه، وفارغٌ حين لا شيءَ يُقال */
    public static function note(array $ba): string
    {
        if (empty($ba['other'])) return '';
        $list = implode(' و', array_map(fn ($cur, $v) => Currency::text((float) $v, (string) $cur),
            array_keys($ba['other']), $ba['other']));

        return $ba['converted']
            ? 'منه ' . $list . ' محوَّلٌ إلى ' . $ba['currency'] . ' بأسعار الصرف المسجَّلة'
            : 'خارج الحساب ' . $list . ': عملةٌ غيرُ عملة الميزانية بلا سعر صرف';
    }
}
