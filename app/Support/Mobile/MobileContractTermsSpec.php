<?php

namespace App\Support\Mobile;

use App\Support\Law\Terms\TermCheck;
use App\Support\Law\Terms\TermDesk;

/** وصفُ بنود العقود في مواصفة الجوال */
final class MobileContractTermsSpec
{
    /** @return array<string, mixed> */
    public static function schemas(): array
    {
        [$s, $sN, $i, $b, $obj, $arr] = self::shapes();
        $iN = $i + ['nullable' => true];

        return [
            'OpsTermFinding' => $obj(['key' => ['type' => 'string', 'enum' => array_keys(TermCheck::FINDINGS)], 'label' => $s, 'term' => $sN, 'say' => $s, 'expected' => $sN + ['description' => 'نصٌّ عشريّ، وnull = ليس فرقاً في مبلغ'], 'actual' => $sN, 'difference' => $sN, 'currency' => $sN, 'days' => $iN,
                'expected_text' => $sN, 'actual_text' => $sN, 'difference_text' => $sN]),
            'OpsTermInvoice' => $obj(['id' => $s, 'no' => $s, 'day' => $sN, 'due' => $sN, 'state' => $s, 'total' => $s]),
            'OpsContractTerm' => $obj(['id' => $s, 'kind' => ['type' => 'string', 'enum' => array_keys(TermDesk::KINDS)], 'kind_label' => $s, 'label' => $s, 'state' => ['type' => 'string', 'enum' => array_keys(TermDesk::STATES)], 'state_label' => $s, 'amount' => $sN, 'currency' => $sN, 'currency_label' => $sN, 'amount_text' => $sN,
                'tax' => $sN + ['description' => 'in · out · null = لا يقوله العقد'], 'tax_label' => $sN, 'due_on' => $sN, 'days' => $iN, 'quote' => $s, 'page' => $iN, 'is_matched' => $b + ['description' => 'false = نُقل بيدٍ ولم يُطابَق بنصّ الملفّ'], 'file' => $obj(['id' => $s, 'name' => $s, 'is_whole' => $b]), 'replaces' => $sN,
                'lacks' => $arr($s) + ['description' => 'ما كُتب وليس في المقطع'], 'written_by' => $sN, 'written_at' => $sN, 'decided_by' => $sN, 'closed_by' => $sN, 'closed_reason' => $sN, 'invoiced' => $sN + ['description' => 'null = لا يُعرف'], 'invoices' => $iN, 'may_verify' => $b, 'why' => $sN]),
        ];
    }

    /** @return array<string, mixed> */
    public static function opMeta(): array
    {
        [$s, $sN, $i, $b, $obj, $arr] = self::shapes();
        $ref = fn (string $n) => ['$ref' => '#/components/schemas/' . $n];
        $op = fn (string $sum, array $ok, array $params) => ['tag' => 'operations', 'summary' => $sum, 'errors' => ['403', '404'], 'params' => $params, 'ok' => ['type' => 'object', 'properties' => ['data' => $obj($ok), 'request_id' => $sN]]];
        $qp = fn (string $n, string $t, string $d) => ['name' => $n, 'in' => 'query', 'schema' => ['type' => $t], 'description' => $d];
        $list = $arr($obj(['key' => $s, 'label' => $s]));

        return [
            'mobile.ops.contract_terms' => $op('عقودُ شركةٍ كُتبت بنودُها، وما لا يطابقها من فواتير', ['company' => $s, 'companies' => $list, 'count' => $i, 'page' => $i, 'pages' => $i,
                'items' => $arr($obj(['id' => $s, 'title' => $s, 'party' => $sN, 'company' => $s, 'terms' => $i, 'waiting' => $i, 'gaps' => $i, 'findings' => $arr($ref('OpsTermFinding'))]))], [$qp('company', 'string', 'معرّفُ الشركة'), $qp('page', 'integer', 'الصفحة')]),
            'mobile.ops.contract_terms.show' => $op('بنودُ عقدٍ بمقاطعها، وفواتيرُه المربوطة، وما وُجد وما لا يُعرف بسببه', ['contract' => $obj(['id' => $s, 'title' => $s, 'party' => $sN, 'company' => $s]), 'terms' => $arr($ref('OpsContractTerm')), 'findings' => $arr($ref('OpsTermFinding')),
                'gaps' => $arr($obj(['term' => $sN, 'say' => $s])), 'links' => $arr($obj(['id' => $s, 'doc' => ['allOf' => [$ref('OpsTermInvoice')], 'nullable' => true, 'description' => 'null = فاتورةٌ لا تظهر لهذا الحساب'], 'void' => $sN + ['description' => 'لماذا لا تُحسب'], 'term' => $sN])),
                'side' => $s, 'reads_invoices' => $b, 'may' => $b, 'may_link' => $b, 'files' => $arr($obj(['id' => $s, 'name' => $s])), 'offered' => $arr($ref('OpsTermInvoice'))], []),
            'mobile.ops.contract_terms.act' => ['tag' => 'operations', 'summary' => 'كتابةُ بندٍ بمقطعه (`write`) أو التحقّقُ منه (`verify`، ولا يتحقّق كاتبُه) أو ردُّه (`drop`) أو إنهاؤه (`end`)، وربطُ فاتورةٍ (`link`) وفكُّها (`unlink`) (Idempotency). لا تُنشأ فاتورةٌ ولا تُعدَّل', 'errors' => ['403', '404', '409', '422'], 'params' => ['Idempotency-Key'], 'bodyRequired' => true,
                'body' => $obj(['do' => ['type' => 'string', 'enum' => TermDesk::DOES], 'term' => $sN, 'kind' => $sN, 'label' => $sN, 'amount' => $sN, 'currency' => $sN, 'tax' => $sN, 'due_on' => $sN, 'days' => $sN, 'quote' => $sN, 'file' => $sN, 'page' => $sN, 'by_hand' => $sN + ['description' => '1 = نُقل المقطعُ بيدٍ من ملفٍّ لا يُقرأ نصُّه'],
                    'replaces' => $sN, 'reason' => $sN, 'document' => $sN, 'link' => $sN]) + ['required' => ['do']], 'ok' => ['type' => 'object', 'properties' => ['data' => $obj(['message' => $s]), 'request_id' => $sN]]],
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: \Closure, 5: \Closure} */
    private static function shapes(): array
    {
        return [['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'integer'], ['type' => 'boolean'], fn (array $p) => ['type' => 'object', 'properties' => $p], fn (array $x) => ['type' => 'array', 'items' => $x]];
    }
}
