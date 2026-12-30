<?php

namespace App\Support\Finance;

use Illuminate\Support\Facades\DB;

/**
 * **المصروفُ الفعليُّ مقابل ميزانية — بعملةِ الميزانية وحدَها.** (`hub_budget_actual` غلافُه.)
 *
 * كان يجمع `total` بلا نظرٍ في العملة: ألفُ دولارٍ وخمسُمئةِ دينارٍ «١٥٠٠ د.ك»، وينطلق تنبيهُ
 * الحدّ على رقمٍ لا عملةَ له. فالآن يُجمَع ما هو بعملةِ الميزانية، وما بغيرها **يُحوَّل بسعرِ شهره**
 * حين يكون له سعرٌ مسجَّل، ويُعاد **منفصلاً** حين لا يكون: خارج الحساب ويُقال إنّه خارجه.
 *
 * **ولِمَ لا يُشترَط سعرٌ للكلّ كما في الربح؟** الربحُ فرقُ طرفين فنصفُ تحويلٍ يقلب معناه، وهذا
 * مجموعٌ لا ينقص بزيادةِ صرف: خمسةُ يوروهاتٍ بلا سعرٍ كانت تُخرج من الحساب ألفَي دولارٍ لها سعر،
 * فينزل الفعليُّ من ٨٥٪ إلى ١٠٪ ويسكت التنبيه. فـ`spent` حدٌّ أدنى معلَن، و`other` ما لا يُعرف كم هو.
 */
final class BudgetActual
{
    /**
     * @param  object  $b  صفُّ الميزانية (نموذجٌ أو صفُّ `DB`)
     * @return array{spent: float, amount: float, remain: float, pct: ?int, currency: string,
     *               converted: bool, in: array<string, float>, other: array<string, float>}
     *               `in`: ما بعملةٍ أخرى وحُوِّل فدخل `spent` · `other`: ما لا سعرَ له فبقي خارجه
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
        $other = $in = [];
        $conv = 0.0;
        $can = Currency::enabled();
        foreach ($rows as $r) {
            $t = (float) $r->t;
            $cur = Currency::canon($r->currency);
            if ($cur === $own) { $spent += $t; continue; }
            if ($t == 0.0) continue;                       // صفرٌ بعملةٍ أخرى لا يُخالط
            $c = $can ? Currency::convert($t, $cur, $own, hub_ym_date($r->ym)) : null;
            // بلا سعرٍ ⇒ خارج الحساب ويُقال، ولا يُخرِج معه ما له سعر
            if ($c === null) { $other[$cur] = round(($other[$cur] ?? 0.0) + $t, 3); continue; }
            $in[$cur] = round(($in[$cur] ?? 0.0) + $t, 3);
            $conv += $c;
        }
        ksort($other);
        ksort($in);
        $spent = round($spent + $conv, 3);
        $amount = (float) ($b->amount ?? 0);

        return [
            'spent'  => $spent,
            'amount' => $amount,
            'remain' => round($amount - $spent, 3),
            'pct'    => $amount > 0 ? (int) round($spent / $amount * 100) : null,
            'currency' => $own,
            'converted' => $in !== [],
            'in'     => $in,
            'other'  => $other,
        ];
    }

    /** ما يُقال عن العملات الأخرى — نصٌّ واحدٌ للبطاقة وللوجه وللتنبيه، وفارغٌ حين لا شيءَ يُقال */
    public static function note(array $ba): string
    {
        $list = fn (array $x) => implode(' و', array_map(fn ($cur, $v) => Currency::text((float) $v, (string) $cur), array_keys($x), $x));

        return implode(' · ', array_filter([
            $ba['in'] ? 'منه ' . $list($ba['in']) . ' محوَّلٌ إلى ' . $ba['currency'] . ' بأسعار الصرف المسجَّلة' : '',
            $ba['other'] ? 'خارج الحساب ' . $list($ba['other']) . ': عملةٌ غيرُ عملة الميزانية بلا سعر صرف' : '']));
    }
}
