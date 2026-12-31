<?php

namespace App\Support\Mobile;

use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanDifference;
use App\Support\Insights\Strategy\PlanPage;
use App\Support\Insights\Strategy\PlanStanding;

/** وصفاتُ OpenAPI لمسارات `ops/plans*` — تُضمّ عبر `MobileOperationsSpec` (وصفٌ لا تخويل). ما لا يُعرف `null` بسببه في `why`، لا صفر */
final class MobileStrategySpec
{
    /** @return array<string, mixed> */
    public static function schemas(): array
    {
        [$s, $sN, $i, $iN, $b, $obj, $arr] = self::shapes();
        $line = ['kind' => ['type' => 'string', 'enum' => array_keys(PlanStanding::KINDS)], 'kind_label' => $s, 'key' => $s, 'name' => $s, 'state' => ['type' => 'string', 'enum' => array_keys(PlanStanding::STATES)], 'state_label' => $s, 'late' => $b,
            'why' => $sN, 'pct' => $iN, 'expected' => $iN + ['description' => 'ما كان يُنتظر حتى يومها'], 'value' => $sN, 'target' => $sN, 'unit' => $sN, 'from' => $sN, 'due' => $sN, 'as_of' => $sN,
            'source' => ['type' => 'string', 'nullable' => true, 'enum' => ['measured', 'by_hand', 'mixed'], 'description' => '`by_hand` = كتبه إنسانٌ ولم يُقس'], 'person' => $sN, 'module' => $sN, 'record_id' => $sN, 'record_name' => $sN, 'record_status' => $sN,
            'period' => $obj(['from' => $s, 'to' => $s]) + ['nullable' => true], 'notes' => $arr($s), 'said' => $sN + ['description' => 'لماذا تأخر، كما كُتب في المراجعة'],
            'parts' => $arr($obj(['id' => $s, 'name' => $sN, 'value' => $sN, 'start' => $sN, 'target' => $sN, 'unit' => $sN, 'weight' => $sN, 'pct' => $iN, 'counted' => $b, 'by_hand' => $b, 'as_of' => $sN, 'why' => $sN]))];
        $head = ['id' => $s, 'name' => $s, 'company_id' => $s, 'company' => $sN, 'state' => ['type' => 'string', 'enum' => ['draft', 'in_force', 'ended']], 'state_label' => $s, 'ended_why' => $sN + ['description' => 'لماذا أُنهيت، كما كُتب'], 'version' => $i, 'version_state' => ['type' => 'string', 'enum' => array_keys(PlanPage::VERSION)],
            'from' => $s, 'to' => $s, 'gone_pct' => $i, 'sentence' => $s, 'counts' => $arr($obj(['key' => $s, 'label' => $s, 'count' => $i])), 'as_of' => $s];

        $cover = ['version' => $i, 'state' => ['type' => 'string', 'enum' => array_keys(PlanPage::VERSION)], 'state_label' => $s, 'from' => $s, 'to' => $s, 'base_version' => $iN + ['description' => 'النسخةُ التي بُنيت عليها'], 'because' => $sN + ['description' => 'لماذا تغيّرت الخطة'],
            'decided_on' => $sN + ['description' => 'يومُ اعتمادها'], 'cancelled_why' => $sN];

        return ['OpsPlanHead' => $obj($head), 'OpsPlanLine' => $obj($line), 'OpsPlanVersion' => $obj($cover),
            'OpsPlanPoint' => $obj(['key' => $s, 'kind' => ['type' => 'string', 'enum' => array_keys(PlanDesk::PLACES)], 'place' => $s, 'place_label' => $s, 'text' => $s, 'standing' => $s + ['description' => 'بدليل · رأي · بلا دليل'], 'proven' => $b]),
            'OpsPlan' => $obj($head + ['aim' => $sN, 'owner' => $sN, 'lines' => $arr(['$ref' => '#/components/schemas/OpsPlanLine']),
                'analysis' => $arr(['$ref' => '#/components/schemas/OpsPlanPoint']),
                'review' => $obj(['may' => $b, 'asks' => $arr($obj(['key' => $s, 'label' => $s])), 'due_on' => $sN, 'late' => $b]), 'reviews' => $arr($obj(['id' => $s, 'day' => $s, 'sentence' => $sN + ['description' => 'أين كنّا يومَها']])),
                'versions' => $arr(['allOf' => [['$ref' => '#/components/schemas/OpsPlanVersion'], $obj(['can_open' => $b + ['description' => 'المسودةُ تُقرأ في الخطة نفسِها'], 'has_difference' => $b])]]) + ['description' => 'الأحدثُ أوّلاً']])];
    }

    /** @return array<string, mixed> */
    public static function opMeta(): array
    {
        [$s, $sN, $i, , $b, $obj, $arr] = self::shapes();
        $ref = fn (string $n) => ['$ref' => '#/components/schemas/' . $n];
        $op = fn (string $sum, array $ok, array $err = ['403', '404'], array $more = []) => ['tag' => 'operations', 'summary' => $sum, 'errors' => $err, 'ok' => ['type' => 'object', 'properties' => ['data' => $ok, 'request_id' => $sN]]] + $more;

        return [
            'mobile.ops.plans.index' => $op('خططُ الشركات التي أقرؤها، وأين نحن من كلٍّ منها اليوم', $obj(['companies' => $arr($obj(['key' => $s, 'label' => $s])), 'items' => $arr($ref('OpsPlanHead'))]), ['403', '404'], ['params' => [['name' => 'company', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'معرّفُ الشركة']]]),
            'mobile.ops.plans.show' => $op('الخطةُ سطراً سطراً: الحالُ والتقدمُ وما كان يُنتظر، والتحليلُ بمقام دليله. وما لا أقرأ سجلَّه حالُه `withheld` بلا اسمٍ ولا رقم', $ref('OpsPlan')),
            'mobile.ops.plans.review' => $op('مراجعةٌ بأرقام يومها وقرارِها', $obj(['id' => $s, 'plan_id' => $s, 'day' => $s, 'sentence' => $s, 'note' => $sN, 'next_on' => $sN, 'lines' => $arr($ref('OpsPlanLine')), 'decision' => $obj(['id' => $s, 'title' => $s, 'status' => $sN]) + ['nullable' => true],
                'decision_hidden' => $b + ['description' => 'سُجّل لها قرارٌ لا يراه القارئ، فـ`decision` فارغ'],
                'decision_gone' => $b + ['description' => 'سُجّل لها قرارٌ ثم حُذف. يُقال لمن كان يقرؤه، ولغيره `decision_hidden`']])),
            'mobile.ops.plans.version' => $op('نسخةٌ كاملةً كما كُتبت: أجزاؤها بأسماء حقولها، والتحليل. وما لا يراه القارئ `•••`',
                ['allOf' => [$ref('OpsPlanVersion'), $obj(['plan_id' => $s, 'name' => $s, 'owner' => $sN, 'aim' => $sN, 'trade_off' => $sN + ['description' => 'ما نتركه لأجلها'],
                    'parts' => $arr($obj(['title' => $s, 'items' => $arr($obj(['name' => $s, 'fields' => $arr($obj(['label' => $s, 'text' => $s]))]))])), 'analysis' => $arr($ref('OpsPlanPoint'))])]]),
            'mobile.ops.plans.difference' => $op('ما الذي تغيّر بين نسختين: ما صار أسهلَ أوّلاً، ثم كلُّ سطرٍ بما كان وما صار. والافتراضُ آخرُ نسخةٍ بما بُنيت عليه',
                $obj(['plan_id' => $s, 'name' => $s, 'from' => $ref('OpsPlanVersion'), 'to' => $ref('OpsPlanVersion'), 'because' => $sN, 'trade_off' => $sN, 'eased' => $arr($s) + ['description' => 'أهدافٌ خُفِّضت أو حُذفت أو أُجِّلت، جملةً لكلٍّ منها'],
                    'rows' => $arr($obj(['part' => $s, 'how' => ['type' => 'string', 'enum' => array_keys(PlanDifference::HOW)], 'how_label' => $s, 'name' => $s, 'fields' => $arr($obj(['label' => $s, 'from' => $sN, 'to' => $sN]))]))]), ['403', '404'],
                ['params' => [['name' => 'to', 'in' => 'query', 'schema' => $i, 'description' => 'رقمُ النسخة الأحدث'], ['name' => 'from', 'in' => 'query', 'schema' => $i, 'description' => 'رقمُ النسخة الأقدم']]]),
            'mobile.ops.plans.take' => $op('تسجيلُ مراجعة اليوم: `why` بمفتاح كلِّ سطرٍ متأخر كما في `review.asks`، وواحدةٌ في اليوم', ['allOf' => [$obj(['review_id' => $s]), $ref('OpsPlan')]], ['403', '404', '422'],
                ['bodyRequired' => true, 'okStatus' => '201', 'body' => $obj(['why' => ['type' => 'object', 'additionalProperties' => $s], 'note' => $sN, 'next_on' => $sN + ['description' => 'المراجعةُ التالية، يومٌ قادم']])]),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: array<string, mixed>, 5: \Closure, 6: \Closure} */
    private static function shapes(): array
    {
        return [['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'integer'], ['type' => 'integer', 'nullable' => true], ['type' => 'boolean'], fn (array $p) => ['type' => 'object', 'properties' => $p], fn (array $x) => ['type' => 'array', 'items' => $x]];
    }
}
