<?php

namespace App\Support\Mobile;

use App\Models\AiRun;
use App\Support\Ai\Workforce\HoldBook;
use App\Support\Ai\Workforce\Staff;

/** وصفاتُ OpenAPI لمسارات `ops/workforce*` — تُضمّ عبر `MobileOperationsSpec` (وصفٌ لا تخويل). الكلفةُ نصٌّ عشريّ، وغيابُها `null` لمن لا يراها */
final class MobileWorkforceSpec
{
    /** @return array<string, mixed> */
    public static function schemas(): array
    {
        [$s, $sN, $b, $i, $obj, $arr] = self::shapes();
        $who = $obj(['id' => $s, 'name' => $s]);
        $null = ['nullable' => true];
        $state = ['type' => 'string', 'enum' => array_keys(AiRun::STATES)];
        $brief = ['id' => $s, 'task_id' => $sN + ['description' => 'null إن كانت المهمّة خارج ما يراه القارئ، أو حُجب عنه مسؤولُها'], 'task' => $sN, 'round' => $i, 'state' => $state, 'state_label' => $s, 'why' => $sN, 'by_itself' => $b, 'at' => $sN];
        $cost = ['unknown' => $i + ['description' => 'نداءاتٌ كلفتُها غيرُ معلومة، ولم تُجمع صفراً'], 'currency' => $s];

        return [
            'OpsWorkforceHold' => $obj(['id' => $s, 'scope' => ['type' => 'string', 'enum' => array_keys(HoldBook::SCOPES)], 'scope_label' => $s, 'company_id' => $sN, 'company' => $sN, 'office' => $sN + ['description' => 'اسمُ المكتب الموقوف'], 'why' => $s, 'at' => $sN, 'by' => $sN, 'can_lift' => $b]),
            'OpsWorkforceRun' => $obj($brief),
            'OpsWorkforceRound' => $obj($brief + ['fault' => $sN + ['description' => 'نوعُ العيب في ما أُعيد'], 'review' => $obj(['needed' => $b, 'verdict' => $sN + ['description' => 'ok أو faults'], 'verdict_label' => $sN, 'fault' => $sN, 'note' => $sN, 'by' => $sN, 'can' => $b + ['description' => 'للقارئ أن يراجعها'], 'waits' => $sN + ['description' => 'لماذا لا تُقبل قبل المراجعة']]) + $null, 'deployment' => $obj(['id' => $s, 'name' => $s, 'role_label' => $s]) + $null, 'note' => $sN + ['description' => 'سببُ الإعادة لمن تُفتح له المسودةُ التي أُعيدت وحدَه'], 'figures_until' => $sN + ['description' => 'الأرقامُ حتى هذا اليوم'],
                'followup' => $obj(['title' => $s, 'why' => $s, 'state' => $s + ['description' => 'open · applied · rejected · superseded · expired'], 'state_label' => $s, 'task_id' => $sN + ['description' => 'المهمّةُ التي فُتحت، لمن يراها'], 'can_decide' => $b + ['description' => 'ينتظر حكماً يملكه القارئ']]) + $null, 'draft' => $sN, 'caveat' => $sN + ['description' => 'يُعرض مع المسودة دائماً'],
                'hidden' => $b + ['description' => 'له مسودةٌ لا يرى القارئُ مصادرَها'], 'sources' => $arr($obj(['n' => $i, 'label' => $s])), 'decided_by' => $sN, 'decision_note' => $sN,
                'cost' => $obj(['spent' => $s] + $cost) + $null, 'can_decide' => $b, 'can_return' => $b, 'can_restart' => $b]),
            'OpsWorkforceEmployee' => $obj(['id' => $s, 'name' => $s, 'role' => $s, 'role_label' => $s, 'about' => $s, 'company' => $who, 'office' => $who + $null, 'responsible' => $who + $null, 'state' => ['type' => 'string', 'enum' => array_keys(Staff::STATES)], 'state_label' => $s,
                'level' => $i + $null, 'level_label' => $sN, 'hold' => ['allOf' => [['$ref' => '#/components/schemas/OpsWorkforceHold']]] + $null, 'stopped_why' => $sN, 'now' => ['allOf' => [['$ref' => '#/components/schemas/OpsWorkforceRun']]] + $null,
                'queued' => $i, 'waiting' => $i, 'draft_terms' => $obj(['id' => $s, 'number' => $i, 'can_decide' => $b]) + $null, 'cost' => $obj(['month' => $s, 'total' => $s, 'cap' => $sN, 'month_unknown' => $i + ['description' => 'نداءاتُ هذا الشهر المجهولةُ كلفتُها: و`month` حدٌّ أدنى إن زادت على صفر']] + $cost) + $null,
                'can' => $obj(['give' => $b, 'hold' => $b, 'manage' => $b])]),
            'OpsWorkforceWork' => $obj(['task' => $obj(['id' => $s, 'title' => $s, 'status' => $s, 'digital' => $b + $null + ['description' => 'أهي بيد موظفٍ رقميّ؟ null: مسؤولُ المهمّة محجوبٌ عن الدور']]),
                'rounds' => $arr(['$ref' => '#/components/schemas/OpsWorkforceRound']) + ['description' => 'الأحدثُ أوّلاً. ومن حُجب عنه مسؤولُ المهمّة فله ما ينتظر قرارَه وحدَه'],
                'can_take' => $b + ['description' => 'للقارئ أن يسحبها من الموظف الرقمي'], 'give_to' => $arr($who) + ['description' => 'من يُسندها إليهم القارئ، وفارغةٌ لمهمّةٍ لها مسؤول']]),
            'OpsWorkforceRow' => $obj(['run_id' => $sN + ['description' => 'null لدورةٍ لم تبدأ'], 'deployment_id' => $s, 'name' => $s, 'task_id' => $sN + ['description' => 'null لمن لا يرى المهمّة'], 'title' => $sN, 'state' => $s, 'state_label' => $s, 'why' => $sN, 'at' => $sN]),
            'OpsWorkforcePlan' => $obj(['plan' => $obj(['id' => $s, 'request' => $sN, 'company' => $who, 'asked_by' => $s, 'at' => $sN, 'state' => ['type' => 'string', 'enum' => array_keys(\App\Support\Ai\Workforce\Plans::STATES)], 'state_label' => $s,
                'playbook' => $obj(['key' => $s, 'title' => $s, 'for' => $s, 'chosen_by' => $sN]) + $null, 'among' => $arr($obj(['key' => $s, 'title' => $s])) + ['description' => 'كتيّباتٌ يشبهها الطلبُ بالتساوي، ليختار القارئ'], 'never' => $arr($s) + ['description' => 'ما في الطلب ممّا لا يفعله موظفٌ رقميّ'],
                'steps' => $arr($obj(['title' => $s, 'skill' => $s, 'optional' => $b, 'name' => $sN + ['description' => 'من يأخذها، وnull إن لم يأخذها أحد'], 'name_hidden' => $b + ['description' => 'يأخذها من لا يرى القارئُ اسمَه'], 'why' => $sN, 'task_id' => $sN, 'round' => ['allOf' => [['$ref' => '#/components/schemas/OpsWorkforceRound']]] + $null])),
                'accepted' => $i, 'taken' => $i, 'seal' => $sN + ['description' => 'بصمةُ ما عُرض، تُرسل مع `give`'], 'why_not' => $sN, 'can' => $obj(['change' => $b, 'give' => $b, 'ask_model' => $b])]),
                'playbooks' => $arr($obj(['key' => $s, 'title' => $s])), 'needs_project' => $b, 'projects' => $arr($who)]),
            'OpsWorkforceTerms' => $obj(['id' => $s, 'number' => $i, 'state' => $s, 'responsible' => $who, 'skills' => $arr($obj(['key' => $s, 'label' => $s])), 'level' => $i, 'level_label' => $s, 'cadence' => $sN, 'cadence_label' => $sN,
                'run_cap' => $s, 'month_cap' => $s, 'instructions' => $sN, 'seal' => $sN + ['description' => 'بصمةُ مسودةٍ تنتظر، يرسلها من يعتمدها'], 'written_by' => $sN, 'decided_by' => $sN, 'decided_at' => $sN, 'note' => $sN]),
        ];
    }

    /** @return array<string, mixed> */
    public static function opMeta(): array
    {
        [$s, $sN, $b, $i, $obj, $arr] = self::shapes();
        $ref = fn (string $n) => ['$ref' => '#/components/schemas/' . $n];
        $op = fn (string $sum, array $ok, array $err = ['403', '404'], array $more = []) => ['tag' => 'operations', 'summary' => $sum, 'ok' => ['type' => 'object', 'properties' => ['data' => $ok, 'request_id' => $sN]], 'errors' => $err] + $more;
        $body = fn (array $p, array $req) => ['bodyRequired' => true, 'body' => $obj($p) + ['required' => $req]];
        $who = $obj(['id' => $s, 'name' => $s]);
        $not = $sN + ['description' => 'سببُ توقّفهم جميعاً (نموذجٌ غير جاهز)، أو null'];
        $null = ['nullable' => true];
        $once = ['params' => ['Idempotency-Key']];
        $voices = $obj(['voices' => $arr($obj(['id' => $s, 'name' => $sN, 'at' => $s, 'case_round' => $i + $null + ['description' => 'جولةُ القرار التي سُئل عنها'], 'round' => $ref('OpsWorkforceRound'),
            'lines' => $arr($obj(['text' => $s, 'key' => $s, 'adopted' => $b, 'bare' => $b + ['description' => 'قولٌ بلا مصدر']]) + ['description' => 'ما اقترحه لاجتماع، لمن يملك إقرارَه']), 'long' => $i + ['description' => 'سطورٌ أطولُ من أن تُقرّ'],
            'question' => $sN + ['description' => 'ما سُئل عنه بعينه'], 'changed' => $b + ['description' => 'سُحب دليلٌ بُني عليه الرأي']])), 'who' => $arr($who), 'projects' => $arr($who), 'needs_project' => $b, 'why' => $sN]);

        return [
            'mobile.ops.workforce' => $op('الموظفون الرقميون: من هم ومن المسؤول وماذا يعملون الآن وكلفتُهم، وما ينتظر قرار القارئ، والإيقافاتُ القائمة',
                $obj(['employees' => $arr($ref('OpsWorkforceEmployee')), 'offices' => $arr($obj(['id' => $s, 'name' => $s, 'about' => $sN, 'company' => $who, 'responsible' => $who, 'not_working' => $sN + ['description' => 'لماذا لا يعمل من في المكتب'], 'needs_review' => $b + ['description' => 'لا تُقبل مسوداتُه بلا مراجعةٍ مستقلة'], 'employees' => $i, 'can' => $obj(['stop' => $b, 'manage' => $b])])), 'plans' => $arr($obj(['id' => $s, 'request' => $sN, 'title' => $sN, 'state' => $s, 'state_label' => $s, 'at' => $sN])), 'plan_in' => $arr($who) + ['description' => 'شركاتٌ له أن يطلب فيها عملاً كاملاً'], 'waiting' => $arr($obj(['kind' => ['type' => 'string', 'enum' => ['terms', 'check', 'review', 'blocked'], 'description' => '`check` مسودةٌ تنتظر مراجعةً مستقلةً من القارئ'], 'label' => $s, 'deployment_id' => $s, 'name' => $s, 'run_id' => $sN, 'task_id' => $sN, 'title' => $sN, 'why' => $sN])),
                    'holds' => $arr($ref('OpsWorkforceHold')), 'can_stop' => $arr($obj(['scope' => $s, 'company_id' => $sN, 'label' => $s])), 'off' => $arr($s) + ['description' => 'شركاتٌ أُطفئت لها القدرة'], 'not_working' => $not]), ['403', '404']),
            'mobile.ops.workforce.show' => $op('موظفٌ رقميٌّ وشروطُه السارية وما ينتظر الاعتمادَ منها وآخرُ عمله. الشروطُ تُكتب على الويب', $obj(['employee' => $ref('OpsWorkforceEmployee'), 'terms' => ['allOf' => [$ref('OpsWorkforceTerms')], 'nullable' => true],
                'draft' => ['allOf' => [$ref('OpsWorkforceTerms'), $obj(['can_decide' => $b, 'why_not' => $sN + ['description' => 'لماذا لا يعتمدها هذا القارئ']])], 'nullable' => true, 'description' => 'شروطٌ تنتظر الاعتماد'],
                'give' => $obj(['needs_project' => $b, 'projects' => $arr($obj(['id' => $s, 'name' => $s]))]) + $null + ['description' => 'خياراتُ إسناد عملٍ جديد، وnull لمن لا يُسند إليه الآن'], 'not_working' => $not, 'runs' => $arr($ref('OpsWorkforceRun')),
                'quality' => $obj(['days' => $i, 'decided' => $i, 'first' => $i + $null + ['description' => 'نسبةُ ما قُبل من أوّل مرّة، وnull مع سببها'], 'why' => $sN, 'accepted' => $i, 'returned' => $i, 'faults' => $arr($obj(['label' => $s, 'n' => $i])), 'reviewed' => $i, 'reviewed_ok' => $i]),
                'trial' => $obj(['at' => $sN, 'by' => $sN, 'total' => $i, 'passed' => $i, 'failed' => $arr($obj(['title' => $s, 'saw' => $s])), 'stale' => $b]) + $null + ['description' => 'آخرُ تجربةٍ على التمارين المحفوظة'],
                'mandate' => $obj(['goal' => $sN, 'until' => $sN, 'rounds' => $i + $null, 'used' => $i + $null, 'by' => $sN, 'at' => $sN, 'why_not' => $sN, 'can_write' => $b]) + $null + ['description' => 'تفويضُ المالك لدورٍ لا يعمل بلاه، وnull لغيره']])),
            'mobile.ops.workforce.voices' => $op('آراؤهم في قرارٍ (`decisions`) أو أوراقُهم لاجتماع (`meetings`)، ومن يُسأل الآن. استشاريةٌ لا تغيّر السجلّ', $voices, ['403', '404']),
            'mobile.ops.workforce.voices.ask' => $op('يُسألون معاً أو لا يُسأل أحد، بسقفٍ للجلسة كلِّها يُقسم عليهم', $voices, ['403', '404', '422'],
                $body(['employees' => $arr($s) + ['description' => 'من `who`، وحتى خمسة'], 'cap' => $s + ['description' => 'سقفُ الجلسة بالدولار، نصّاً'], 'question' => $sN, 'project' => $sN], ['employees', 'cap'])),
            'mobile.ops.workforce.voices.adopt' => $op('سطرٌ من ورقةِ اجتماعٍ يقرّه إنسانٌ قراراً باسمه (`lines[].key` كما قُرئ)', $voices, ['403', '404', '422'], $body(['key' => $s], ['key'])),
            'mobile.ops.workforce.mandate_withdraw' => $op('يسحب المالكُ التفويضَ في الحال. يُكتب على الويب', $obj(['mandate' => $obj(['goal' => $sN, 'until' => $sN, 'rounds' => $i + $null, 'used' => $i + $null, 'by' => $sN, 'at' => $sN, 'why_not' => $sN, 'can_write' => $b]) + $null + ['description' => 'تفويضُ المالك لدورٍ لا يعمل بلاه، وnull لغيره']]), ['403', '404', '422'], $body(['why' => $s], ['why'])),
            'mobile.ops.workforce.learning' => $op('مهاراتُهم في شركةٍ (`company`) ومن يعمل بها، والمعرفةُ المعتمدةُ لهم وإلى متى. تُكتب على الويب', $obj(['companies' => $arr($who), 'company' => $sN, 'web_url' => $s + ['description' => 'مسارُ صفحة المهارات على الويب، وفيها الإيقافُ والإعادة'], 'knowledge_web_url' => $s + ['description' => 'مسارُ صفحة المعرفة على الويب، وفيها الاعتمادُ والسحب'],
                'skills' => $arr($obj(['key' => $s, 'label' => $s, 'reads' => $arr($s), 'stopped' => $obj(['why' => $s, 'by' => $sN, 'at' => $sN]) + $null, 'yours' => $b, 'lacks' => $sN, 'used_by' => $arr($who), 'used' => $i, 'empty' => $i, 'last' => $sN])),
                'knowledge' => $arr($obj(['id' => $s, 'article_id' => $s, 'title' => $s, 'office' => $sN, 'until' => $s, 'by' => $sN, 'state' => ['type' => 'string', 'enum' => ['on', 'off']], 'why' => $sN, 'can' => $b, 'renew' => $b + ['description' => 'يستطيع القارئُ اعتمادَها من جديد']]))]), ['403'], ['params' => [['name' => 'company', 'in' => 'query', 'schema' => ['type' => 'string']]]]),
            'mobile.ops.workforce.review' => $op('مراجعةٌ مستقلةٌ لمسودةٍ تنتظر (`review.can`): لا يكتبها من له يدٌ فيها ولا مديرُه ولا تابعُه', $obj(['round' => $ref('OpsWorkforceRound')]), ['403', '404', '422'],
                $body(['verdict' => ['type' => 'string', 'enum' => array_keys(\App\Support\Ai\Workforce\Reviews::VERDICTS)], 'fault' => $sN + ['description' => 'لازمٌ مع faults: ' . implode('، ', array_keys(\App\Support\Ai\Workforce\Reviews::FAULTS))], 'note' => $sN], ['verdict'])),
            'mobile.ops.workforce.terms' => $op('اعتمادُ شروطٍ تنتظر أو رفضُها بسبب، خلف تأكيد الهوية (`details.purpose`)، ولا يُطلب ممّن لا يحسمها (403) ولا على نسخةٍ حُسمت (422). و`seal` بصمةُ ما قُرئ: ما تغيّر بعده 409 `VERSION_CONFLICT`، فتُقرأ ثانيةً',
                $obj(['terms' => $ref('OpsWorkforceTerms'), 'employee' => ['allOf' => [$ref('OpsWorkforceEmployee')], 'nullable' => true, 'description' => 'null إن لم يبقَ للقارئ بابُه بعد الرفض']]), ['403', '404', '409', '422', '428'],
                $body(['decision' => ['type' => 'string', 'enum' => ['approve', 'reject']], 'seal' => $sN + ['description' => 'لازمةٌ للاعتماد'], 'why' => $sN + ['description' => 'لازمٌ للرفض']], ['decision']) + $once),
            'mobile.ops.workforce.day' => $op('ما بيدهم وما ينتظر وما تأخر وما يأتي غداً، وما انتهى إليه يوم (`day`)، وبحثٌ فيهم وفي أعمالهم (`q`)', $obj(['day' => $s, 'today' => $b, 'lists' => ['type' => 'object', 'description' => 'اسمُ القائمة ⇒ ما فيها. وليومٍ مضى accepted وreturned وfailed وحدَها',
                'additionalProperties' => $obj(['label' => $s, 'count' => $i + $null + ['description' => 'عددُ صفوفها، وnull إن حُجب عنه ما تُبنى منه'], 'why' => $sN, 'rows' => $arr($ref('OpsWorkforceRow'))])],
                'found' => $obj(['q' => $s, 'people' => $arr($obj(['id' => $s, 'name' => $s, 'role_label' => $s, 'company' => $s])), 'work' => $arr($ref('OpsWorkforceRow')), 'older' => $b + ['description' => 'بُحث في الأحدث وحدَه']]) + $null]), ['403'], ['params' => [['name' => 'day', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'YYYY-MM-DD، وبلا قيمةٍ اليوم'], ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'حرفان فأكثر']]]),
            'mobile.ops.workforce.plans.show' => $op('طلبٌ وخطتُه ومن يأخذ كلَّ خطوة، ثم مسوداتُها', $ref('OpsWorkforcePlan'), ['403', '404']),
            'mobile.ops.workforce.plans.ask' => $op('طلبٌ يُقسم على عدّة موظفين رقميين. لا يبدأ شيءٌ حتى يُسنده القارئ', $ref('OpsWorkforcePlan'), ['403', '422'], ['okStatus' => '201'] + $body(['company' => $s, 'request' => $s], ['company', 'request']) + $once),
            'mobile.ops.workforce.plans.do' => $op('`playbook` يختار الكتيّب، و`model` يسأل نموذجاً عنه مرّةً واحدة، و`give` يُسند ما رآه القارئ (`seal`) وما تغيّر بعده 409، و`drop` يتركها', $ref('OpsWorkforcePlan'), ['403', '404', '409', '422'], $body(['playbook' => $sN, 'seal' => $sN, 'project' => $sN], []) + $once),
            'mobile.ops.workforce.task' => $op('جولاتُ الموظف الرقمي على مهمّةٍ يراها القارئ، وما يملكه فيها', $ref('OpsWorkforceWork'), ['404']),
            'mobile.ops.workforce.give' => $op('إسنادُ عملٍ إليه: جديدٌ بـ`title` (و`project` حين يلزم)، أو مهمّةٌ قائمةٌ بلا مسؤولٍ بـ`task`', $ref('OpsWorkforceWork'), ['403', '404', '422'],
                ['okStatus' => '201'] + $body(['title' => $sN, 'what' => $sN, 'due' => $sN, 'project' => $sN, 'task' => $sN, 'cap' => $sN + ['description' => 'سقفُ كلفة هذه المهمّة بالدولار، نصٌّ عشريّ']], []) + $once),
            'mobile.ops.workforce.take' => $op('سحبُ المهمّة من الموظف الرقمي: تعود بلا مسؤول، وتنتهي جولتُه المفتوحة', $ref('OpsWorkforceWork'), ['403', '404', '422'], $once),
            'mobile.ops.workforce.hold' => $op('إيقافُ موظفٍ رقميٍّ أو مكتبٍ أو شركةٍ أو الكل. يمنع الخطوةَ التالية من عملٍ بدأ قبله', $obj(['hold' => $ref('OpsWorkforceHold')]), ['403', '404', '422'],
                ['okStatus' => '201'] + $body(['scope' => ['type' => 'string', 'enum' => array_keys(HoldBook::SCOPES)], 'deployment' => $sN, 'office' => $sN, 'company' => $sN, 'why' => $s], ['scope', 'why'])),
            'mobile.ops.workforce.lift' => $op('رفعُ إيقاف: يُكمل ما وقف من مكانه', $obj(['lifted' => $b]), ['403', '404', '422'], $body(['why' => $s], ['why'])),
            'mobile.ops.workforce.accept' => $op('قبولُ المسودة: تكتمل مهمّتُها. لا يُرسل ولا يُنشر شيء', $obj(['round' => $ref('OpsWorkforceRound')]), ['403', '404', '422']),
            'mobile.ops.workforce.again' => $op('ما توقّف (`can_restart`) يعود إلى الصفّ', $obj(['round' => $ref('OpsWorkforceRound')]), ['403', '404', '422'], $once),
            'mobile.ops.workforce.followup' => $op('اعتمادُ المتابعة المقترحة: تُفتح مهمّتُها باسم من اعتمد. ولا يُحسم به أمرُ المسودة', $obj(['round' => $ref('OpsWorkforceRound')]), ['403', '404', '422'], $once),
            'mobile.ops.workforce.followup_reject' => $op('رفضُ المتابعة المقترحة بسببها، ولا تُقترح ثانيةً لهذه الحال', $obj(['round' => $ref('OpsWorkforceRound')]), ['403', '404', '422'], $body(['reason' => $s], ['reason']) + $once),
            'mobile.ops.workforce.return' => $op('إعادةُ المسودة بسبب: جولةٌ جديدةٌ تحمله', $obj(['round' => $ref('OpsWorkforceRound')]), ['403', '404', '422'], $body(['why' => $s, 'fault' => $sN + ['description' => 'نوعُ العيب: ' . implode('، ', array_keys(\App\Support\Ai\Workforce\Reviews::FAULTS))]], ['why'])),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: \Closure, 5: \Closure} */
    private static function shapes(): array
    {
        return [['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'boolean'], ['type' => 'integer'], fn (array $p) => ['type' => 'object', 'properties' => $p], fn (array $x) => ['type' => 'array', 'items' => $x]];
    }
}
