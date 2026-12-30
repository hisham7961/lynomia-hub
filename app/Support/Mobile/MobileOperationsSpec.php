<?php

namespace App\Support\Mobile;

/** وصفاتُ OpenAPI لمسارات `ops/*` — تُضمّ إلى `MobileOpenApi` كأختها `MobileWorkflowSpec` (وصفٌ لا تخويل) */
final class MobileOperationsSpec
{
    public static function tags(): array
    {
        return ['operations' => 'مراكزُ التشغيل والإدارة: نظرةٌ عامّة · المسارات · المؤشّرات · التكاملات · الأمان · النشاط · الفريق'];
    }

    public static function areas(): array
    {
        return array_fill_keys(array_keys(self::opMeta()), 'operations');
    }

    public static function schemas(): array
    {
        $s = ['type' => 'string']; $sN = $s + ['nullable' => true]; $b = ['type' => 'boolean']; $i = ['type' => 'integer'];
        $n = ['type' => 'number', 'nullable' => true]; $dt = ['type' => 'string', 'format' => 'date-time', 'nullable' => true];
        $obj = fn (array $p) => ['type' => 'object', 'properties' => $p];
        $arr = fn (array $x) => ['type' => 'array', 'items' => $x];

        return MobileBooksSpec::schemas() + [
            'OpsDaily' => $obj(['labels' => $arr($s), 'ok' => $arr($i), 'bad' => $arr($i), 'total' => $i, 'failed' => $i]),
            'OpsFlow' => $obj(['id' => $s, 'name' => $s, 'enabled' => $b, 'module' => $s, 'module_label' => $s, 'trigger' => $s,
                'condition' => $sN, 'actions' => $arr($obj(['type' => $sN, 'label' => $s, 'text' => $sN])), 'runs' => $i,
                'last_run_at' => $dt, 'recent' => $arr(['type' => 'string', 'enum' => ['ok', 'partial', 'failed']])]),
            'OpsFlowRun' => $obj(['id' => $i, 'status' => ['type' => 'string', 'enum' => ['ok', 'partial', 'failed']], 'status_label' => $s,
                'ms' => $i + ['nullable' => true], 'module' => $sN, 'record_id' => $sN, 'created_at' => $dt,
                'steps' => $arr($obj(['type' => $sN, 'label' => $s, 'ok' => $b, 'error' => $sN]))]),
            'OpsKpi' => $obj(['id' => $s, 'name' => $s, 'value' => $n, 'shown' => $s, 'target' => $n, 'target_shown' => $s, 'good' => $s,
                'health' => ['type' => 'string', 'enum' => array_keys(\App\Support\Insights\KpiCentre::HEALTH)], 'health_label' => $s,
                'explain' => $s, 'owner' => $sN, 'variance_pct' => $n, 'trend' => $arr($obj(['at' => $dt, 'value' => ['type' => 'number']]))]),
            'OpsIntegration' => $obj(['key' => $s, 'name' => $s, 'direction' => ['type' => 'string', 'enum' => ['in', 'out', 'both']], 'about' => $s,
                'health' => $s, 'health_label' => $s, 'tone' => $s, 'state' => $s, 'last_ok_at' => $dt, 'last_fail_at' => $dt, 'last_error' => $sN,
                'stats' => $arr($obj(['label' => $s, 'value' => $s]))]),
            'OpsSalesAnswer' => $obj(['state' => $s, 'reason' => $sN, 'metric' => $s, 'label' => $s, 'definition' => $s, 'company_id' => $s,
                'currency' => $sN, 'decimals' => $i + ['nullable' => true], 'period' => $obj(['from' => $s, 'to' => $s]), 'comparison' => $obj(['mode' => $s, 'from' => $s, 'to' => $s]),
                'current' => $sN, 'previous' => $sN, 'delta' => $sN, 'pct' => $sN, 'pct_reason' => ['type' => 'object', 'nullable' => true, 'additionalProperties' => $s],
                'direction' => ['type' => 'string', 'enum' => ['up', 'down', 'flat', 'unknown']], 'by' => $sN,
                'groups' => $arr($obj(['key' => $s, 'kind' => $s, 'label' => $s, 'count' => $i, 'present_in' => $s, 'current' => $s, 'previous' => $s, 'delta' => $s, 'share' => $sN])),
                'groups_reason' => ['type' => 'object', 'nullable' => true, 'additionalProperties' => $s], 'complete_through' => $sN, 'partial_day' => $b, 'notes' => $arr($s)]),
            'OpsSalesFollowUp' => $obj(['task' => $obj(['id' => $s, 'title' => $s, 'status' => $s, 'open' => $b]) + ['nullable' => true], 'taken' => $b, 'proposed' => $b, 'can_decide' => $b,
                'draft' => $obj(['title' => $s, 'due' => $s, 'metric' => $s, 'from' => $s, 'to' => $s, 'comparison' => $s, 'body' => $s]) + ['nullable' => true],
                'assignees' => $arr($obj(['id' => $s, 'name' => $s]))]),
            'OpsActivity' => $obj(['id' => $i, 'action' => $s, 'user' => $sN, 'module' => $sN, 'module_label' => $sN, 'record_id' => $sN,
                'name' => $sN, 'created_at' => $dt]),
        ];
    }

    public static function opMeta(): array
    {
        $ref = fn (string $n) => ['$ref' => '#/components/schemas/' . $n];
        $s = ['type' => 'string']; $sN = $s + ['nullable' => true]; $b = ['type' => 'boolean']; $i = ['type' => 'integer']; $iN = $i + ['nullable' => true];
        $obj = fn (array $p, array $req = []) => ['type' => 'object', 'properties' => $p] + ($req ? ['required' => $req] : []);
        $arr = fn (array $x) => ['type' => 'array', 'items' => $x];
        $env = fn (array $d) => ['type' => 'object', 'properties' => ['data' => $d, 'request_id' => $sN]];
        $qp = fn (string $n, string $t, string $d) => ['name' => $n, 'in' => 'query', 'schema' => ['type' => $t], 'description' => $d];
        $any = ['type' => 'object', 'additionalProperties' => true];
        $before = $qp('before', 'integer', 'مؤشّرُ الصفحة التالية (`next_before`)');
        $op = fn (string $sum, array $ok, array $err = ['403', '404'], array $more = []) => ['tag' => 'operations', 'summary' => $sum, 'ok' => $env($ok), 'errors' => $err] + $more;

        return MobileBooksSpec::opMeta() + [
            'mobile.ops.overview' => $op('نظرةُ التشغيل: عدّاداتٌ بنطاقي · المهامُّ بالحالة · صندوقُ ما ينتظرني · نبضُ الأتمتة (للمالك) · `access` بما يُتاح من المراكز',
                $obj(['counts' => $arr($any), 'tasks_by_status' => $arr($obj(['label' => $s, 'value' => $i])),
                    'inbox' => $obj(['total' => $i, 'late' => $i, 'items' => $arr($any)]),
                    'automation' => ['allOf' => [$ref('OpsDaily')], 'nullable' => true], 'access' => ['type' => 'object', 'additionalProperties' => $b]]), ['404']),
            'mobile.ops.activity' => $op('سجلُّ النشاط الذي يحقّ لي (وحداتي · شركاتي · مشاريعي) — ٣٠ للصفحة',
                $obj(['items' => $arr($ref('OpsActivity')), 'next_before' => $iN]), ['404'],
                ['params' => [$before, $qp('module', 'string', 'وحدةٌ بعينها')]]),
            'mobile.ops.team' => $op('دليلُ الفريق: كاملٌ لـhr:v وأدنى للزميل (بلا حالةٍ ولا تنبيه)',
                $obj(['mode' => $s, 'total' => $i, 'departments' => $arr($obj(['name' => $s, 'members' => $arr($any)])), 'alerts' => $arr($any)])),
            'mobile.ops.options' => $op('خياراتُ حقلٍ مرجعيّ بنطاقي (ومنها users) — لمن يملك حقلاً يكتبه يشير إليه',
                $obj(['ref' => $s, 'total' => $i, 'items' => $arr($obj(['id' => $s, 'name' => $s]))]), ['403', '404'],
                ['params' => [$qp('q', 'string', 'بحثٌ بالاسم')]]),
            'mobile.ops.kpis' => $op('مؤشّراتُ الأداء بقيمتها وهدفها وحكمِها واتّجاهِها — monitor/opsAnalytics',
                $obj(['summary' => ['type' => 'object', 'additionalProperties' => $i], 'items' => $arr($ref('OpsKpi'))])),
            'mobile.ops.flows.index' => $op('مساراتُ العمل بخريطتها ونبضِ آخر ١٢ تشغيلاً — للمالك',
                $obj(['daily' => $ref('OpsDaily'), 'total' => $i, 'enabled' => $i, 'items' => $arr($ref('OpsFlow'))]), ['403', '404'],
                ['params' => [$qp('q', 'string', 'بحثٌ بالاسم'), $qp('enabled', 'string', '1 المفعّل · 0 المعطّل')]]),
            'mobile.ops.flows.show' => $op('مسارٌ وسجلُّ تشغيله خطوةً خطوة — للمالك',
                $obj(['flow' => $ref('OpsFlow'), 'runs' => $arr($ref('OpsFlowRun')), 'next_before' => $iN]), ['403', '404'], ['params' => [$before]]),
            'mobile.ops.flows.enabled' => $op('تفعيلُ مسارٍ أو تعطيلُه بالحالة المطلوبة (إعادتُها بلا أثر) — للمالك',
                $obj(['changed' => $b, 'flow' => $ref('OpsFlow')]), ['403', '404', '422'], ['bodyRequired' => true, 'body' => $obj(['enabled' => $b], ['enabled'])]),
            'mobile.ops.sales' => $op('مبيعاتُ شركةٍ في فترةٍ مقابل نظيرتها: الرقمُ وتعريفُه ومن أين الفرق، وما يُتابَع. المبالغُ نصوصٌ عشريّة، والمجهولُ `state` بسببه لا صفر',
                $obj(['companies' => $arr($any), 'metrics' => $arr($any), 'periods' => $arr($any), 'comparisons' => $arr($any), 'dimensions' => $arr($any),
                    'filters' => ['type' => 'object', 'additionalProperties' => $s], 'filter_error' => $sN, 'currency_label' => $sN, 'answer' => $ref('OpsSalesAnswer'), 'followup' => $ref('OpsSalesFollowUp')]), ['403', '404'],
                ['params' => [$qp('company', 'string', 'معرّفُ الشركة'), $qp('metric', 'string', 'المؤشّر'), $qp('period', 'string', 'month · last_month · days30 · quarter · year · custom'),
                    $qp('from', 'string', 'مع custom'), $qp('to', 'string', 'مع custom'), $qp('compare', 'string', 'فترةُ المقارنة'), $qp('by', 'string', 'product · channel')]]),
            'mobile.ops.sales.evidence' => $op('المستنداتُ خلف الرقم (٥٠ للصفحة)؛ واسمُ العميل لمن يراه وحدَه',
                $obj(['label' => $sN, 'total' => $sN, 'currency_label' => $s, 'customers_visible' => $b, 'items' => $arr($any), 'count' => $i, 'page' => $i, 'pages' => $i]), ['403', '404'],
                ['params' => [$qp('company', 'string', 'معرّفُ الشركة'), $qp('metric', 'string', 'المؤشّر'), $qp('from', 'string', 'أوّلُ يوم'), $qp('to', 'string', 'آخرُ يوم'),
                    $qp('by', 'string', 'مع group'), $qp('group', 'string', 'مفتاحُ مجموعة'), $qp('page', 'integer', 'الصفحة')]]),
            'mobile.ops.sales.followup' => $op('مهمّةُ متابعةٍ واحدةٌ للانخفاض بقرار إنسان — والإعادةُ تعيد المهمّةَ نفسَها (`created: false`)',
                ['allOf' => [$obj(['created' => $b]), $ref('OpsSalesFollowUp')]], ['403', '404', '422'], ['bodyRequired' => true,
                    'body' => $obj(['company' => $s, 'metric' => $s, 'from' => $s, 'to' => $s, 'compare' => $s, 'title' => $sN, 'assignee_id' => $sN, 'due' => $sN], ['company', 'metric', 'from', 'to', 'compare'])]),
            'mobile.ops.sales.followup_reject' => $op('رفضُ الاقتراح بسببه — ولا يعود للانخفاض نفسِه', $obj(['rejected' => $b]), ['403', '404', '422'],
                ['bodyRequired' => true, 'body' => $obj(['company' => $s, 'reason' => $s], ['company', 'reason'])]),
            'mobile.ops.integrations' => $op('صحّةُ التكاملات وآخرُ نجاحٍ/فشل — قراءةٌ للمالك، والإعدادُ والأسرارُ على الويب',
                $obj(['items' => $arr($ref('OpsIntegration'))])),
            'mobile.ops.security' => $op('الوضعيّةُ الأمنيّة وفحوصُها والفراملُ وأحدثُ ٢٥ جلسةَ ويبٍ حيّة — للمالك',
                $obj(['summary' => ['type' => 'object', 'additionalProperties' => $i], 'checks' => $arr($any),
                    'freezes' => $arr($obj(['key' => $s, 'label' => $s, 'on' => $b])), 'sessions' => $arr($any)])),
            'mobile.ops.security.freeze' => $op('شدُّ فرملةِ طوارئ أو رفعُها — للمالك؛ الرفعُ خلف **تصعيد action:security:unfreeze**',
                $obj(['key' => $s, 'on' => $b]), ['403', '404', '422', '428'], ['bodyRequired' => true, 'body' => $obj(['on' => $b], ['on'])]),
            'mobile.ops.security.revoke_session' => $op('إنهاءُ جلسةِ ويبٍ بعينها — للمالك', $obj(['id' => $s, 'revoked' => $b])),
        ];
    }
}
