<?php

namespace App\Support\Mobile;

/** وصفاتُ OpenAPI لمسارات `ops/books*` — تُضمّ عبر `MobileOperationsSpec` (وصفٌ لا تخويل). المبالغُ نصوصٌ عشريّة، والمجهولُ `state` بسببه لا صفر */
final class MobileBooksSpec
{
    /** @return array<string, mixed> */
    public static function schemas(): array
    {
        [$s, $sN, $i, $obj, $arr] = self::shapes();
        $iN = $i + ['nullable' => true];
        $period = $obj(['from' => $s, 'to' => $s, 'days' => $i]);
        $open = ['type' => 'object', 'nullable' => true, 'additionalProperties' => $s, 'description' => 'وسائطُ `ops/books/lines` كما هي، أو null إن كان السطرُ حسبةً لا سطورَ خلفها'];
        $amounts = ['type' => 'object', 'nullable' => true, 'additionalProperties' => $sN, 'description' => 'مبالغُ عشريّة. و`null` = مجهولٌ أو بلا أساس، لا صفر'];
        $gap = $obj(['code' => ['type' => 'string', 'enum' => ['unplaced', 'unbalanced', 'aging_difference', 'undated_reconciles', 'closing_entry']], 'amount' => $sN, 'text' => $s, 'open' => $open]);
        $frame = ['state' => ['type' => 'string', 'description' => '`ok` أو سببُ ألّا رقم. و`cash_hidden` = رصيدُ البنوك محجوبٌ عن هذا الحساب، فلا نقدَ ولا ميزانيةَ ولا ميزانَ ولا حركةَ نقد'], 'reason' => $sN, 'kind' => $s, 'label' => $s, 'definition' => $s, 'company_id' => $s, 'currency' => $sN, 'decimals' => $iN,
            'period' => $period, 'complete_through' => $sN, 'notes' => $arr($s)];
        $comparison = $obj(['mode' => $s, 'from' => $s, 'to' => $s, 'days' => $i]);
        $buckets = $arr($obj(['key' => ['type' => 'string', 'enum' => array_keys(\App\Support\Metrics\Books\Aging::BUCKETS)], 'label' => $s, 'amount' => $s, 'documents' => $i]));
        $party = $obj(['key' => $s, 'name' => $s, 'documents' => $i, 'total' => $s, 'oldest_due' => $sN, 'days_late' => $i, 'standing' => $s + ['description' => 'حالُه بكلمة: متأخّرٌ منذ كذا، أو لم يستحقّ بعد، أو له رصيدٌ لم يُطابَق (`total` سالب)'], 'buckets' => ['type' => 'object', 'additionalProperties' => $s]]);

        return [
            'OpsBooksStatement' => $obj($frame + ['columns' => ['type' => 'object', 'additionalProperties' => $s], 'comparison' => $comparison, 'comparison_reason' => $sN, 'year_start' => $s,
                'figures' => ['type' => 'object', 'nullable' => true, 'additionalProperties' => true], 'gaps' => $arr($gap),
                'lines' => $arr($obj(['key' => $s, 'level' => ['type' => 'string', 'enum' => ['heading', 'account', 'total', 'gap']], 'label' => $s, 'code' => $sN, 'note' => $sN, 'amounts' => $amounts, 'open' => $open]))]),
            'OpsBooksAging' => $obj($frame + ['side' => ['type' => 'string', 'enum' => array_keys(\App\Support\Metrics\Books\Aging::SIDES)], 'as_of' => $s, 'total' => $sN, 'overdue' => $sN + ['description' => 'المتبقّي الموجبُ المتأخّر، قبل خصم ما لم يُطابَق'], 'unapplied' => $sN,
                'documents' => $iN, 'parties' => $iN, 'buckets' => $buckets, 'gaps' => $arr($gap), 'names' => ['type' => 'boolean'], 'top' => $arr($party) + ['nullable' => true]]),
            'OpsBooksCash' => $obj($frame + ['as_of' => $s, 'total' => $sN, 'accounts' => $arr($obj(['key' => $s, 'code' => $sN, 'name' => $s, 'amount' => $s, 'open' => $open])), 'weeks' => $arr($obj(['day' => $s, 'amount' => $s])),
                'held' => $sN + ['description' => 'المحجوزُ منه في ذلك اليوم، وnull = لا حجز'], 'available' => $sN,
                'holds' => $arr($obj(['id' => $s, 'amount' => $s, 'reason' => $s, 'note' => $s, 'from' => $s, 'until' => $sN, 'now' => ['type' => 'boolean'], 'ended' => $sN + ['description' => 'أُنهي في هذا اليوم، فلا يُحجز بعده']]))]),
            'OpsBooksReceipts' => $obj($frame + ['comparison' => $comparison, 'comparison_reason' => $sN, 'current' => $sN, 'previous' => $sN, 'delta' => $sN, 'pct' => $sN, 'pct_reason' => $sN,
                'direction' => ['type' => 'string', 'enum' => ['up', 'down', 'flat', 'unknown']], 'count' => $iN, 'unclassified' => $iN + ['description' => 'دفعاتٌ لا يُعرف أهي تحويلٌ داخليّ، وقد عُدّت']]),
        ];
    }

    /** @return array<string, mixed> */
    public static function opMeta(): array
    {
        [$s, $sN, $i, $obj, $arr] = self::shapes();
        $ref = fn (string $n) => ['$ref' => '#/components/schemas/' . $n];
        $any = ['type' => 'object', 'additionalProperties' => true];
        $qp = fn (string $n, string $t, string $d) => ['name' => $n, 'in' => 'query', 'schema' => ['type' => $t], 'description' => $d];
        $tail = ['filters' => ['type' => 'object', 'additionalProperties' => $s], 'filter_error' => $sN, 'currency_label' => $sN, 'names_visible' => ['type' => 'boolean'], 'cash_visible' => ['type' => 'boolean', 'description' => 'أيرى رصيدَ البنوك؟']];
        $page = ['items' => $arr($any), 'count' => $i, 'page' => $i, 'pages' => $i];
        $pick = [$qp('company', 'string', 'معرّفُ الشركة'), $qp('period', 'string', 'month · last_month · days30 · quarter · year (الماليّة) · custom'), $qp('from', 'string', 'مع custom'), $qp('to', 'string', 'مع custom'), $qp('compare', 'string', 'previous · last_year')];
        $op = fn (string $sum, array $ok, array $params) => ['tag' => 'operations', 'summary' => $sum, 'errors' => ['403', '404'], 'params' => $params,
            'ok' => ['type' => 'object', 'properties' => ['data' => $obj($ok + $tail), 'request_id' => $sN]]];
        $list = $arr($obj(['key' => $s, 'label' => $s]));

        return [
            'mobile.ops.books' => $op('دفاترُ شركةٍ كما استُوردت من أودو: الربحُ مقابل فترةٍ مماثلة، وما لنا وما علينا بأعماره، والنقدُ الدفتريّ، والتحصيل. وأسماءُ الأطراف (`top`) لمن يراها، وإلا null',
                ['companies' => $list, 'periods' => $list, 'comparisons' => $list, 'statements' => $arr($obj(['key' => $s, 'label' => $s, 'about' => $s])), 'profit' => $ref('OpsBooksStatement'),
                    'receivable' => $ref('OpsBooksAging'), 'payable' => $ref('OpsBooksAging'), 'cash' => $ref('OpsBooksCash'), 'receipts' => $ref('OpsBooksReceipts')], $pick),
            'mobile.ops.books.statement' => $op('قائمةٌ بسطورها: `kind` = profit (الدخل) · balance (الميزانية في آخر يومٍ من الفترة) · trial (ميزان المراجعة) · cashflow (حركة النقد)', ['statement' => $ref('OpsBooksStatement')], $pick),
            'mobile.ops.books.aging' => $op('أعمارُ الذمم في نهاية يوم: بالأطراف لمن يرى أسماءَها، وبالمستندات لغيره ولمن اختار طرفاً أو شريحة (٥٠ للصفحة)', ['summary' => $ref('OpsBooksAging'), 'by' => ['type' => 'string', 'enum' => ['parties', 'documents']]] + $page,
                [...$pick, $qp('side', 'string', 'receivable (لنا) · payable (علينا)'), $qp('day', 'string', 'نهايةُ أيِّ يوم؛ وإلا فآخرُ الفترة'), $qp('by', 'string', 'parties · documents'), $qp('party', 'string', 'مفتاحُ طرف'), $qp('bucket', 'string', 'current · d30 · d60 · d90 · older'), $qp('page', 'integer', 'الصفحة')]),
            'mobile.ops.books.lines' => $op('سطورُ الدفتر خلف رقم (٥٠ للصفحة): وسائطُه من `open` في سطر القائمة', ['state' => $s, 'reason' => $sN, 'notes' => $arr($s), 'complete_through' => $sN, 'label' => $s, 'debit' => $sN, 'credit' => $sN, 'total' => $sN + ['description' => 'مدينٌ ناقص دائن. و`null` حين `state` ليست `ok`']] + $page,
                [$qp('company', 'string', 'معرّفُ الشركة'), $qp('account', 'string', 'مفتاحُ حساب، أو'), $qp('section', 'string', 'قسم'), $qp('from', 'string', 'غيابُه = من أوّل قيد'), $qp('to', 'string', 'آخرُ يوم، لازم'), $qp('cash', 'string', '1 = الأطرافُ المقابلة لقيود النقد'), $qp('page', 'integer', 'الصفحة')]),
            'mobile.ops.books.receipts' => $op('التحصيلُ من العملاء في فترةٍ ومقابلُها، والدفعاتُ خلفه (٥٠ للصفحة)', ['receipts' => $ref('OpsBooksReceipts')] + $page, [...$pick, $qp('page', 'integer', 'الصفحة')]),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: \Closure, 4: \Closure} */
    private static function shapes(): array
    {
        return [['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'integer'], fn (array $p) => ['type' => 'object', 'properties' => $p], fn (array $x) => ['type' => 'array', 'items' => $x]];
    }
}
