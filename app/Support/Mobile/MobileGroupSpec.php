<?php

namespace App\Support\Mobile;

use App\Models\Group\GroupRun;

/** وصفاتُ OpenAPI لمجموعات الشركات تحت `ops/groups` — تُضمّ عبر `MobileOperationsSpec` (وصفٌ لا تخويل) */
final class MobileGroupSpec
{
    /** @return array<string, mixed> */
    public static function schemas(): array
    {
        [$s, $sN, $b, $obj, $arr] = self::shapes();
        $line = $obj(['level' => ['type' => 'string', 'enum' => ['heading', 'line', 'total', 'part']], 'label' => $s, 'total' => $sN + ['description' => 'نصٌّ عشريّ، وnull = عنوانٌ أو غيرُ معلوم'], 'cells' => $arr($sN) + ['description' => 'بترتيب `columns`']]);

        return ['OpsGroupRun' => $obj(['id' => $s, 'group' => $s, 'from' => $s, 'to' => $s, 'state' => ['type' => 'string', 'enum' => array_keys(GroupRun::STATES)], 'label' => $s, 'replaced' => $b + ['description' => 'اعتُمدت بعدها قوائمُ للفترة نفسِها'],
            'prepared_at' => $sN, 'decided_at' => $sN, 'mine' => $b + ['description' => 'تنتظر اعتمادَ هذا القارئ']]), 'OpsGroupLine' => $line];
    }

    /** @return array<string, mixed> */
    public static function opMeta(): array
    {
        [$s, $sN, , $obj, $arr] = self::shapes();
        $ref = fn (string $n) => ['$ref' => '#/components/schemas/' . $n];
        $op = fn (string $sum, array $ok) => ['tag' => 'operations', 'summary' => $sum, 'errors' => ['403', '404'], 'params' => [], 'ok' => ['type' => 'object', 'properties' => ['data' => $obj($ok), 'request_id' => $sN]]];

        return [
            'mobile.ops.groups' => $op('قوائمُ مجموعات الشركات التي يصل القارئُ إلى كلِّ أعضائها، والأحدثُ فترةً أوّلاً', ['runs' => $arr($ref('OpsGroupRun')), 'waiting' => ['type' => 'integer', 'description' => 'ما ينتظر اعتمادَه']]),
            'mobile.ops.groups.run' => $op('قوائمُ مجموعةٍ كما جُمِّدت. والاعتمادُ من الويب', ['run' => $ref('OpsGroupRun'), 'currency' => $s, 'columns' => $arr($s), 'income' => $arr($ref('OpsGroupLine')), 'balance' => $arr($ref('OpsGroupLine')),
                'between' => $arr($obj(['what' => ['type' => 'string', 'enum' => ['owed', 'trade']], 'a' => $s, 'b' => $s, 'removed' => $s, 'unmatched' => $s + ['description' => 'باقٍ في المجموع ولم يُستبعد']])),
                'notes' => $arr($s) + ['description' => 'ما يُقرأ معها ولا يمنع اكتمالَها، كشهرٍ بلا سعر'], 'changes' => $arr($s) + ['description' => 'ما تبدّل تحتها منذ أُعدّت'], 'note' => $sN, 'reason' => $sN, 'prepared_by' => $s, 'decided_by' => $sN, 'why' => $sN + ['description' => 'لماذا لا يعتمدها هذا القارئ']]),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: \Closure, 4: \Closure} */
    private static function shapes(): array
    {
        return [['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'boolean'], fn (array $p) => ['type' => 'object', 'properties' => $p], fn (array $x) => ['type' => 'array', 'items' => $x]];
    }
}
