<?php

namespace App\Support\Insights\Changes;

use App\Models\User;
use App\Support\Sources\MirrorAudience;

/**
 * **ما يُنظر فيه كلَّ يوم، ومن يقرؤه.** لكلِّ كاشفٍ قاعدةٌ معلنة، ولكلِّ مجموعةٍ بابُها في `MirrorAudience`: من لا يفتح
 * مصدرَ الرقم لا يُنبَّه عنه ولا يرى أن شيئاً لوحظ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Insights/Detectors/{MarginCompression,Concentration,SupplierPriceIncrease,UnusualExpense}.php وNotifications/Detectors/LargePaymentDetector.php
 */
final class ChangeCatalogue
{
    public const FEATURE = 'insights.changes';

    /** بترتيب أهمّيّته داخل مجموعته */
    public const ALL = [
        'margin' => ['title' => 'هامش الربح الإجماليّ', 'group' => 'books'],
        'expense' => ['title' => 'مصروف غير معتاد', 'group' => 'books'],
        'large_payment' => ['title' => 'دفعة كبيرة وصلت', 'group' => 'books'],
        'customer_share' => ['title' => 'اعتماد على عميل واحد', 'group' => 'customers'],
        'product_share' => ['title' => 'اعتماد على صنف واحد', 'group' => 'sales'],
        'supplier_price' => ['title' => 'سعر شراء ارتفع', 'group' => 'purchases'],
        'supplier_share' => ['title' => 'اعتماد على مورّد واحد', 'group' => 'purchases'],
    ];

    /** مجالُ التنبيه، ووحدتُه في Hub، والحقولُ التي يمسّها نصُّه */
    public const GROUPS = [
        'books' => ['label' => 'الدفاتر والمقبوضات', 'domain' => 'change_books', 'module' => 'entries', 'fields' => []],
        'customers' => ['label' => 'العملاء', 'domain' => 'change_customers', 'module' => 'fin', 'fields' => ['partner', 'total']],
        'sales' => ['label' => 'المبيعات', 'domain' => 'change_sales', 'module' => 'fin', 'fields' => ['total']],
        'purchases' => ['label' => 'المشتريات', 'domain' => 'change_purchases', 'module' => 'purchases', 'fields' => ['supplierId', 'amount']],
    ];

    /** نصيبُ العميل الذي يصير عنده التنبيهُ عاجلاً */
    public const URGENT_SHARE = 40;

    public static function known(string $what): bool
    {
        return isset(self::ALL[$what]);
    }

    public static function title(string $what): string
    {
        return self::ALL[$what]['title'];
    }

    public static function group(string $what): string
    {
        return self::ALL[$what]['group'];
    }

    /** مجالُ التنبيه لكاشف، وnull لما لا نعرفه */
    public static function domain(string $what): ?string
    {
        return self::known($what) ? self::GROUPS[self::group($what)]['domain'] : null;
    }

    /** كواشفُ مجموعة @return list<string> */
    public static function of(string $group): array
    {
        return array_keys(array_filter(self::ALL, fn (array $d) => $d['group'] === $group));
    }

    /** ما يقرؤه هذا الحسابُ في هذه الشركة الآن @return list<string> */
    public static function readable(?User $u, string $companyId): array
    {
        $groups = array_keys(array_filter(self::GROUPS, fn (array $g) => MirrorAudience::companies($g['domain'], $u, [$companyId]) !== []));

        return array_keys(array_filter(self::ALL, fn (array $d) => in_array($d['group'], $groups, true)));
    }

    public static function read(string $what, ChangeScope $s): ChangeAnswer
    {
        return match ($what) {
            'margin' => MarginFall::read($s),
            'expense' => UnusualExpense::read($s),
            'large_payment' => LargePayment::read($s),
            'customer_share' => SalesShare::read($s, 'customer'),
            'product_share' => SalesShare::read($s, 'product'),
            'supplier_price' => SupplierPrice::read($s),
            'supplier_share' => SupplierShare::read($s),
            default => throw new \InvalidArgumentException("كاشفٌ غيرُ معروف: {$what}"),
        };
    }

    /** القاعدةُ كما تُقال للقارئ، بحدّها الحاليّ */
    public static function rule(string $what): string
    {
        return match ($what) {
            'margin' => MarginFall::rule(),
            'expense' => UnusualExpense::rule(),
            'large_payment' => LargePayment::rule(),
            'customer_share' => SalesShare::rule('customer'),
            'product_share' => SalesShare::rule('product'),
            'supplier_price' => SupplierPrice::rule(),
            'supplier_share' => SupplierShare::rule(),
            default => throw new \InvalidArgumentException("كاشفٌ غيرُ معروف: {$what}"),
        };
    }
}
