<?php

namespace App\Support\Mobile;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Manifest\ManifestCheck;
use App\Support\Connect\Registry\Connector;
use App\Support\Connect\Runs\AccountState;
use App\Support\Connect\Shown\Connected;
use App\Support\Connect\Shown\Steps;
use App\Support\Fabric\Contracts\Covered;

/** وصفاتُ OpenAPI لمسارات `ops/connect*` — تُضمّ عبر `MobileOperationsSpec` (وصفٌ لا تخويل). ما لا يُعرف `null` بسببه، ولا سرَّ في شيءٍ منها */
final class MobileConnectSpec
{
    /** @return array<string, mixed> */
    public static function schemas(): array
    {
        [$s, $sN, $b, $i, $iN, $at, $obj, $arr, $word] = self::shapes();
        $named = $obj(['id' => $s, 'name' => $s]);

        return [
            'OpsConnected' => $obj(['account_id' => $sN + ['description' => '`null` = حسابُ شركةٍ أخرى أُسند منه مصدرٌ إلى هذه'], 'company' => $named, 'name' => $s, 'provider' => $word(), 'area' => $word([...ManifestCheck::AREAS, 'file', 'other']),
                'state' => $word(Connected::STATES), 'why' => $word([], true), 'next' => $word([], true), 'needs_somebody' => $b, 'sources' => $arr($named),
                'complete_from' => $sN + ['description' => 'أوّلُ يومٍ مكتمل، و`null` مع `complete_until` = من أوّل ما عند المزوّد'], 'complete_until' => $at + ['description' => 'إلى أين قُرئ كلُّ ما يُقرأ كاملاً، و`null` = لم يكتمل بعد'], 'last_whole_at' => $at,
                'missing' => $arr($obj(['code' => ['type' => 'string', 'enum' => ['never', 'holes', 'late', 'halted', 'kept_aside']], 'label' => $s, 'count' => $i])), 'right_ends_at' => $at]),
            'OpsConnectStop' => $obj(['id' => $i, 'what' => $s, 'company' => $sN, 'is_for_all' => $b, 'why' => $sN + ['description' => 'إيقافُ التنصيب كلِّه: السببُ ومن أوقفه للمالك وحدَه'], 'by' => $sN, 'since' => $at, 'until' => $at]),
            'OpsConnector' => $obj(['key' => $s, 'name' => $s, 'state' => $word(Connector::STATES), 'why' => $sN, 'can_be_connected' => $b, 'by_file' => $arr($s), 'datasets' => $arr($obj(['code' => $s, 'label' => $s, 'every' => $s, 'new_by' => $s, 'goes_back' => $s]))]),
            'OpsConnectAccount' => $obj(['id' => $s, 'name' => $s, 'company' => $named, 'provider' => $word(), 'state' => $word(ConnectAccount::STATES), 'state_why' => $sN, 'may_manage' => $b + ['description' => 'الإدارةُ على الويب'],
                'health' => $obj(['state' => $word(AccountState::STATES), 'why' => $word([], true), 'next' => $word([], true), 'answered_at' => $at, 'whole_at' => $at, 'failing_since' => $at, 'resting_until' => $at, 'right_ends_at' => $at, 'streams' => $i, 'well' => $i, 'asked_today' => $iN, 'a_day' => $iN]) + ['nullable' => true],
                'steps' => $arr($obj(['key' => $s, 'state' => ['type' => 'string', 'enum' => [Steps::DONE, Steps::NOW, Steps::WAITS, Steps::LATER]], 'title' => $s, 'says' => $s])), 'now' => $sN,
                'sources' => $arr($obj(['id' => $sN + ['description' => '`null` = لشركةٍ لا يراها القارئ'], 'name' => $s, 'kind' => $s, 'is_given' => $b, 'company' => $sN, 'held_back' => $sN])),
                'rights' => $arr($obj(['name' => $s, 'is_there' => $b, 'is_over' => $b, 'ends_soon' => $b, 'until' => $at])), 'refused' => $arr($obj(['source_id' => $s, 'source' => $s, 'dataset' => $s, 'why' => $s, 'count' => $i])), 'gaps' => $arr($s),
                'confirmed' => $arr($obj(['kind' => $s, 'dataset' => $s, 'rows' => $i, 'at' => $at, 'by' => $sN])), 'changes' => $arr($obj(['what' => $s, 'why' => $sN, 'at' => $at, 'by' => $sN]))]),
            'OpsConnectSource' => $obj(['id' => $s, 'name' => $s, 'kind' => $s, 'state' => $word([ConnectSource::FOUND, ConnectSource::GIVEN, ConnectSource::ENDED]), 'company' => $named + ['nullable' => true], 'account' => $named + ['nullable' => true], 'zone' => $sN, 'currency' => $sN, 'why_not_read' => $sN,
                'streams' => $arr($obj(['dataset' => $word(), 'is_on' => $b, 'every' => $sN, 'from_day' => $sN, 'next_at' => $at, 'why' => $sN, 'untold' => $arr($s) + ['description' => 'حقولٌ لا يقولها المزوّد: مجهولةٌ لا صفر'],
                    'covered' => $obj(['state' => $word(Covered::STATES), 'from' => $at, 'to' => $at, 'is_from_the_beginning' => $b, 'holes' => $arr($obj(['from' => $sN, 'to' => $sN])), 'kept_aside' => $i, 'asked_at' => $at, 'whole_at' => $at]) + ['nullable' => true]])),
                'runs' => $arr($obj(['id' => $s, 'dataset' => $s, 'mode' => $s, 'state' => $word([ConnectRun::QUEUED, ConnectRun::RUNNING, ConnectRun::WHOLE, ConnectRun::PARTIAL, ConnectRun::FAILED, ConnectRun::STOPPED]), 'why' => $sN, 'by' => $sN + ['description' => '`null` = طلبها الموعد'], 'at' => $at, 'ended_at' => $at, 'pages' => $i, 'seen' => $i, 'fresh' => $i, 'changed' => $i, 'gone' => $i, 'refused' => $i])),
                'refused' => $arr($obj(['id' => $i, 'dataset' => $s, 'key' => $sN, 'field' => $sN, 'why' => $s, 'times' => $i, 'last_at' => $at])), 'refused_count' => $i]),
        ];
    }

    /** @return array<string, mixed> */
    public static function opMeta(): array
    {
        [$s, $sN, , $i, , , $obj, $arr, $word] = self::shapes();
        $ref = static fn (string $n): array => ['$ref' => '#/components/schemas/' . $n];
        $op = static fn (string $sum, array $ok, array $more = []): array => ['tag' => 'operations', 'summary' => $sum, 'errors' => ['403', '404'], 'ok' => ['type' => 'object', 'properties' => ['data' => $ok, 'request_id' => $sN]]] + $more;

        return [
            'mobile.ops.connect' => $op('ما يُقرأ من مصادر شركاتي وحالُه، وما ينتظر شخصاً أوّلاً، وما أُوقف. و`reason` حين لم تُفعَّل القدرةُ لأيِّ شركة. ربطُ الحسابات على الويب',
                $obj(['companies' => $arr($obj(['key' => $s, 'label' => $s])), 'company' => $sN, 'reason' => $word(['not_enabled'], true), 'waiting' => $i, 'items' => $arr($ref('OpsConnected')), 'stops' => $arr($ref('OpsConnectStop'))]),
                ['params' => [['name' => 'company', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'معرّفُ الشركة، وبلا قيمةٍ شركاتي كلُّها']]]),
            'mobile.ops.connect.catalogue' => $op('دليلُ المزوّدين بدرجة إثبات كلٍّ منهم، وما يقوله، وما لا يُربط ولماذا. الدرجةُ محسوبةٌ من قراءةٍ وقعت', $obj(['areas' => $arr($obj(['code' => $s, 'label' => $s, 'items' => $arr($ref('OpsConnector'))]))])),
            'mobile.ops.connect.account' => $op('حسابٌ واحد: كيف يُقرأ، وما بقي ليُقرأ، ومصادرُه، وما رُدّ ولماذا، وما لا يقوله مزوّدُه، وما تغيّر فيه. ومن صلاحيته أنّها موجودةٌ وإلى متى', $ref('OpsConnectAccount')),
            'mobile.ops.connect.source' => $op('مصدرٌ واحد: ما يُقرأ منه وإلى أين بلغ وما ينقصه، والقراءاتُ الأخيرة، وما لم يُدخَل ولماذا', $ref('OpsConnectSource')),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: array<string, mixed>, 5: array<string, mixed>, 6: \Closure, 7: \Closure, 8: \Closure} */
    private static function shapes(): array
    {
        $obj = static fn (array $p): array => ['type' => 'object', 'properties' => $p];

        return [
            ['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'boolean'], ['type' => 'integer'], ['type' => 'integer', 'nullable' => true], ['type' => 'string', 'format' => 'date-time', 'nullable' => true], $obj, static fn (array $x): array => ['type' => 'array', 'items' => $x],
            static fn (array $of = [], bool $isNull = false): array => $obj(['code' => ['type' => 'string'] + ($of === [] ? [] : ['enum' => array_values(array_unique($of))]), 'label' => ['type' => 'string']]) + ($isNull ? ['nullable' => true] : []),
        ];
    }
}
