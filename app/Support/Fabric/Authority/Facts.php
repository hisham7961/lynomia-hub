<?php

namespace App\Support\Fabric\Authority;

/**
 * الأنواعُ التي يُعتمد لها متكلم، وأيُّ حقائقٍ تقولها. ما لا يُحسب منه شيءٌ هنا لا يُسأل عنه أحد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Authority/Facts.php
 */
final class Facts
{
    /** بكم بيع، وفيمَ يُجمع */
    public const ORDERED = 'order_amount';

    /** ما دُفع عن الطلب */
    public const PAID = 'capture';

    /** @var array<string, array{label: string, dataset: string, area: string, means: string}> */
    public const ALL = [
        self::ORDERED => ['label' => 'طلبات المتاجر', 'dataset' => 'orders', 'area' => 'selling',
            'means' => 'يُجمع «المطلوب في المتاجر» ممّن يُعتمد هنا، وما ذكره اثنان منهم يُعدّ مرةً واحدة بقول الأسبق في الترتيب. وبلا معتمد يُعرض كل مصدر وحده ولا يُجمع شيء.'],
        self::PAID => ['label' => 'ما دُفع عن الطلبات', 'dataset' => 'charges', 'area' => 'payments',
            'means' => 'حين تذكر أكثر من جهة دفعةَ الطلب نفسه يُسمع الأسبق هنا عند مقارنة الطلب بما دُفع عنه. وبلا معتمد يُسمع حساب الدفع قبل المتجر.'],
    ];

    /** من يُسمع أوّلاً حيث لم يقرّر أحد: من فعل قبل من نقل عنه */
    private const USUAL = ['payment_account' => 0, 'marketplace' => 1, 'store' => 2];

    /** @return array{label: string, dataset: string, area: string, means: string} */
    public static function get(string $fact): array
    {
        return self::ALL[$fact] ?? throw new \InvalidArgumentException("نوعٌ لا متكلمَ له: {$fact}");
    }

    public static function rank(string $sourceKind): int
    {
        return self::USUAL[$sourceKind] ?? count(self::USUAL);
    }
}
