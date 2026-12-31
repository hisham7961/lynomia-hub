<?php

namespace App\Support\Mobile;

use App\Models\Fabric\FabricEntity;
use App\Models\Fabric\ReconciliationCase;
use App\Support\Fabric\Identity\Sentences;
use App\Support\Fabric\Lineage\Together;
use App\Support\Fabric\Lineage\Voice;
use App\Support\Fabric\Reconcile\CaseDesk;
use App\Support\Fabric\Reconcile\CaseWords;
use App\Support\Fabric\Reconcile\Word;
use App\Support\Insights\Sales\SalesScreen;

/** وصفاتُ OpenAPI لمساري `ops/store-sales` و`ops/source-review/*` — تُضمّ عبر `MobileOperationsSpec` (وصفٌ لا تخويل). المبالغُ نصوصٌ عشريّة، ولا تُجمع عملتان، والمجهولُ `null` لا صفر */
final class MobileSourcesSpec
{
    /** @return array<string, mixed> */
    public static function schemas(): array
    {
        [$s, $sN, $i, $b, $obj, $arr, $ref] = self::shapes();
        $at = ['type' => 'string', 'format' => 'date-time', 'nullable' => true];
        $one = static fn (array $of, string $says = ''): array => ['type' => 'string', 'enum' => array_map('strval', $of)] + ($says === '' ? [] : ['description' => $says]);
        $record = ['source' => $sN, 'dataset' => $sN, 'key' => $sN];
        $said = $arr($obj(['code' => $s, 'text' => $s, 'ours' => $sN, 'theirs' => $sN]));

        return [
            'OpsSourceAmount' => $obj(['currency' => $s, 'label' => $s + ['description' => 'رمزُ العملة كما يُكتب بجانب الرقم'], 'amount' => $s, 'text' => $s + ['description' => 'المبلغُ وعملتُه كما يُعرضان']]),
            'OpsStoreFigure' => $obj(['company' => $s, 'from' => $s, 'to' => $s, 'source' => $sN + ['description' => 'متجرٌ وحدَه إن طُلب'], 'definition' => $s,
                'total' => $obj(['state' => $one([Together::TOLD, Together::NOBODY, Together::SOME_DAYS], '`told` وحدَها لها مجموع. وما سواها: لا متكلم معتمد في كلِّ الأيّام أو بعضها، فلا يُجمع شيء ويُعرض كلُّ متجرٍ وحدَه'), 'why' => $sN, 'amounts' => $arr($ref('OpsSourceAmount')), 'orders' => $i, 'again' => $i + ['description' => 'طلباتٌ ذكرها متجرٌ آخرُ معتمدٌ فلم تُعدّ ثانية'], 'asked' => $i + ['description' => 'طلباتٌ في المجموع تنتظر جواباً: أهي وغيرُها بيعٌ واحد؟ فقد يكون بيعٌ معدوداً مرّتين'],
                    'speaks' => $arr($obj(['from' => $sN, 'to' => $sN, 'sources' => $arr($s), 'by' => $sN, 'at' => $sN, 'because' => $sN]))]) + ['nullable' => true, 'description' => '`null` حين يُطلب متجرٌ وحدَه'],
                'missing' => $arr($s) + ['description' => 'من ليس كلُّ ما قاله لهذه الأيّام هنا، لم يُقرأ أو أُزيل بمدّة الحفظ: الرقمُ أقلُّ ممّا طُلب، وصفرُه غيرُ معلوم لا صفر'],
                'unsure' => $arr($s) + ['description' => 'من لا يُعرف إلى أين قُرئ: قد يكون طُلب أكثر'],
                'lacks' => $sN + ['description' => 'ممَّ ينقص الرقمُ ولماذا، جملةً'],
                'voices' => $arr($obj(['id' => $s, 'name' => $s, 'provider' => $sN, 'orders' => $i, 'amounts' => $arr($ref('OpsSourceAmount')), 'standing' => $one(array_keys(Voice::STANDINGS)), 'standing_label' => $s, 'booked' => $i + ['nullable' => true, 'description' => 'كم طلباً منها له أمرٌ في أودو. و`null` لا تظهر لك المرآة'],
                    'is_unknown' => $b + ['description' => 'لا طلبَ فيما قُرئ ولم يُقرأ كلُّه: `orders` هنا غيرُ معلوم لا صفر'], 'is_later' => $b, 'until' => $sN, 'taken_at' => $at, 'reach' => $obj(['state' => $s, 'is_whole' => $b + ['nullable' => true], 'until' => $sN, 'text' => $s, 'is_cleared' => $b + ['description' => 'أُزيل بعضُ هذه الأيّام بمدّة الحفظ'], 'aside' => $i])]))]),
            'OpsStoreOrder' => $obj(['source' => $s, 'source_name' => $s, 'dataset' => $s, 'key' => $s, 'number' => $s, 'day' => $sN, 'state' => $sN, 'state_label' => $sN, 'states' => $i, 'seen_at' => $at, 'taken_at' => $at, 'currency' => $s, 'label' => $s, 'amount' => $s, 'text' => $s]),
            'OpsSourceSide' => $obj(['where' => $s, 'hidden' => $sN + ['description' => 'لماذا لا يظهر لك، وحينها لا يُقال عنه شيء'], 'name' => $sN, 'there' => $b, 'values' => $arr($obj(['label' => $s, 'value' => $s])), 'note' => $sN] + $record),
            'OpsSourceQuestion' => $obj(['id' => $i, 'kind' => $one(array_keys(FabricEntity::KINDS)), 'kind_label' => $s, 'rule' => $s, 'rule_label' => $s, 'sureness' => $one(array_keys(Sentences::SURENESS)), 'sureness_label' => $s, 'worth' => $sN, 'asked_at' => $at,
                'is_whole' => $b + ['description' => 'أيظهر لك الطرفان؟ وإلا فالدليلُ بلا قيمِه'], 'ours' => $arr($ref('OpsSourceSide')), 'theirs' => $arr($ref('OpsSourceSide')), 'more' => $i, 'for' => $said, 'against' => $said]),
            'OpsSourceCase' => $obj(['id' => $i, 'kind' => $one(array_keys(ReconciliationCase::KINDS)), 'kind_label' => $s, 'about' => $s, 'key' => $s, 'source_id' => $s, 'source' => $s, 'title' => $s, 'is_of_a_day' => $b + ['description' => 'طلباتُ يومٍ كاملٍ لا مقابلَ لها'], 'counted' => $i, 'day' => $s, 'currency' => $s,
                'sides' => $arr($s) + ['description' => 'اسمُ ما كان يُنتظر، ثم ما رُئي'], 'expected' => $sN, 'observed' => $sN + ['description' => '`null` لا يُعرف منه شيءٌ بعد، وليس صفراً'], 'difference' => $sN, 'expected_text' => $sN, 'observed_text' => $sN, 'difference_text' => $sN, 'gap_text' => $sN,
                'state' => $one(array_keys(CaseWords::STATES)), 'state_label' => $s, 'reason' => $one(array_keys(CaseWords::REASONS)), 'reason_label' => $s, 'limits' => $arr($s), 'due_on' => $sN, 'opened_at' => $at, 'moved_at' => $at, 'accepted_by' => $sN, 'why' => $sN]),
            'OpsSourceCaseStory' => ['allOf' => [$ref('OpsSourceCase'), $obj(['closes' => $s, 'said' => $sN, 'like' => $sN, 'counts' => $arr($obj(['key' => $s, 'label' => $s, 'value' => $i])), 'gross' => $sN, 'way' => $arr($obj(['label' => $s, 'text' => $s, 'amount' => $s])), 'parts' => $arr($ref('OpsSourceSide')),
                'steps' => $arr($obj(['what' => $one(array_keys(CaseWords::STEPS)), 'label' => $s, 'reason_label' => $s, 'at' => $at, 'by' => $sN, 'why' => $sN, 'expected_text' => $sN, 'observed_text' => $sN])),
                'waiting' => $arr($obj(['source' => $s, 'key' => $s, 'number' => $s, 'state' => $s, 'total' => $s])), 'waiting_all' => $i, 'page' => $i, 'pages' => $i])]],
            'OpsSourceSale' => $obj(['day' => $s, 'first' => $any = $obj(['source' => $s, 'name' => $s, 'key' => $s, 'number' => $s]), 'others' => $arr($any) + ['description' => 'الطلبُ نفسُه في متجرٍ آخر: لا يُعدّ ثانية'],
                'words' => $arr($obj(['id' => $one(array_keys(Word::LABELS)), 'label' => $s, 'state' => $one(array_keys(Word::STATES)), 'state_label' => $s, 'amounts' => $arr($obj(['currency' => $s, 'amount' => $s, 'text' => $s])), 'by' => $arr($s)])) + ['description' => 'خمسُ كلماتٍ عن المال نفسِه، لا تُجمع واحدةٌ مع أخرى']]),
            'OpsSourceState' => $obj(['revision' => $i, 'seen_at' => $at, 'taken_at' => $at, 'is_ours' => $b + ['description' => 'لم يقل المصدرُ متى، فالوقتُ وقتُ القراءة'], 'is_gone' => $b, 'holds' => $b + ['description' => 'القائمةُ الآن'], 'read_by' => $s, 'version' => $i, 'mode' => $s, 'mode_label' => $s + ['description' => 'كيف قُرئ: آلياً أو بملفٍّ أو غيرهما'], 'run' => $sN,
                'differences' => $arr($obj(['field' => $s, 'label' => $s, 'was' => $sN, 'is' => $sN, 'isHidden' => $b]))]),
        ];
    }

    /** @return array<string, mixed> */
    public static function opMeta(): array
    {
        [$s, $sN, $i, $b, $obj, $arr, $ref] = self::shapes();
        $qp = static fn (string $n, string $t, string $d): array => ['name' => $n, 'in' => 'query', 'schema' => ['type' => $t], 'description' => $d];
        $list = $arr($obj(['key' => $s, 'label' => $s]));
        $counted = $arr($obj(['key' => $s, 'label' => $s, 'count' => $i + ['nullable' => true, 'description' => 'ما ينتظر منه، أو `null` لما لا يُعدّ']]));
        $pages = ['count' => $i, 'page' => $i, 'pages' => $i];
        $frame = ['companies' => $list, 'company' => $sN, 'may_decide' => $b + ['description' => 'أيقرّر هذا الحسابُ في هذه الشركة؟ والقرارُ على الويب'], 'waiting' => $obj(['questions' => $i, 'cases' => $i])];
        [$company, $page] = [$qp('company', 'string', 'معرّفُ الشركة'), $qp('page', 'integer', 'الصفحة')];
        $op = static fn (string $sum, array $ok, array $params): array => ['tag' => 'operations', 'summary' => $sum, 'errors' => ['403', '404'], 'params' => $params, 'ok' => ['type' => 'object', 'properties' => ['data' => $obj($ok), 'request_id' => $sN]]];

        return [
            'mobile.ops.store_sales' => $op('المطلوبُ في المتاجر المتصلة بيوم الطلب، والطلباتُ خلفه (' . \App\Support\Fabric\Figures\StoreSales::PAGE . ' للصفحة). ليس مفوتراً ولا مدفوعاً ولا يُجمع مع مبيعات أودو. وبلا متكلمٍ معتمدٍ يُعرض كلُّ متجرٍ وحدَه',
                ['companies' => $list, 'periods' => $list, 'filters' => ['type' => 'object', 'nullable' => true, 'additionalProperties' => $s], 'filter_error' => $sN, 'figure' => ['allOf' => [$ref('OpsStoreFigure')], 'nullable' => true, 'description' => '`null`: لا متجرَ متصلٌ في شركاتك'], 'items' => $arr($ref('OpsStoreOrder'))] + $pages,
                [$company, $qp('period', 'string', implode(' · ', array_keys(SalesScreen::PERIODS))), $qp('from', 'string', 'مع custom'), $qp('to', 'string', 'مع custom'), $qp('source', 'string', 'متجرٌ وحدَه: `id` من `voices`'), $page]),
            'mobile.ops.source_review.questions' => $op('ما قد يكون شيئاً واحداً عند مصدرين وينتظر جوابَ شخص: لا يدخل رقماً ولا مقارنةً حتى يُجاب. قراءةٌ، والجوابُ على الويب',
                $frame + ['filters' => $obj(['kind' => $s]), 'kinds' => $counted, 'items' => $arr($ref('OpsSourceQuestion'))] + $pages, [$company, $qp('kind', 'string', 'مفتاحٌ من `kinds`'), $page]),
            'mobile.ops.source_review.cases' => $op('ما لا يتّفق بين المتجر وأودو والدفع والبنك، الأكبرُ فرقاً أوّلاً. كلُّ نوعٍ لمن يرى طرفيه معاً',
                $frame + ['filters' => $obj(['kind' => $s, 'show' => $s]), 'shows' => $counted, 'kinds' => $counted, 'items' => $arr($ref('OpsSourceCase'))] + $pages, [$company, $qp('show', 'string', implode(' · ', array_keys(CaseDesk::SHOWS))), $qp('kind', 'string', 'مفتاحٌ من `kinds`'), $page]),
            'mobile.ops.source_review.case' => $op('حالةٌ واحدة: طرفاها وما بينهما، وما قاله كلُّ مصدر، وما جرى لها. وحالةُ اليوم معها طلباتُه التي بلا مقابل',
                ['company' => $s, 'may_decide' => $b, 'case' => $ref('OpsSourceCaseStory')], [$page]),
            'mobile.ops.source_review.record' => $op('سجلٌّ واحدٌ كما قاله مصدرُه بكلِّ حالاته، الأحدثُ أوّلاً. وللطلب معه بيعُه الواحد: قيمتُه وأمرُه ودفعتُه وما أُعيد وما وصل',
                ['company' => $s, 'source' => $s, 'source_name' => $s, 'dataset' => $s, 'dataset_label' => $s, 'key' => $s, 'number' => $s, 'asked' => $i + ['description' => 'أسئلةُ ربطٍ عنه بلا جواب'], 'asked_kind' => $sN, 'sale' => ['allOf' => [$ref('OpsSourceSale')], 'nullable' => true],
                    'cases' => $arr($ref('OpsSourceCase')), 'conflicts' => $arr($obj(['at' => ['type' => 'string', 'format' => 'date-time'], 'fields' => $arr($s)])) + ['description' => 'لحظاتٌ قال فيها المصدرُ شيئين مختلفين، وما اختلف فيه'], 'items' => $arr($ref('OpsSourceState'))] + $pages,
                [$qp('dataset', 'string', 'النوعُ كما في السجلّ'), $qp('source', 'string', 'معرّفُ المصدر'), $qp('key', 'string', 'المفتاحُ عند المصدر'), $page]),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: \Closure, 5: \Closure, 6: \Closure} */
    private static function shapes(): array
    {
        return [['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'integer'], ['type' => 'boolean'], static fn (array $p): array => ['type' => 'object', 'properties' => $p], static fn (array $x): array => ['type' => 'array', 'items' => $x],
            static fn (string $n): array => ['$ref' => '#/components/schemas/' . $n]];
    }
}
