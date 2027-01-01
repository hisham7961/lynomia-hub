<?php

namespace App\Support\Mobile;

use App\Support\Insights\Planning\SaidThen;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\CashAhead;
use App\Support\Metrics\Planning\Levers;

/** وصفاتُ OpenAPI لمسارات `ops/outlook*` — تُضمّ عبر `MobileOperationsSpec`. ما حصل في حقول `actual` و`opening`، وما نتوقعه في `expected` ومداه `low` و`high`: لا يُجمعان */
final class MobileOutlookSpec
{
    /** @return array<string, mixed> */
    public static function schemas(): array
    {
        [$s, $sN, $i, $b, $obj, $arr, $or] = self::shapes();
        $end = $obj(['expected' => $sN, 'low' => $sN, 'high' => $sN, 'actual' => $sN, 'tries' => $i, 'difference' => $sN,
            'reach' => ['type' => 'string', 'nullable' => true, 'enum' => ['yes', 'no', 'maybe', 'likely', 'unlikely', 'done', 'missed'], 'description' => 'حكمُ الوصول إلى الموازنة من المدى. و`likely` و`unlikely` بلا مدىً يُقاس. وللمصروف `yes` = نبقى ضمنها']]);
        $when = $obj(['day' => $s, 'week' => $i]);
        $line = $obj(['end' => $s, 'lowest' => $obj(['day' => $s, 'amount' => $s]), 'short' => $sN + ['description' => 'ما ينقص عن الحدّ عند أدنى نقطة'], 'below' => $or($when), 'below_even_at_best' => $b, 'may_below' => $or($when)]);

        return [
            'OpsOutlookReach' => $obj(['state' => $s, 'reason' => $sN, 'basis' => $s, 'label' => $s, 'definition' => $s, 'company_id' => $s, 'currency' => $sN, 'year' => $s, 'as_of' => $sN, 'complete_through' => $sN, 'notes' => $arr($s),
                'budget' => $b, 'budget_reason' => $sN, 'budget_id' => $sN, 'closed' => $sN + ['description' => 'أُغلقت هذه الموازنة: من أغلقها ومتى، وهل زاد المصروفُ عليها. يُعرض تحت الجواب'], 'plan' => $sN,
                'so_far' => $or($obj(['from' => $s, 'to' => $s, 'actual' => $s, 'plan' => $s, 'difference' => $s, 'pct' => $sN, 'standing' => ['type' => 'string', 'enum' => ['on', 'better', 'worse']]])),
                'left' => $or($obj(['amount' => $s, 'months' => $i + ['description' => 'شهورٌ لم تكتمل، والجاري منها'], 'days' => $i + ['description' => 'أيّامُ السنة الباقية'], 'monthly' => $sN + ['description' => 'المعدّلُ اللازمُ في الشهر، وبعضُ الشهر الجاري بعضُه'], 'done' => $s])), 'year_end' => $or($end), 'year_reason' => $sN, 'trial' => $or($end),
                'parts' => $or($obj(['quantity' => $s, 'rest' => $s + ['description' => 'ما ليس من الكميّة'], 'price' => $sN + ['description' => '`rest` كلُّه من متوسط السعر. وnull: بيع معه ما لا قطعَ له، فلا يُفصل عنه'], 'other' => $s + ['description' => 'إيرادٌ بلا قطع: توصيلٌ وخدمات'], 'units' => $s, 'planned_units' => $s])), 'parts_reason' => $sN,
                'forecast' => $or($obj(['state' => $s, 'reason' => $sN, 'method' => $sN, 'method_label' => $sN, 'method_text' => $sN, 'basis' => $sN + ['description' => 'يُكتب بجانب كلِّ رقمٍ متوقَّع'],
                    'error' => $or($obj(['ours' => $sN, 'last_year' => $sN, 'tries' => $i, 'better' => $b])),
                    'turn' => $or($obj(['months' => $i, 'off' => $s])) + ['description' => 'خالف آخرُ شهرٍ أو آخرُ ثلاثةٍ التوقعَ أكثرَ ممّا اعتيد، فمُدّ المدى'], 'lean' => $or($obj(['months' => $i, 'more' => $b])) + ['description' => 'أشهرٌ متتابعةٌ زاد فيها الواقعُ على التوقع كلَّ مرّة، أو نقص'], 'tried' => $arr($obj(['month' => $s, 'said' => $s, 'was' => $s]))])),
                'months' => $arr($obj(['month' => $s, 'state' => ['type' => 'string', 'enum' => ['over', 'current', 'ahead'], 'description' => '`current` بدأ ولم يكتمل، و`actual` فيه null إن لم يُعرف'], 'plan' => $sN, 'version' => $i + ['nullable' => true], 'actual' => $sN, 'difference' => $sN, 'expected' => $sN, 'low' => $sN, 'high' => $sN,
                    'total' => $obj(['plan' => $sN, 'actual' => $sN, 'expected' => $sN, 'low' => $sN, 'high' => $sN])]))]),
            'OpsOutlookCash' => $obj(['state' => $s + ['description' => '`ok`، أو `cash_hidden` = رصيدُ البنوك محجوب، أو `not_permitted` = ينقصه حقٌّ في مكوّن فلا يُعرض بعضُه، أو سببٌ آخر'], 'reason' => $sN, 'currency' => $sN, 'as_of' => $sN, 'complete_through' => $sN + ['description' => 'آخرُ ساعةٍ وصلت فيها الدفاتر'], 'opening' => $sN, 'floor' => $sN,
                'past' => $arr($obj(['day' => $s, 'amount' => $s])), 'days' => $arr($obj(['day' => $s, 'value' => $s, 'low' => $sN, 'high' => $sN])) + ['description' => '91 يوماً من الخطّ المتوقَّع، أو المسجَّل إن غاب'],
                'weeks' => $arr($obj(['week' => $i, 'from' => $s, 'to' => $s, 'recorded' => $s, 'recorded_low' => $s, 'recorded_high' => $s, 'expected' => $sN, 'low' => $sN, 'high' => $sN, 'lowest' => $s + ['description' => 'أدنى يومٍ في الأسبوع على الخطّ المتوقَّع، أو المسجَّل إن غاب. والباقي رصيدُ آخره'], 'parts' => ['type' => 'object', 'additionalProperties' => $s, 'description' => implode(' · ', array_keys(CashAhead::PARTS))]])),
                'recorded' => $or($line), 'expected' => $or($line), 'expected_reason' => $sN, 'stuck' => $or($obj(['amount' => $s, 'documents' => $i, 'measured' => $b + ['description' => 'تأخّرت أكثرَ من كلِّ ما سُدّد من قبل. و`false`: لا تكفي الفواتيرُ المسدَّدةُ لمعرفة عادة السداد']])), 'gaps' => $arr($s), 'notes' => $arr($s),
                'items' => $arr($obj(['kind' => $s, 'name' => $s, 'on' => $s + ['description' => 'موعدُه المكتوب'], 'day' => $s + ['description' => 'اليومُ الذي حُسب فيه: أوّلُ يومٍ إن مضى موعدُه'], 'amount' => $s])),
                'same' => $arr($obj(['name' => $s, 'day' => $s, 'amount' => $s, 'document' => $s, 'document_day' => $s])) + ['description' => 'وصل إلى الدفاتر فحُسب منها وحدَها. يُعرف بالمبلغ، بضريبته أو بلا ضريبته، وقرب الموعد لا بالاسم، و`document` قيدُه'],
                'twice' => $arr($obj(['name' => $s, 'with' => $s, 'day' => $s, 'amount' => $s])) + ['description' => 'مكتوبٌ في وحدتين فحُسب مرّة'],
                'basis' => $arr($obj(['key' => $s, 'label' => $s, 'recorded' => $b, 'from' => $s]))]),
            'OpsOutlookCashTrial' => $obj(['verdict' => $s, 'days' => $arr($obj(['day' => $s, 'value' => $s, 'low' => $sN, 'high' => $sN])), 'weeks' => $arr(['type' => 'object', 'additionalProperties' => true]), 'recorded' => $or($line), 'expected' => $or($line), 'notes' => $arr($s)]),
        ];
    }

    /** @return array<string, mixed> */
    public static function opMeta(): array
    {
        [$s, $sN, $i, $b, $obj, $arr, $or] = self::shapes();
        $ref = fn (string $n) => ['$ref' => '#/components/schemas/' . $n];
        $orRef = fn (string $n) => ['allOf' => [$ref($n)], 'nullable' => true];
        $qp = fn (string $n, string $d) => ['name' => $n, 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => $d];
        $op = fn (string $sum, array $ok, array $err, array $more) => ['tag' => 'operations', 'summary' => $sum, 'errors' => $err, 'ok' => ['type' => 'object', 'properties' => ['data' => $ok, 'request_id' => $sN]]] + $more;
        $list = $arr($obj(['key' => $s, 'label' => $s]));
        $of = ['type' => 'string', 'enum' => ['cash', 'budget']];
        $levers = $obj(['sales' => $s, 'price' => $s, 'delay' => $i, 'expense' => $s, 'once' => $b]);

        return [
            'mobile.ops.outlook' => $op('إلى أين نتجه: هل نصل إلى الموازنة، ومتى يضيق النقد، وما يُفعل. وبالمقابض تجربةُ «ماذا لو»: `reach.trial` و`cash_trial` بجانب الأصل، ولا يتغيّر سجلّ. `verdict` جملةُ الجواب',
                $obj(['companies' => $list, 'company' => $s, 'bases' => $list, 'basis' => $s, 'budgets_on' => $b, 'forecast_on' => $b, 'currency_label' => $sN, 'verdict' => $s, 'cash_verdict' => $sN, 'reach' => $ref('OpsOutlookReach'), 'cash' => $orRef('OpsOutlookCash'), 'cash_trial' => $orRef('OpsOutlookCashTrial'),
                    'kept' => $arr($obj(['what' => $s + ['description' => 'الرقمُ نفسُه، أو `cash`'], 'label' => $s, 'tried' => $i, 'within' => $i + ['nullable' => true, 'description' => 'كم وقع داخل مداه. و`null` = ما قيس أقلُّ من ' . SaidThen::ENOUGH], 'mean_off' => $sN, 'said' => $s,
                        'rows' => $arr($obj(['for' => $s, 'span' => ['type' => 'string', 'enum' => ['1m', '3m', '4w', '13w']], 'span_label' => $s, 'said_on' => $s, 'currency' => $s, 'currency_label' => $s, 'expected' => $s, 'low' => $sN, 'high' => $sN, 'state' => ['type' => 'string', 'enum' => ['waiting', 'checked', 'unknown']], 'actual' => $sN, 'off_percent' => $sN, 'within' => $b + ['nullable' => true]]))])) + ['description' => 'أوّلُ ما قيل في كلِّ شهرٍ كما قيل، وما كان حين مضت أيامُه'],
                    'levers' => $levers, 'lever_words' => $arr($s), 'lever_error' => $sN + ['description' => 'مقبضٌ لا يُقبل: لم تُحسب تجربة'], 'trials' => $arr($obj(['id' => $s, 'name' => $s, 'levers' => $levers, 'says' => $arr($s)])), 'can' => $obj(['floor' => $b, 'write' => $b]),
                    'todo' => $arr(['type' => 'object', 'additionalProperties' => true, 'description' => '`key`: short · stuck · no_floor · gaps · pace (كحقول `reach.left`) · no_budget، ومعه أرقامُه']), 'followup' => $obj(['cash' => $orRef('OpsCaseFollowUp'), 'budget' => $orRef('OpsCaseFollowUp')])]), ['403', '404'],
                ['params' => [$qp('company', 'معرّفُ الشركة'), $qp('basis', implode(' · ', array_keys(Basis::ALL))), $qp('sales', 'نسبةُ الكميّة، من -' . Levers::MAX_PERCENT . ' إلى ' . Levers::MAX_PERCENT), $qp('price', 'نسبةُ السعر'), $qp('delay', 'أيّامُ تأخّر التحصيل، من 0 إلى ' . Levers::MAX_DELAY), $qp('expense', 'مصروفٌ جديدٌ كلَّ شهر'), $qp('once', '1 = مرّةً واحدة')]]),
            'mobile.ops.outlook.followup' => $op('مهمّةٌ واحدةٌ لنقدٍ يضيق أو موازنةٍ تُتجاوز، بقرار إنسان — والإعادةُ تعيد المهمّةَ نفسَها', ['allOf' => [$obj(['created' => $b]), $ref('OpsCaseFollowUp')]], ['403', '404', '422'],
                ['bodyRequired' => true, 'body' => $obj(['of' => $of, 'company' => $s, 'title' => $sN, 'assignee_id' => $sN, 'due' => $sN]) + ['required' => ['of', 'company']]]),
            'mobile.ops.outlook.followup_reject' => $op('رفضُ الاقتراح بسببه — ولا يعود للحالة نفسِها', $obj(['rejected' => $b]), ['403', '404', '422'], ['bodyRequired' => true, 'body' => $obj(['of' => $of, 'company' => $s, 'reason' => $s]) + ['required' => ['of', 'company', 'reason']]]),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: \Closure, 5: \Closure, 6: \Closure} */
    private static function shapes(): array
    {
        return [['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'integer'], ['type' => 'boolean'], fn (array $p) => ['type' => 'object', 'properties' => $p], fn (array $x) => ['type' => 'array', 'items' => $x], fn (array $x) => $x + ['nullable' => true]];
    }
}
