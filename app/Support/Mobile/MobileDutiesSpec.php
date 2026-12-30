<?php

namespace App\Support\Mobile;

use App\Support\Insights\Duties\DutyJudge;
use App\Support\Insights\Duties\DutyScreen;
use App\Support\Insights\Duties\PlanBook;
use App\Support\Insights\Duties\Proof;

/** وصفاتُ OpenAPI لمسارات `ops/compliance*` و`ops/continuity*` — تُضمّ عبر `MobileOperationsSpec` (وصفٌ لا تخويل) */
final class MobileDutiesSpec
{
    /** @return array<string, mixed> */
    public static function schemas(): array
    {
        [$s, $sN, $b, $i, $iN, $obj, $arr] = self::shapes();
        $deps = $arr($obj(['id' => $s, 'title' => $s, 'rto_hours' => $iN, 'slower' => $b + ['description' => 'تعافيها أبطأُ من زمن الخطّة']]));
        $exercise = $obj(['id' => $s, 'day' => $s, 'kind' => ['type' => 'string', 'enum' => array_keys(PlanBook::KINDS)], 'kind_label' => $s, 'outcome' => ['type' => 'string', 'enum' => array_keys(PlanBook::OUTCOMES)], 'outcome_label' => $s,
            'took_minutes' => $iN, 'in_time' => $b + ['nullable' => true, 'description' => '`null` = لم يُقَس زمن'], 'found' => $sN, 'version' => $i]);

        return [
            'OpsDuty' => $obj(['module' => ['type' => 'string', 'enum' => ['compliance', 'obligations']], 'id' => $s, 'title' => $s, 'kind' => $sN, 'authority' => $sN, 'source' => $sN, 'owner' => $sN, 'every' => $iN + ['description' => 'كلَّ كم شهر'], 'due' => $sN + ['description' => 'كما كُتب، قبل قاعدة العطل'], 'written' => $sN + ['description' => 'الحالةُ المكتوبة'], 'proofs' => $i, 'impact' => $sN,
                'state' => ['type' => 'string', 'enum' => array_keys(DutyJudge::STATES)], 'state_label' => $s, 'why' => $s, 'deadline' => $sN, 'days' => $iN, 'notes' => $arr($s), 'claim' => $sN + ['description' => 'ما كُتب يدويّاً ولا دليلَ يثبته']]),
            'OpsRisk' => $obj(['module' => $s, 'id' => $s, 'title' => $s, 'score' => $iN + ['description' => 'من ١٦، و`null` = لم يُقيَّم'], 'band' => $sN, 'tone' => $s, 'likelihood' => $sN, 'severity' => $sN, 'amount' => $sN + ['description' => 'نصٌّ عشريّ، و`null` = مجهولٌ لسببه لا صفر'],
                'currency' => $sN, 'amount_why' => $sN, 'basis' => $sN, 'controls' => $sN, 'owner' => $sN, 'review_on' => $sN, 'needs' => $sN, 'late' => $b]),
            'OpsDutyWeek' => $obj(['kind' => ['type' => 'string', 'enum' => ['duty', 'risk', 'plan', 'version', 'extract', 'many']], 'tone' => $s, 'title' => $s, 'why' => $s, 'act' => $s + ['description' => 'المطلوب'], 'day' => $sN, 'days' => $iN, 'owner' => $sN,
                'module' => $sN, 'id' => $sN, 'tab' => ['type' => 'string', 'enum' => array_keys(DutyScreen::TABS)]]),
            'OpsDutyRecord' => $obj(['module' => $s, 'id' => $s, 'duty' => ['allOf' => [['$ref' => '#/components/schemas/OpsDuty']], 'nullable' => true], 'risk' => ['allOf' => [['$ref' => '#/components/schemas/OpsRisk']], 'nullable' => true],
                'evidence' => $arr($obj(['id' => $s, 'kind' => $s, 'label' => $sN, 'statement' => $sN, 'dated' => $sN, 'added' => $s, 'valid_until' => $sN, 'stale' => $sN + ['description' => 'لماذا لم يعد قائماً، أو `null`']])),
                'evidence_withheld' => $b + ['description' => 'له دليلٌ لا يراه هذا القارئ، ولا يُسمّى'], 'can_attach' => $b, 'can_move_due' => $b]),
            'OpsPlan' => $obj(['module' => $s, 'id' => $s, 'title' => $s, 'state' => ['type' => 'string', 'enum' => array_keys(PlanBook::STATES)], 'state_label' => $s, 'version' => $iN, 'covers' => $sN, 'rto_hours' => $iN, 'rpo_hours' => $iN, 'every_days' => $iN,
                'deps' => $deps, 'deps_hidden' => $i, 'slower' => $i, 'due' => $sN, 'days' => $iN, 'last' => $exercise + ['nullable' => true]]),
            'OpsPlanRecord' => $obj(['plan' => ['$ref' => '#/components/schemas/OpsPlan'], 'exercises' => $arr($exercise), 'can_record' => $b, 'can_open_task' => $b, 'kinds' => $arr($obj(['key' => $s, 'label' => $s])), 'outcomes' => $arr($obj(['key' => $s, 'label' => $s])),
                'assignees' => $arr($obj(['id' => $s, 'name' => $s]))]),
        ];
    }

    /** @return array<string, mixed> */
    public static function opMeta(): array
    {
        [$s, $sN, $b, $i, $iN, $obj, $arr] = self::shapes();
        $ref = fn (string $n) => ['$ref' => '#/components/schemas/' . $n];
        $qp = fn (string $n, string $t, string $d) => ['name' => $n, 'in' => 'query', 'schema' => ['type' => $t], 'description' => $d];
        $op = fn (string $sum, array $ok, array $err, array $more = []) => ['tag' => 'operations', 'summary' => $sum, 'errors' => $err, 'ok' => ['type' => 'object', 'properties' => ['data' => $ok, 'request_id' => $sN]]] + $more;
        $list = $arr($obj(['key' => $s, 'label' => $s]));
        $follow = $ref('OpsCaseFollowUp');
        $body = ['company' => $s, 'title' => $sN, 'assignee_id' => $sN, 'due' => $sN];
        $modules = implode(' · ', Proof::MODULES);

        return [
            'mobile.ops.compliance' => $op('ما يحتاج قراراً هذا الأسبوع، ثم الالتزاماتُ بحالتها المحسوبة من الدليل، والمخاطر. الحالةُ حسابٌ لا رأيٌ قانونيّ',
                $obj(['companies' => $list, 'company' => $s, 'sections' => $arr($s), 'states' => $list, 'counts' => ['type' => 'object', 'additionalProperties' => $i], 'week' => $arr($ref('OpsDutyWeek')), 'items' => $arr($ref('OpsDuty')), 'count' => $i, 'page' => $i, 'pages' => $i,
                    'risks' => $arr($ref('OpsRisk')), 'risks_count' => $i, 'exposure' => $obj(['known' => ['type' => 'object', 'additionalProperties' => $s, 'description' => 'لكلِّ عملةٍ مجموعُها وحدَها'], 'unknown' => $i]), 'followup' => ['allOf' => [$follow], 'nullable' => true]]),
                ['403', '404'], ['params' => [$qp('company', 'string', 'معرّفُ الشركة'), $qp('state', 'string', implode(' · ', array_keys(DutyJudge::STATES))), $qp('page', 'integer', 'الصفحة (٥٠)')]]),
            'mobile.ops.compliance.record' => $op("التزامٌ أو خطرٌ واحدٌ بحكمه وأدلّته. `module` = {$modules}", $ref('OpsDutyRecord'), ['403', '404']),
            'mobile.ops.compliance.evidence' => $op('إسنادُ ملفٍّ دليلاً بتاريخه وسريانه (Idempotency). و`next_due` ينقل موعدَ الالتزام لمن يملك تعديلَه', $ref('OpsDutyRecord'), ['403', '404', '413', '422'],
                ['bodyRequired' => true, 'bodyType' => 'multipart/form-data', 'params' => ['Idempotency-Key'], 'body' => $obj(['file' => ['type' => 'string', 'format' => 'binary'], 'issued_at' => $sN, 'valid_until' => $sN, 'note' => $sN, 'next_due' => $sN]) + ['required' => ['file']]]),
            'mobile.ops.duties.followup' => $op('مهمّةٌ واحدةٌ لما تأخّر بقرار إنسان، والإعادةُ تعيد المهمّةَ نفسَها. `what` = compliance · continuity', ['allOf' => [$obj(['created' => $b]), $follow]], ['403', '404', '422'], ['bodyRequired' => true, 'body' => $obj($body) + ['required' => ['company']]]),
            'mobile.ops.duties.followup_reject' => $op('رفضُ الاقتراح بسببه، ولا يعود للحالات نفسِها', $obj(['rejected' => $b]), ['403', '404', '422'], ['bodyRequired' => true, 'body' => $obj(['company' => $s, 'reason' => $s]) + ['required' => ['company', 'reason']]]),
            'mobile.ops.continuity' => $op('خططُ الاستمرارية: زمنُ التعافي وما تعتمد عليه وآخرُ تمرين. وما لم يُتمرَّن في مدّته متأخّر', $obj(['companies' => $list, 'company' => $s, 'items' => $arr($ref('OpsPlan')), 'followup' => $follow]), ['403', '404'],
                ['params' => [$qp('company', 'string', 'معرّفُ الشركة')]]),
            'mobile.ops.continuity.show' => $op('خطّةٌ وتمارينُها، وخياراتُ تسجيل تمرين', $ref('OpsPlanRecord'), ['404']),
            'mobile.ops.continuity.exercise' => $op('نتيجةُ تمرينٍ وما كشفه (Idempotency)، ومهمّتُه إن طُلبت', ['allOf' => [$obj(['exercise_id' => $s, 'task_id' => $sN]), $ref('OpsPlanRecord')]], ['403', '404', '422'],
                ['bodyRequired' => true, 'params' => ['Idempotency-Key'], 'body' => $obj(['day' => $s, 'kind' => ['type' => 'string', 'enum' => array_keys(PlanBook::KINDS)], 'outcome' => ['type' => 'string', 'enum' => array_keys(PlanBook::OUTCOMES)], 'took_minutes' => $iN, 'found' => $sN,
                    'open_task' => $b, 'assignee_id' => $sN, 'task_due' => $sN]) + ['required' => ['day', 'kind', 'outcome']]]),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: array<string, mixed>, 5: \Closure, 6: \Closure} */
    private static function shapes(): array
    {
        return [['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'boolean'], ['type' => 'integer'], ['type' => 'integer', 'nullable' => true], fn (array $p) => ['type' => 'object', 'properties' => $p], fn (array $x) => ['type' => 'array', 'items' => $x]];
    }
}
