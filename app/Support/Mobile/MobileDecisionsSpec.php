<?php

namespace App\Support\Mobile;

use App\Support\Insights\Decisions\Criteria;
use App\Support\Insights\Decisions\DecisionCase;
use App\Support\Insights\Decisions\Evidence;

/** وصفاتُ OpenAPI لـ`ops/companies` و`ops/decisions` — تُضمّ عبر `MobileOperationsSpec`. المبالغُ نصوصٌ عشريّة، و`null` مجهولٌ لا صفر */
final class MobileDecisionsSpec
{
    /** @return array<string, mixed> */
    public static function schemas(): array
    {
        [$s, $sN, $i, $b, $obj, $arr] = self::shapes();
        $enum = fn (array $of) => ['type' => 'string', 'enum' => array_keys($of)];
        $or = fn (array $x) => $x + ['nullable' => true];

        return [
            'OpsCompanyFigure' => $obj(['metric' => $s, 'label' => $s, 'state' => $s, 'reason' => $sN, 'currency' => $sN, 'currency_label' => $sN, 'decimals' => $or($i), 'period' => $obj(['from' => $s, 'to' => $s]), 'comparison' => $obj(['mode' => $s, 'from' => $s, 'to' => $s]),
                'current' => $sN, 'previous' => $sN, 'delta' => $sN, 'pct' => $sN, 'direction' => ['type' => 'string', 'enum' => ['up', 'down', 'flat', 'unknown']]]),
            'OpsDecision' => $obj(['id' => $s, 'title' => $s, 'words_hidden' => $b + ['description' => 'حُجب عنه ما كُتب: فالأسبابُ والمقياسُ وأقوالُ الدليل `null`'], 'state' => $enum(DecisionCase::STATES), 'state_label' => $s, 'round' => $i, 'lacks' => $arr($s) + ['description' => 'ما ينقص قبل الاعتماد'],
                'currency' => $sN + ['description' => 'رمزُ ISO، أو ما كُتب إن لم يُعرف رمزُه'], 'currency_label' => $sN, 'cash_available' => $sN, 'says' => $sN + ['description' => 'أيُّ خيارٍ يتقدّم ولماذا، أو لماذا لا يتقدّم أحد'], 'because' => $arr($s), 'sure' => $or($enum(Evidence::LEVELS)), 'ahead' => $sN + ['description' => 'معرّفُ الخيار المتقدّم'], 'chosen' => $sN, 'chosen_why' => $sN,
                'options' => $arr($obj(['id' => $s, 'name' => $s, 'nothing' => $b + ['description' => 'ترك الأمور كما هي: عليه تُقاس البقيّة'], 'gain' => $sN, 'worst' => $sN, 'cash_need' => $sN, 'risk' => $sN,
                    'score' => $sN + ['description' => 'من مئة. و`null`: المعروفُ عنه قليل أو فيه ما يمنعه'], 'low' => $sN, 'high' => $sN, 'known_pct' => $s, 'blockers' => $arr($s), 'evidence' => $or($enum(Evidence::LEVELS)), 'evidence_label' => $sN,
                    'marks' => $arr($obj(['key' => $enum(Criteria::LABELS), 'label' => $s, 'weight' => $s, 'value' => $sN + ['description' => 'من مئة، و50 كترك الأمور كما هي'], 'why' => $s, 'blocks' => $b]))])),
                'expected' => $or($obj(['measure' => $sN, 'unit' => $sN, 'higher_is_better' => $b, 'tolerance_pct' => $s, 'before' => $sN, 'expected' => $s, 'actual' => $sN, 'review_on' => $sN, 'due' => $b, 'outcome' => $or($enum(DecisionCase::OUTCOMES)), 'outcome_label' => $sN, 'off_pct' => $sN, 'note' => $sN])),
                'evidence' => $arr($obj(['role' => $enum(Evidence::ROLES), 'role_label' => $s, 'kind' => $s, 'kind_label' => $s, 'about' => $sN + ['description' => 'اسمُ الخيار، أو `null` للقرار كلِّه'], 'label' => $sN, 'figure' => $or($obj(['label' => $s, 'value' => $sN + ['description' => '`null` حقلٌ محجوب']])),
                    'statement' => $sN, 'url' => $sN, 'target' => ['$ref' => '#/components/schemas/DeepLinkTarget'], 'seen_on' => $sN, 'stale' => $sN + ['description' => 'لماذا لم يعد كما كان']])),
                'evidence_withheld' => $b + ['description' => 'هناك دليلٌ لا يراه هذا الحساب'], 'tasks' => $or($arr($obj(['id' => $s, 'title' => $s, 'status' => $sN]))) + ['description' => '`null` لمن لا يرى المهامّ'],
                'before' => $arr($obj(['round' => $i, 'state_label' => $s, 'chosen' => $sN, 'agreed_on' => $sN, 'unit' => $sN, 'expected' => $sN, 'actual' => $sN]))]),
        ];
    }

    /** @return array<string, mixed> */
    public static function opMeta(): array
    {
        [$s, $sN, $i, $b, $obj, $arr] = self::shapes();
        $ref = fn (string $n) => ['$ref' => '#/components/schemas/' . $n];
        $op = fn (string $sum, array $ok, array $err, array $more = []) => ['tag' => 'operations', 'summary' => $sum, 'errors' => $err, 'ok' => ['type' => 'object', 'properties' => ['data' => $ok, 'request_id' => $sN]]] + $more;

        return [
            'mobile.ops.companies' => $op('الشركاتُ جنباً إلى جنب: مبيعاتُ الشهر مقابل نظيره، وآخرُ ١٣ أسبوعاً على مقياسٍ واحدٍ لكلِّ عملة — للمالك. لا يُجمع بين شركتين. و`more` شركاتٌ غيرُ معروضة',
                $obj(['period' => $s, 'before' => $s, 'more' => $i, 'items' => $arr($obj(['id' => $s, 'name' => $s, 'figures' => $arr($ref('OpsCompanyFigure'))])), 'weeks' => $arr($obj(['from' => $s, 'to' => $s])),
                    'sets' => $arr($obj(['currency' => $s, 'currency_label' => $s, 'items' => $arr($obj(['id' => $s, 'name' => $s, 'values' => $arr($sN) + ['description' => 'بترتيب `weeks`، و`null` أسبوعٌ ينقصه يوم']]))])) + ['description' => 'لكلِّ عملةٍ مجموعتُها ومقياسُها. وفارغةٌ لأقلَّ من شركتين'],
                    'silent' => $arr($s) + ['description' => 'شركاتٌ لا يُعرف لها يوم']]), ['403']),
            'mobile.ops.decisions' => $op('القراراتُ النافذةُ التي لم تُسجَّل نتيجتُها، الأقربُ مراجعةً أوّلاً (٥٠ للصفحة). `due` كم حان يومُه',
                $obj(['due' => $i, 'count' => $i, 'page' => $i, 'pages' => $i, 'items' => $arr($obj(['id' => $s, 'title' => $s, 'review_on' => $s, 'due' => $b]))]), ['403'],
                ['params' => [['name' => 'page', 'in' => 'query', 'schema' => $i, 'description' => 'الصفحة']]]),
            'mobile.ops.decisions.show' => $op('قضيةُ القرار: خياراتُه وأرصدتُها ودليلُها وما يُتوقَّع وما حدث. الكتابةُ والاعتمادُ وتسجيلُ النتيجة من الويب', $ref('OpsDecision'), ['403', '404']),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: \Closure, 5: \Closure} */
    private static function shapes(): array
    {
        return [['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'integer'], ['type' => 'boolean'], fn (array $p) => ['type' => 'object', 'properties' => $p], fn (array $x) => ['type' => 'array', 'items' => $x]];
    }
}
