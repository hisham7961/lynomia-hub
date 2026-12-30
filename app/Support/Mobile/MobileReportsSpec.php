<?php

namespace App\Support\Mobile;

use App\Support\Reports\ReportCatalogue;
use App\Support\Reports\Schedule\Recurrence;

/** وصفاتُ OpenAPI لمسارات `ops/reports*` — تُضمّ عبر `MobileOperationsSpec` (وصفٌ لا تخويل). المبالغُ نصوصٌ عشريّة، والمجهولُ `null` بسببه */
final class MobileReportsSpec
{
    /** @return array<string, mixed> */
    public static function schemas(): array
    {
        [$s, $sN, $i, $b, $obj, $arr] = self::shapes();
        $type = ['type' => 'string', 'enum' => ['text', 'money', 'count', 'number', 'percent', 'day']];
        $measure = $obj(['label' => $s, 'value' => $sN, 'type' => $type, 'previous' => $sN, 'delta' => $sN, 'pct' => $sN, 'pct_reason' => $sN, 'direction' => ['type' => 'string', 'enum' => ['up', 'down', 'flat', 'unknown']]]);
        $open = ['type' => 'object', 'nullable' => true, 'additionalProperties' => $s, 'description' => 'وسائطُ `ops/books/lines` لسطورِ هذا الجزء، أو null'];
        $node = $obj(['key' => $s, 'label' => $s, 'value' => $sN, 'kind' => ['type' => 'string', 'enum' => ['in', 'out', 'net', 'loss', 'unknown']], 'open' => $open]);
        $step = $obj(['key' => $s, 'label' => $s, 'kind' => ['type' => 'string', 'enum' => ['total', 'up', 'down', 'gap', 'unknown']], 'value' => $sN, 'from' => $sN, 'to' => $sN, 'note' => $sN, 'open' => $open]);
        $verdict = $obj(['agrees' => $b, 'difference' => $sN, 'text' => $s]) + ['description' => 'حكمُ الخادم بالمطابقة. اعرض نصَّه مع الرسم ولا تُعِد حسابَه'];

        return [
            'OpsReport' => $obj(['key' => $s, 'title' => $s, 'question' => $s, 'source' => $s, 'group' => ['type' => 'string', 'enum' => array_keys(ReportCatalogue::GROUPS)],
                'runs' => $b + ['description' => 'true = `ops/reports/run/{key}`، وfalse = شاشةُ ويبٍ في `url`'], 'filters' => $arr(['type' => 'string', 'enum' => ['company', 'period', 'compare', 'by', 'state']]), 'url' => $s]),
            'OpsReportChart' => $obj(['type' => ['type' => 'string', 'enum' => ['river', 'walk']], 'key' => ['type' => 'string', 'enum' => ['river', 'falls', 'bridge', 'sides']], 'question' => $s, 'verdict' => $verdict,
                'total' => $sN, 'sources' => $arr($node), 'branches' => $arr($node), 'steps' => $arr($step)])
                + ['description' => 'river: `sources` و`branches` و`total`. walk: `steps` مواضعُها `from` و`to`. و`gap` و`unknown` و`loss` تُرسم متقطّعةً باسمها، و`value` = null بلا مقدار'],
            'OpsReportAnswer' => $obj(['report' => $s, 'title' => $s, 'question' => $s, 'source' => $s, 'company' => $obj(['id' => $s, 'name' => $s]), 'state' => $s + ['description' => '`ok` أو سببُ ألّا رقم'], 'reason' => $sN,
                'definition' => $sN, 'currency' => $sN, 'currency_label' => $sN, 'period' => $obj(['from' => $s, 'to' => $s, 'days' => $i]) + ['nullable' => true], 'as_of' => $sN + ['description' => 'رصيدٌ في نهاية يوم بدل فترة'],
                'comparison' => ['type' => 'object', 'nullable' => true, 'additionalProperties' => true], 'comparison_reason' => $sN, 'headline' => $measure + ['nullable' => true], 'measures' => $arr($measure),
                'columns' => $arr($obj(['key' => $s, 'label' => $s, 'type' => $type])), 'complete' => $b + ['description' => 'false = مصدرُ هذه الفترة لم يصل كاملاً: قل ذلك مع الرقم'], 'complete_through' => $sN,
                'gaps' => $arr($s), 'notes' => $arr($s), 'charts' => $arr(['$ref' => '#/components/schemas/OpsReportChart']), 'source_url' => $s]),
            'OpsReportSchedule' => ['nullable' => true] + $obj(['id' => $s, 'active' => $b, 'frequency' => ['type' => 'string', 'enum' => array_keys(Recurrence::ALL)], 'day' => $i + ['nullable' => true], 'hour' => $i, 'words' => $s, 'status' => $sN + ['description' => 'sent · failed · waiting (مصدرُه يصل، ويُرسل حين يكتمل) · owner_lost'], 'next' => $sN,
                'people' => $arr($obj(['id' => $s, 'name' => $s, 'last' => $sN + ['description' => 'sent · incomplete · no_access · failed']]))]),
        ];
    }

    /** @return array<string, mixed> */
    public static function opMeta(): array
    {
        [$s, $sN, $i, $b, $obj, $arr] = self::shapes();
        $ref = fn (string $n) => ['$ref' => '#/components/schemas/' . $n];
        $qp = fn (string $n, string $d, string $t = 'string') => ['name' => $n, 'in' => 'query', 'schema' => ['type' => $t], 'description' => $d];
        $op = fn (string $sum, array $ok, array $params = [], array $errors = ['404']) => ['tag' => 'operations', 'summary' => $sum, 'errors' => $errors, 'params' => $params, 'ok' => ['type' => 'object', 'properties' => ['data' => $obj($ok), 'request_id' => $sN]]];

        return [
            'mobile.ops.reports' => $op('كتالوجُ التقارير التي تفتح لهذا الحساب، وما يجيب سؤالَه مرتّباً بالأقرب', ['groups' => $arr($obj(['key' => $s, 'label' => $s])), 'reports' => $arr($ref('OpsReport'))], [$qp('q', 'السؤالُ بكلمات: «من لم يسدّد لنا»')]),
            'mobile.ops.reports.saved' => $op('تقاريري المحفوظة ومواعيدُها، وما يصلني من زملائي. و`open` = false لما لم يعد يفتح لحسابي', [
                'saved' => $arr($obj(['id' => $s, 'name' => $s, 'open' => $b, 'report' => $sN, 'title' => $sN, 'about' => $sN, 'params' => ['type' => 'object', 'additionalProperties' => $s, 'description' => 'وسائطُ `ops/reports/run/{report}`'], 'fixed' => $b, 'schedule' => $ref('OpsReportSchedule')])),
                'received' => $arr($obj(['id' => $s, 'name' => $s, 'words' => $s, 'from' => $s]))]),
            'mobile.ops.reports.run' => $op('تقريرٌ بأرقامه وأعمدته وصفوفه (٥٠ للصفحة) وبيانات رسمه. والمحجوبُ والمجهولُ كلاهما 404', ['report' => $ref('OpsReportAnswer'), 'when' => $s,
                'items' => $arr($obj(['level' => ['type' => 'string', 'enum' => ['row', 'heading', 'account', 'total', 'gap']], 'cells' => ['type' => 'object', 'additionalProperties' => $sN, 'description' => 'بمفاتيح `columns`']])),
                'count' => $i, 'page' => $i, 'pages' => $i, 'filters' => ['type' => 'object', 'additionalProperties' => $s], 'filter_error' => $sN],
                [$qp('company', 'معرّفُ الشركة'), $qp('period', 'month · last_month · days30 · quarter · year · custom'), $qp('from', 'مع custom'), $qp('to', 'مع custom'), $qp('compare', 'previous · last_year'), $qp('by', 'للمبيعات'), $qp('state', 'للمخزون'), $qp('page', 'الصفحة', 'integer')]),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: \Closure, 5: \Closure} */
    private static function shapes(): array
    {
        return [['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'integer'], ['type' => 'boolean'], fn (array $p) => ['type' => 'object', 'properties' => $p], fn (array $x) => ['type' => 'array', 'items' => $x]];
    }
}
