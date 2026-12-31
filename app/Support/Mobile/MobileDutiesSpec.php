<?php

namespace App\Support\Mobile;

use App\Models\ComplianceFiling;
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
        $bN = $b + ['nullable' => true];
        $deps = $arr($obj(['id' => $s, 'title' => $s, 'rto_hours' => $iN, 'slower' => $bN + ['description' => 'تعافيها أبطأُ من زمن الخطّة، و`null` = زمنُ الخطّة أو زمنُها محجوبٌ عن القارئ']]));
        $exercise = $obj(['id' => $s, 'day' => $s, 'kind' => ['type' => 'string', 'enum' => array_keys(PlanBook::KINDS)], 'kind_label' => $s, 'outcome' => ['type' => 'string', 'enum' => array_keys(PlanBook::OUTCOMES)], 'outcome_label' => $s,
            'took_minutes' => $iN, 'in_time' => $bN + ['description' => '`null` = لم يُقَس زمن، أو زمنُ الخطّة محجوبٌ عن القارئ'], 'found' => $sN, 'version' => $i]);
        $owner = ['owner' => $sN + ['description' => 'اسمُ المسؤول'], 'owner_id' => $sN, 'owner_hidden' => $b + ['description' => 'المسؤولُ محجوبٌ عن القارئ: `owner` فارغٌ ولا يعني «بلا مسؤول»']];
        $file = $obj(['id' => $s, 'original_name' => $sN, 'mime' => $sN, 'size' => $i, 'can' => $obj(['download' => $b, 'preview' => $b]), 'download' => $s + ['description' => 'مسارٌ نسبيٌّ لنقطةٍ مُصادَقة'], 'stream' => $s + ['description' => 'مسارٌ نسبيٌّ لنقطةٍ مُصادَقة']]);

        return [
            'OpsDuty' => $obj(['module' => ['type' => 'string', 'enum' => ['compliance', 'obligations']], 'id' => $s, 'title' => $s, 'kind' => $sN, 'authority' => $sN, 'source' => $sN, 'every' => $iN + ['description' => 'كلَّ كم شهر'], 'due' => $sN + ['description' => 'كما كُتب، قبل قاعدة العطل'], 'written' => $sN + ['description' => 'الحالةُ المكتوبة'], 'proofs' => $i, 'impact' => $sN,
                'state' => ['type' => 'string', 'enum' => array_keys(DutyJudge::STATES), 'description' => '`withheld` = موعدُه محجوبٌ عن القارئ فلا يُقال له حكمُه: لا هو ملتزمٌ ولا متأخّر'], 'state_label' => $s, 'why' => $s, 'deadline' => $sN, 'days' => $iN, 'notes' => $arr($s),
                'claim' => $sN + ['description' => 'ما كُتب يدويّاً ولا دليلَ يثبته']] + $owner),
            'OpsRisk' => $obj(['module' => $s, 'id' => $s, 'title' => $s, 'score' => $iN + ['description' => 'من ١٦، و`null` = لم يُقيَّم، أو محجوبةٌ عن القارئ (`score_hidden`)'], 'score_hidden' => $b, 'band' => $sN, 'tone' => $s, 'likelihood' => $sN, 'severity' => $sN, 'amount' => $sN + ['description' => 'نصٌّ عشريّ، و`null` = مجهولٌ لسببه لا صفر'],
                'currency' => $sN, 'amount_why' => $sN, 'basis' => $sN, 'controls' => $sN, 'review_on' => $sN, 'needs' => $sN + ['description' => 'ما ينقصه، أو `null`'], 'late' => $bN + ['description' => '`null` = لا يُعرف لهذا القارئ، وسببُه في `hidden_note`'],
                'hidden_note' => $sN + ['description' => 'لماذا لا يُعرف أيلزمه شيءٌ أو تأخّر. ومن حُجبت عنه الحالةُ يقرأ الجملةَ نفسَها على كلِّ خطرٍ، مفتوحاً كان أو مغلقاً'],
                'closed' => $bN + ['description' => 'أُغلق. القوائمُ للمفتوحة وحدَها، والمغلقُ يصل في سجلّه المفرد. و`null` = الحالةُ محجوبةٌ عن القارئ، وقائمتُه فيها المفتوحُ والمغلق']] + $owner),
            'OpsDutyWeek' => $obj(['kind' => ['type' => 'string', 'enum' => ['duty', 'filing', 'risk', 'plan', 'version', 'extract', 'many']], 'tone' => $s, 'title' => $s, 'why' => $s, 'act' => $s + ['description' => 'المطلوب'], 'do' => $b + ['description' => 'أيملك القارئُ ما في `act`'], 'day' => $sN, 'days' => $iN, 'owner' => $sN,
                'module' => $sN, 'id' => $sN, 'tab' => ['type' => 'string', 'enum' => array_keys(DutyScreen::TABS)],
                'state' => ['type' => 'string', 'nullable' => true, 'enum' => array_keys(DutyJudge::STATES), 'description' => 'لبندٍ جامعٍ (`many`): مرشحُ القائمة التي يفتحها (`?state=`)، و`null` القائمةُ كلُّها'],
                'unsure' => $b + ['description' => 'بندٌ محجوبٌ أمرُه عن القارئ قد يكون فيه ما تأخّر: لا يُقال معه «لا شيء متأخر»']]),
            'OpsDutyRecord' => $obj(['module' => $s, 'id' => $s, 'duty' => ['allOf' => [['$ref' => '#/components/schemas/OpsDuty']], 'nullable' => true], 'risk' => ['allOf' => [['$ref' => '#/components/schemas/OpsRisk']], 'nullable' => true],
                'evidence' => $arr($obj(['id' => $s, 'kind' => $s, 'label' => $sN, 'statement' => $sN, 'dated' => $sN + ['description' => 'التاريخُ الذي حُكم به: تاريخُ السجلّ في مستنده إن كان له، وإلا ما كُتب عند إسناده. و`null` = لا تاريخَ له، أو هو محجوبٌ عن القارئ'], 'added' => $s, 'valid_until' => $sN, 'stale' => $sN + ['description' => 'لماذا لم يعد قائماً، أو `null`'], 'can_withdraw' => $b,
                    'attachment' => $file + ['nullable' => true, 'description' => 'الملفُّ الذي أُسند، و`null` لغير الملفّات ولما حُذف'], 'record' => $obj(['module' => $s, 'id' => $s]) + ['nullable' => true, 'description' => 'السجلُّ الذي أُسند، و`null` لغيره ولما زال']])),
                'evidence_withheld' => $b + ['description' => 'له دليلٌ لا يراه هذا القارئ، ولا يُسمّى'], 'can_attach' => $b, 'can_move_due' => $b,
                'linkable' => $arr($obj(['key' => $s, 'label' => $s])) + ['description' => 'وحداتٌ يصلح سجلُّها دليلاً هنا ممّا يفتحه القارئ، وهي فارغةٌ لمن لا يُسند'], 'upload_max_bytes' => $i + ['description' => 'أكبرُ ملفٍّ يُقبل دليلاً في طلبٍ واحد. الدليلُ لا يُرفع مقطَّعاً']]),
            'OpsFiling' => $obj(['id' => $s, 'item_id' => $s + ['description' => 'سجلُّ الامتثال الذي عليه'], 'moved' => $b + ['description' => 'نُقل السجلُّ إلى شركةٍ أخرى بعد هذا التقديم، فقد لا يُفتح'], 'gone' => $b + ['description' => 'حُذف السجلُّ بعد هذا التقديم، فلا يُفتح'], 'title' => $s, 'authority' => $sN, 'due' => $sN + ['description' => 'موعدُ السجلّ، و`null` = لم يُكتب، أو محجوبٌ عن القارئ، أو تصحيحٌ لما قُدّم'], 'entity' => $sN + ['description' => '`null` = الكيانُ لا يظهر للقارئ'],
                'from' => $s, 'to' => $s, 'no' => $i, 'amends' => $b, 'state' => ['type' => 'string', 'enum' => array_keys(ComplianceFiling::STATES)], 'state_label' => $s, 'done' => $b + ['description' => 'قُدّم وإيصالُه قائم. ولا يُعرض «تمّ» بغيره'],
                'basis' => $obj(['kind' => ['type' => 'string', 'enum' => ['rule', 'person']], 'says' => $s, 'stands' => $bN + ['description' => '`false` = سقطت القاعدة. و`null` = قولُ شخص، أو قاعدةٌ لا تظهر للقارئ، أو يلزمها بيانٌ خاصٌّ لا يظهر له'], 'why' => $sN, 'version' => $sN]), 'summary' => $sN, 'paper' => $obj(['id' => $s, 'name' => $s]) + ['nullable' => true], 'paper_note' => $sN,
                'by' => $obj(['prepared' => $sN, 'decided' => $sN, 'filed' => $sN]), 'prepared_on' => $sN, 'decided_on' => $sN, 'returned' => $sN, 'filed_on' => $sN, 'reference' => $sN, 'receipt' => $sN, 'receipt_file' => $obj(['id' => $s, 'name' => $s]) + ['nullable' => true, 'description' => '`null` = لا إيصالَ قائم، أو لا يظهر لهذا القارئ'], 'result' => $sN, 'result_label' => $sN, 'result_on' => $sN, 'result_note' => $sN, 'ended' => $sN, 'needs' => $sN + ['description' => 'المطلوبُ التالي']]),
            'OpsProcedure' => $obj(['id' => $s, 'title' => $s, 'version' => $iN + ['description' => 'النسخةُ النافذة'], 'approved_on' => $sN, 'waiting' => $b + ['description' => 'نسخةٌ بانتظار الاعتماد'], 'draft' => $b, 'review' => $sN, 'review_late' => $b,
                'claimed' => $b + ['description' => 'كُتب «سارية» ولم تُعتمد له نسخة'], 'ack' => $b + ['description' => 'يُقرّ الموظفون بقراءته']] + $owner),
            'OpsContinuityPlan' => $obj(['module' => $s, 'id' => $s, 'title' => $s, 'state' => ['type' => 'string', 'enum' => array_keys(PlanBook::STATES)], 'state_label' => $s, 'version' => $iN, 'covers' => $sN, 'rto_hours' => $iN, 'rpo_hours' => $iN, 'every_days' => $iN,
                'deps' => $deps, 'deps_hidden' => $i, 'slower' => $iN + ['description' => 'كم اعتماديّةً أبطأُ من زمن الخطّة، و`null` = زمنٌ محجوبٌ عن القارئ'], 'due' => $sN, 'days' => $iN, 'last' => $exercise + ['nullable' => true]]),
            'OpsPlanRecord' => $obj(['plan' => ['$ref' => '#/components/schemas/OpsContinuityPlan'], 'exercises' => $arr($exercise), 'can_record' => $b + ['description' => 'يملك التسجيلَ، وللخطّة نسخةٌ اعتُمدت'],
                'record_from' => $sN + ['description' => 'أوّلُ يومٍ يُقبل فيه تمرين: يومُ أوّلِ اعتماد. و`null` = لم تُعتمد'], 'can_open_task' => $b, 'kinds' => $arr($obj(['key' => $s, 'label' => $s])), 'outcomes' => $arr($obj(['key' => $s, 'label' => $s])),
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
                    'risks' => $arr($ref('OpsRisk')) + ['description' => 'أوّلُ خمسين، والباقي من `ops/compliance/risks`'], 'risks_count' => $i, 'closed_unproven' => $arr($obj(['id' => $s, 'title' => $s])) + ['description' => 'مخاطرُ أُغلقت ولا دليلَ قائماً على زوالها، أوّلُ خمسين'],
                    'closed_unproven_count' => $i, 'procedures' => $arr($ref('OpsProcedure')) + ['description' => 'إجراءاتُ العمل المكتوبة، أوّلُ خمسين. ونصُّها ونسخُها على الويب'], 'procedures_count' => $i, 'exposure' => $obj(['known' => ['type' => 'object', 'additionalProperties' => $s, 'description' => 'لكلِّ عملةٍ مجموعُها وحدَها'], 'unknown' => $i, 'note' => $sN + ['description' => 'ما يلزم أن يُقال مع المجموع: لمن لا يعرف أيُّ الأخطار أُغلق']]), 'followup' => ['allOf' => [$follow], 'nullable' => true]]),
                ['403', '404'], ['params' => [$qp('company', 'string', 'معرّفُ الشركة'), $qp('state', 'string', implode(' · ', array_keys(DutyJudge::STATES))), $qp('page', 'integer', 'الصفحة (٥٠)')]]),
            'mobile.ops.compliance.filings' => ['ok' => $obj(['data' => $arr($ref('OpsFiling')), 'total' => $i, 'page' => $i, 'last_page' => $i, 'meta' => $obj(['page' => $i, 'per' => $i, 'total' => $i, 'last_page' => $i, 'has_more' => $b]), 'request_id' => $sN])]
                + $op('ما يُقدَّم للجهات عن كلِّ فترة: بقول من، ومن اعتمده، وإيصالُه. للقراءة، ولا يُرسل النظامُ شيئاً إلى جهة', [], ['403', '404'], ['params' => [$qp('company', 'string', 'معرّفُ الشركة'), $qp('page', 'integer', 'الصفحة (٥٠)')]]),
            'mobile.ops.compliance.risks' => ['ok' => $obj(['data' => $arr($ref('OpsRisk')), 'total' => $i, 'page' => $i, 'last_page' => $i, 'meta' => $obj(['page' => $i, 'per' => $i, 'total' => $i, 'last_page' => $i, 'has_more' => $b]), 'request_id' => $sN])]
                + $op('المخاطرُ المفتوحةُ كلُّها بصفحات، الأعلى درجةً أوّلاً. ومن حُجبت عنه الحالةُ يقرأ المفتوحَ والمغلق (`closed: null`)', [], ['403', '404'], ['params' => [$qp('company', 'string', 'معرّفُ الشركة'), $qp('page', 'integer', 'الصفحة (٥٠)')]]),
            'mobile.ops.compliance.record' => $op("التزامٌ أو خطرٌ واحدٌ بحكمه وأدلّته، ولو أُغلق الخطر. `module` = {$modules}", $ref('OpsDutyRecord'), ['403', '404']),
            'mobile.ops.compliance.evidence' => $op('إسنادُ ملفٍّ دليلاً بتاريخه وسريانه (Idempotency). و`next_due` ينقل موعدَ الالتزام لمن يملك تعديلَه', $ref('OpsDutyRecord'), ['403', '404', '413', '422'],
                ['okStatus' => '201', 'bodyRequired' => true, 'bodyType' => 'multipart/form-data', 'params' => ['Idempotency-Key'], 'body' => $obj(['file' => ['type' => 'string', 'format' => 'binary'], 'issued_at' => $sN, 'valid_until' => $sN, 'note' => $sN, 'next_due' => $sN]) + ['required' => ['file']]]),
            'mobile.ops.compliance.evidence_link' => $op('إسنادُ سجلٍّ في النظام دليلاً بدل ملفّ (Idempotency)، من الوحدات التي في `linkable`. وتكرارُه لا يمحو تاريخاً، وتبديلُ تاريخِ ما هو مسنَدٌ لمن له سحبُه (٤٠٣ لغيره) وبقيدِ تدقيق', $ref('OpsDutyRecord'), ['403', '404', '422'],
                ['okStatus' => '201', 'bodyRequired' => true, 'params' => ['Idempotency-Key'], 'body' => $obj(['link' => $s + ['description' => '`m/{module}/{id}` أو رابطُ صفحة السجلّ كاملاً'], 'seen_on' => $sN + ['description' => 'تاريخُه، لما لا تاريخَ له في سجلّه. وما يخالف تاريخَه المسجَّل ٤٢٢، ويُترك فارغاً لما له تاريخ'], 'valid_until' => $sN]) + ['required' => ['link']]]),
            'mobile.ops.compliance.evidence_withdraw' => $op('سحبُ دليلٍ (Idempotency): لمن أسنده أو من يعدّل السجلّ. ويبقى الملفُّ في مرفقات السجلّ. و٤٢٢ لآخر دليلٍ يقوم عليه خطرٌ مغلق', $ref('OpsDutyRecord'), ['403', '404', '422'], ['params' => ['Idempotency-Key']]),
            'mobile.ops.duties.followup' => $op('مهمّةٌ واحدةٌ لما تأخّر بقرار إنسان، والإعادةُ تعيد المهمّةَ نفسَها. `what` = compliance · continuity', ['allOf' => [$obj(['created' => $b]), $follow]], ['403', '404', '422'], ['okAlso' => '201', 'bodyRequired' => true, 'body' => $obj($body) + ['required' => ['company']]]),
            'mobile.ops.duties.followup_reject' => $op('رفضُ الاقتراح بسببه، ولا يعود للحالات نفسِها', $obj(['rejected' => $b]), ['403', '404', '422'], ['bodyRequired' => true, 'body' => $obj(['company' => $s, 'reason' => $s]) + ['required' => ['company', 'reason']]]),
            'mobile.ops.continuity' => $op('خططُ الاستمرارية: زمنُ التعافي وما تعتمد عليه وآخرُ تمرين. وما لم يُتمرَّن في مدّته متأخّر', $obj(['companies' => $list, 'company' => $s, 'items' => $arr($ref('OpsContinuityPlan')), 'followup' => $follow]), ['403', '404'],
                ['params' => [$qp('company', 'string', 'معرّفُ الشركة')]]),
            'mobile.ops.continuity.show' => $op('خطّةٌ وتمارينُها، وخياراتُ تسجيل تمرين', $ref('OpsPlanRecord'), ['404']),
            'mobile.ops.continuity.exercise' => $op('نتيجةُ تمرينٍ وما كشفه (Idempotency)، ومهمّتُه إن طُلبت', ['allOf' => [$obj(['exercise_id' => $s, 'task_id' => $sN]), $ref('OpsPlanRecord')]], ['403', '404', '422'],
                ['okStatus' => '201', 'bodyRequired' => true, 'params' => ['Idempotency-Key'], 'body' => $obj(['day' => $s, 'kind' => ['type' => 'string', 'enum' => array_keys(PlanBook::KINDS)], 'outcome' => ['type' => 'string', 'enum' => array_keys(PlanBook::OUTCOMES)], 'took_minutes' => $iN, 'found' => $sN,
                    'open_task' => $b, 'assignee_id' => $sN, 'task_due' => $sN]) + ['required' => ['day', 'kind', 'outcome']]]),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: array<string, mixed>, 5: \Closure, 6: \Closure} */
    private static function shapes(): array
    {
        return [['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'boolean'], ['type' => 'integer'], ['type' => 'integer', 'nullable' => true], fn (array $p) => ['type' => 'object', 'properties' => $p], fn (array $x) => ['type' => 'array', 'items' => $x]];
    }
}
