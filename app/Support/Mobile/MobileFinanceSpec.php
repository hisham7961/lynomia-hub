<?php

namespace App\Support\Mobile;

/** وصفاتُ OpenAPI لما أُضيف للماليّة تحت `ops/*` — تُضمّ عبر `MobileOperationsSpec` (وصفٌ لا تخويل). المبالغُ نصوصٌ عشريّة، والمجهولُ null بسببه لا صفر */
final class MobileFinanceSpec
{
    /** @return array<string, mixed> */
    public static function schemas(): array
    {
        [$s, $sN, $i, $b, $obj, $arr] = self::shapes();
        $iN = $i + ['nullable' => true];

        return [
            'OpsSourceCheck' => $obj(['measure' => ['type' => 'string', 'enum' => array_keys(\App\Support\Sources\Odoo\SourceCheck::MEASURES + \App\Support\Sources\Odoo\SourceCheck::AS_NOW)], 'label' => $s, 'now' => $b + ['description' => 'لا تاريخَ له في أودو: قورن كما هو ساعتَها، لا شهراً شهراً'],
                'done' => $b + ['description' => 'false = لم تُقارَن بعد'], 'differs' => $i, 'moved' => $i + ['description' => 'تبدّل في أودو بعد آخر استيراد: ليس خطأً'], 'agrees' => $i, 'failed' => $i, 'from' => $sN, 'to' => $sN, 'at' => $sN,
                'amounts' => $b + ['description' => 'false = المبالغُ محجوبةٌ عن هذا الحساب و`totals` فارغة'], 'months' => $arr($obj(['month' => $sN + ['description' => 'null لما لا تاريخَ له'], 'words' => $s, 'reason' => $sN, 'totals' => $arr($obj(['key' => $s, 'source' => $s, 'mirror' => $s]))]))]),
            'OpsSourceMonth' => $obj(['day' => $s, 'currency' => $sN, 'source' => $sN + ['description' => 'ما قاله أودو'], 'mirror' => $sN + ['description' => 'ما عندنا'], 'diff' => $sN + ['description' => 'عندنا ناقص أودو'],
                'state' => ['type' => 'string', 'enum' => ['agrees', 'differs', 'moved', 'unavailable', 'pending']], 'text' => $s, 'records' => $obj(['source' => $iN, 'mirror' => $iN]), 'at' => $s]),
        ];
    }

    /** @return array<string, mixed> */
    public static function opMeta(): array
    {
        [$s, $sN, $i, $b, $obj, $arr] = self::shapes();
        $ref = fn (string $n) => ['$ref' => '#/components/schemas/' . $n];
        $list = $arr($obj(['key' => $s, 'label' => $s]));
        $qp = fn (string $n, string $t, string $d) => ['name' => $n, 'in' => 'query', 'schema' => ['type' => $t], 'description' => $d];
        $op = fn (string $sum, array $ok, array $params) => ['tag' => 'operations', 'summary' => $sum, 'errors' => ['403', '404'], 'params' => $params,
            'ok' => ['type' => 'object', 'properties' => ['data' => $obj($ok), 'request_id' => $sN]]];
        $company = $qp('company', 'string', 'معرّفُ الشركة');

        return [
            'mobile.ops.sources' => $op('جودةُ ما استُورد من أودو لشركة: إلى متى اكتمل، وما ينقص، وهل يطابق أودو في كلِّ مقياس', ['company' => $s, 'companies' => $list,
                'parts' => $arr($obj(['key' => $s, 'label' => $s, 'on' => $b, 'tone' => $s, 'state' => $s, 'through' => $sN, 'since' => $sN, 'gaps' => $arr($s), 'check' => $arr($ref('OpsSourceCheck')), 'open' => $sN + ['description' => '`figure` في `ops/sources/months`']]))], [$company]),
            'mobile.ops.sources.months' => $op('رقمٌ واحدٌ شهراً شهراً: ما قاله أودو وما عندنا والفرق. والمتبقّي لنا وعلينا والمخزونُ سطرٌ واحدٌ كما هو ساعةَ المقارنة', ['company' => $s, 'companies' => $list, 'figures' => $list, 'figure' => $s, 'label' => $s, 'now' => $b,
                'money' => $b + ['description' => 'false = كميّاتٌ لا مبالغ'], 'off' => $i, 'rows' => $arr($ref('OpsSourceMonth'))], [$company, $qp('figure', 'string', 'مفتاحٌ من `figures`')]),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: \Closure, 5: \Closure} */
    private static function shapes(): array
    {
        return [['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'integer'], ['type' => 'boolean'], fn (array $p) => ['type' => 'object', 'properties' => $p], fn (array $x) => ['type' => 'array', 'items' => $x]];
    }
}
