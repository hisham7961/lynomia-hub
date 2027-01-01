<?php

namespace App\Support\Mobile;

use App\Support\Marketing\ExperimentReading;
use App\Support\Marketing\MarketDesk;

/** وصفُ الحملات والتجارب في مواصفة الجوال */
final class MobileMarketingSpec
{
    /** @return array<string, mixed> */
    public static function schemas(): array
    {
        [$s, $sN, $i, $b, $obj, $arr] = self::shapes();
        $money = $sN + ['description' => 'نصٌّ عشريٌّ قبل الضريبة وبعملة الحملة، وnull = لا يُعرف، والسببُ في notes'];

        return [
            'OpsMarketDoc' => $obj(['id' => $s, 'no' => $s, 'day' => $sN, 'due' => $sN, 'state' => $s, 'total' => $s]),
            'OpsCampaign' => $obj(['id' => $s, 'company' => $s, 'name' => $s, 'place' => $sN, 'starts_on' => $s, 'ends_on' => $sN, 'currency' => $s, 'planned' => $sN, 'planned_text' => $sN, 'cost' => $money, 'cost_text' => $sN, 'sales' => $money, 'sales_text' => $sN,
                'return' => $sN + ['description' => 'المبيعاتُ على الكلفة. null = لا كلفةَ مسجّلة، أو رقمٌ لا يُعرف'], 'left' => $money, 'left_text' => $sN, 'over' => $money, 'over_text' => $sN, 'notes' => $arr($s), 'goal' => $sN, 'seen' => $i + ['description' => 'يُعاد مع التعديل']]),
            'OpsExperiment' => $obj(['id' => $s, 'company' => $s, 'title' => $s, 'state' => ['type' => 'string', 'enum' => array_keys(MarketDesk::STATES)], 'state_label' => $s, 'starts_on' => $s, 'ends_on' => $s, 'measure' => ['type' => 'string', 'enum' => array_keys(MarketDesk::MEASURES)], 'measure_label' => $s, 'least_people' => $i,
                'reading' => $obj(['verdict' => ['type' => 'string', 'enum' => array_keys(ExperimentReading::VERDICTS)], 'label' => $s, 'why' => $sN, 'by_chance' => $b + ['description' => 'true = يُنسب الفرقُ إلى ما تغيّر'], 'why_not_chance' => $sN,
                    'rates' => $obj(['shown' => $s, 'out' => $s, 'difference' => $s, 'from' => $s, 'to' => $s]) + ['nullable' => true, 'description' => 'من كلِّ مئة. null = لا يكفي بعد']])]),
        ];
    }

    /** @return array<string, mixed> */
    public static function opMeta(): array
    {
        [$s, $sN, $i, $b, $obj, $arr] = self::shapes();
        $iN = $i + ['nullable' => true];
        $ref = fn (string $n) => ['$ref' => '#/components/schemas/' . $n];
        $op = fn (string $sum, array $data, array $params) => ['tag' => 'operations', 'summary' => $sum, 'errors' => ['403', '404'], 'params' => $params, 'ok' => ['type' => 'object', 'properties' => ['data' => $data, 'request_id' => $sN]]];
        $qp = fn (string $n, string $t, string $d) => ['name' => $n, 'in' => 'query', 'schema' => ['type' => $t], 'description' => $d];
        $body = [];
        foreach (array_keys(array_diff_key(MarketDesk::rules(), ['do' => 1])) as $k) $body[$k] = $sN;
        $body['seen'] = $i + ['nullable' => true, 'description' => 'ما قرأتَه في `seen`، لتعديل حملةٍ أو تجربة'];

        return [
            'mobile.ops.marketing' => $op('حملاتُ شركةٍ وتجاربُها', $obj(['company' => $s, 'companies' => $arr($obj(['key' => $s, 'label' => $s])), 'campaigns' => $arr($ref('OpsCampaign')), 'experiments' => $arr($ref('OpsExperiment')), 'page' => $i, 'pages' => $i, 'may' => $b]), [$qp('company', 'string', 'معرّفُ الشركة'), $qp('page', 'integer', 'الصفحة')]),
            'mobile.ops.marketing.campaign' => $op('حملةٌ بكلفتها وما رُبط بها من فواتير وعائدِها إن عُرفت كلفتُه', $obj(['campaign' => $ref('OpsCampaign'), 'may' => $b, 'reads_invoices' => $b, 'costs' => $arr($obj(['id' => $s, 'day' => $s, 'amount' => $s, 'amount_text' => $s, 'note' => $s])),
                'links' => $arr($obj(['id' => $s, 'side' => ['type' => 'string', 'enum' => ['cost', 'sale']], 'doc' => ['allOf' => [$ref('OpsMarketDoc')], 'nullable' => true, 'description' => 'null = فاتورةٌ لا تظهر لهذا الحساب'], 'void' => $sN])),
                'offered' => $obj(['cost' => $arr($ref('OpsMarketDoc')), 'sale' => $arr($ref('OpsMarketDoc'))]), 'offered_is_cut' => $b + ['description' => 'true = أحدثُ مئة، وما قبلها يُطلب برقمه في no'], 'experiments' => $arr($ref('OpsExperiment'))]), [$qp('no', 'string', 'رقمُ فاتورةٍ يُبحث عنها لربطها')]),
            'mobile.ops.marketing.experiment' => $op('تجربةٌ بخطّتها وما عُدّ فيها وما تقوله', ['allOf' => [$ref('OpsExperiment'), $obj(['question' => $s, 'changed' => $s, 'control' => ['type' => 'string', 'enum' => array_keys(MarketDesk::CONTROLS)], 'control_label' => $s, 'control_how' => $s, 'left_out_percent' => $iN, 'planned_until' => $sN, 'ended_early' => $b, 'ended_late' => $b,
                'counts' => $obj(['shown_people' => $iN, 'shown_results' => $iN, 'out_people' => $iN, 'out_results' => $iN]), 'conclusion' => $sN, 'written_by' => $sN, 'read_by' => $sN, 'campaign' => $obj(['id' => $s, 'name' => $s]) + ['nullable' => true], 'seen' => $i, 'may' => $b])]], []),
            'mobile.ops.marketing.write' => ['tag' => 'operations', 'summary' => 'كتابةُ حملةٍ (`campaign`) وكلفتِها (`cost`، `uncost`) وربطُ فواتيرها (`link`، `unlink`)، وخطّةُ تجربةٍ (`plan`) وبدؤها وعدُّها وإنهاؤها وقراءتُها (Idempotency). لا تُكتب فاتورةٌ ولا يصل شيءٌ منصّةَ إعلان', 'errors' => ['403', '404', '409', '422'],
                'body' => $obj(['do' => ['type' => 'string', 'enum' => MarketDesk::DOES]] + $body) + ['required' => ['do']], 'ok' => ['type' => 'object', 'properties' => ['data' => $obj(['message' => $s, 'campaign' => $sN, 'experiment' => $sN]), 'request_id' => $sN]]],
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: \Closure, 5: \Closure} */
    private static function shapes(): array
    {
        return [['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'integer'], ['type' => 'boolean'], fn (array $p) => ['type' => 'object', 'properties' => $p], fn (array $x) => ['type' => 'array', 'items' => $x]];
    }
}
