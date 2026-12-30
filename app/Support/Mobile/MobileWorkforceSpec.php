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
            'OpsWorkforceHold' => $obj(['id' => $s, 'scope' => ['type' => 'string', 'enum' => array_keys(HoldBook::SCOPES)], 'scope_label' => $s, 'company_id' => $sN, 'company' => $sN, 'why' => $s, 'at' => $sN, 'by' => $sN, 'can_lift' => $b]),
            'OpsWorkforceRun' => $obj($brief),
            'OpsWorkforceRound' => $obj($brief + ['deployment' => $obj(['id' => $s, 'name' => $s, 'role_label' => $s]) + $null, 'note' => $sN + ['description' => 'سببُ الإعادة لمن تُفتح له المسودةُ التي أُعيدت وحدَه'], 'figures_until' => $sN + ['description' => 'الأرقامُ حتى هذا اليوم'],
                'followup' => $obj(['title' => $s, 'why' => $s, 'state' => $s, 'state_label' => $s, 'task_id' => $sN]) + $null, 'draft' => $sN, 'caveat' => $sN + ['description' => 'يُعرض مع المسودة دائماً'],
                'hidden' => $b + ['description' => 'له مسودةٌ لا يرى القارئُ مصادرَها'], 'sources' => $arr($obj(['n' => $i, 'label' => $s])), 'decided_by' => $sN, 'decision_note' => $sN,
                'cost' => $obj(['spent' => $s] + $cost) + $null, 'can_decide' => $b, 'can_return' => $b, 'can_restart' => $b]),
            'OpsWorkforceEmployee' => $obj(['id' => $s, 'name' => $s, 'role' => $s, 'role_label' => $s, 'about' => $s, 'company' => $who, 'responsible' => $who + $null, 'state' => ['type' => 'string', 'enum' => array_keys(Staff::STATES)], 'state_label' => $s,
                'level' => $i + $null, 'level_label' => $sN, 'hold' => ['allOf' => [['$ref' => '#/components/schemas/OpsWorkforceHold']]] + $null, 'stopped_why' => $sN, 'now' => ['allOf' => [['$ref' => '#/components/schemas/OpsWorkforceRun']]] + $null,
                'queued' => $i, 'waiting' => $i, 'draft_terms' => $obj(['id' => $s, 'number' => $i, 'can_decide' => $b]) + $null, 'cost' => $obj(['month' => $s, 'total' => $s, 'cap' => $sN] + $cost) + $null,
                'can' => $obj(['give' => $b, 'hold' => $b, 'manage' => $b])]),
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
        $not = $sN + ['description' => 'سببُ توقّفهم جميعاً (نموذجٌ غير جاهز)، أو null'];
        $null = ['nullable' => true];

        return [
            'mobile.ops.workforce' => $op('الموظفون الرقميون: من هم ومن المسؤول وماذا يعملون الآن وكلفتُهم، وما ينتظر قرار القارئ، والإيقافاتُ القائمة',
                $obj(['employees' => $arr($ref('OpsWorkforceEmployee')), 'waiting' => $arr($obj(['kind' => ['type' => 'string', 'enum' => ['terms', 'review', 'blocked']], 'label' => $s, 'deployment_id' => $s, 'name' => $s, 'run_id' => $sN, 'task_id' => $sN, 'title' => $sN, 'why' => $sN])),
                    'holds' => $arr($ref('OpsWorkforceHold')), 'can_stop' => $arr($obj(['scope' => $s, 'company_id' => $sN, 'label' => $s])), 'off' => $arr($s) + ['description' => 'شركاتٌ أُطفئت لها القدرة'], 'not_working' => $not]), ['403', '404']),
            'mobile.ops.workforce.show' => $op('موظفٌ رقميٌّ وشروطُه السارية وآخرُ عمله. الشروطُ تُكتب وتُعتمد على الويب', $obj(['employee' => $ref('OpsWorkforceEmployee'), 'terms' => ['allOf' => [$ref('OpsWorkforceTerms')], 'nullable' => true], 'not_working' => $not, 'runs' => $arr($ref('OpsWorkforceRun'))])),
            'mobile.ops.workforce.task' => $op('جولاتُ الموظف الرقمي على مهمّةٍ يراها القارئ، الأحدثُ أوّلاً', $obj(['task' => $obj(['id' => $s, 'title' => $s, 'status' => $s, 'digital' => $b + $null + ['description' => 'أهي بيد موظفٍ رقميّ؟ null: مسؤولُ المهمّة محجوبٌ عن الدور']]),
                'rounds' => $arr($ref('OpsWorkforceRound')) + ['description' => 'ومن حُجب عنه مسؤولُ المهمّة فله ما ينتظر قرارَه وحدَه']]), ['404']),
            'mobile.ops.workforce.hold' => $op('إيقافُ موظفٍ رقميٍّ أو شركةٍ أو الكل. يمنع الخطوةَ التالية من عملٍ بدأ قبله', $obj(['hold' => $ref('OpsWorkforceHold')]), ['403', '404', '422'],
                $body(['scope' => ['type' => 'string', 'enum' => array_keys(HoldBook::SCOPES)], 'deployment' => $sN, 'company' => $sN, 'why' => $s], ['scope', 'why'])),
            'mobile.ops.workforce.lift' => $op('رفعُ إيقاف: يُكمل ما وقف من مكانه', $obj(['lifted' => $b]), ['403', '404', '422'], $body(['why' => $s], ['why'])),
            'mobile.ops.workforce.accept' => $op('قبولُ المسودة: تكتمل مهمّتُها. لا يُرسل ولا يُنشر شيء', $obj(['round' => $ref('OpsWorkforceRound')]), ['403', '404', '422']),
            'mobile.ops.workforce.return' => $op('إعادةُ المسودة بسبب: جولةٌ جديدةٌ تحمله', $obj(['round' => $ref('OpsWorkforceRound')]), ['403', '404', '422'], $body(['why' => $s], ['why'])),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: \Closure, 5: \Closure} */
    private static function shapes(): array
    {
        return [['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'boolean'], ['type' => 'integer'], fn (array $p) => ['type' => 'object', 'properties' => $p], fn (array $x) => ['type' => 'array', 'items' => $x]];
    }
}
