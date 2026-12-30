<?php

namespace App\Support\Sources\Odoo;

/**
 * **ما يُقرأ من أودو، حقلاً حقلاً** — لا يُطلب نموذجٌ ولا حقلٌ خارج هذه القائمة.
 *
 * `required` غيابُه يوقف الكيانَ برسالةٍ تسمّيه. و`optional` يُطلب متى أعلنته القاعدةُ في `fields_get`
 * (‏`website_id` مثلاً يحتاج تطبيقَ المتجر). ومن الأطراف الاسمُ والبلدُ فقط.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Odoo/ModelRegistry.php (سبعةُ نماذج من ٣٣)
 */
final class ReadModels
{
    /** أنواعُ مستندات العملاء. فواتيرُ المورّدين لا تُستورد في هذه المرحلة */
    public const MOVES = ['out_invoice', 'out_refund', 'out_receipt'];

    /** بترتيب الاستيراد: الأمرُ قبل بنوده، والأسماءُ آخراً لأنها لا تغيّر رقماً */
    public const SPECS = [
        'orders' => ['model' => 'sale.order', 'table' => 'odoo_sales_orders', 'label' => 'أوامر البيع',
            'required' => ['id', 'name', 'company_id', 'partner_id', 'date_order', 'state', 'currency_id', 'amount_untaxed', 'amount_tax', 'amount_total', 'write_date'],
            'optional' => ['currency_rate', 'team_id', 'website_id']],
        'order_lines' => ['model' => 'sale.order.line', 'table' => 'odoo_sales_order_lines', 'label' => 'بنود الأوامر', 'parent' => 'orders',
            'required' => ['id', 'order_id', 'product_id', 'product_uom_qty', 'price_subtotal', 'price_tax', 'price_total', 'write_date'],
            'optional' => ['display_type']],
        'invoices' => ['model' => 'account.move', 'table' => 'odoo_invoices', 'label' => 'الفواتير والمرتجعات',
            'required' => ['id', 'name', 'company_id', 'partner_id', 'move_type', 'state', 'date', 'invoice_date', 'invoice_date_due', 'currency_id',
                'amount_untaxed', 'amount_tax', 'amount_total', 'amount_residual', 'write_date'],
            'optional' => ['payment_state', 'amount_untaxed_signed', 'amount_total_signed', 'team_id', 'reversed_entry_id']],
        'invoice_lines' => ['model' => 'account.move.line', 'table' => 'odoo_invoice_lines', 'label' => 'بنود الفواتير', 'parent' => 'invoices',
            'required' => ['id', 'move_id', 'product_id', 'quantity', 'price_subtotal', 'price_total', 'write_date'],
            'optional' => ['display_type', 'exclude_from_invoice_tab']],
        'products' => ['model' => 'product.product', 'table' => 'odoo_products', 'label' => 'الأصناف',
            'required' => ['id', 'name', 'write_date'],
            'optional' => ['default_code', 'categ_id', 'active']],
        'partners' => ['model' => 'res.partner', 'table' => 'odoo_partners', 'label' => 'أسماء العملاء',
            'required' => ['id', 'name', 'write_date'],
            'optional' => ['country_code', 'country_id', 'commercial_partner_id']],
    ];

    /** البنودُ ⇒ حقلُ مستندها في أودو، وعمودُه عندنا بالاسم نفسِه تقريباً */
    public const PARENT_FIELD = ['order_lines' => 'order_id', 'invoice_lines' => 'move_id'];

    /** كياناتُ الأرقام: عمودُ شركةٍ فيها، وتُطابَق أرقامُها دوريّاً لكشف المحذوف */
    public const FIGURES = ['orders', 'order_lines', 'invoices', 'invoice_lines'];

    /** @return array{model: string, table: string, label: string, required: list<string>, optional: list<string>, parent?: string} */
    public static function spec(string $entity): array
    {
        return self::SPECS[$entity] ?? throw new \InvalidArgumentException("كيانٌ غيرُ معروف: {$entity}");
    }

    /**
     * ما يخصّ الكيانَ من سجلات نموذجه.
     *
     * @param  list<string>  $fields  الحقولُ المتاحة في هذه القاعدة
     * @param  list<int>  $companies
     * @return list<array{0: string, 1: string, 2: mixed}>
     */
    public static function domain(string $entity, array $fields, array $companies): array
    {
        $own = ['company_id', 'in', $companies];

        return match ($entity) {
            'orders' => [$own],
            // الأقسامُ والملاحظاتُ نصٌّ حرٌّ بلا مبلغ
            'order_lines' => in_array('display_type', $fields, true) ? [$own, ['display_type', '=', false]] : [$own],
            'invoices' => [$own, ['move_type', 'in', self::MOVES]],
            // بنودُ المستند وحدها، لا سطورُ القيد (الذمّة والضريبة وتكلفةُ المبيع). والتمييزُ حتى الإصدار ١٥ بحقلٍ آخر
            'invoice_lines' => [$own, ['move_id.move_type', 'in', self::MOVES], ...(in_array('exclude_from_invoice_tab', $fields, true)
                ? [['exclude_from_invoice_tab', '=', false], ['display_type', '=', false]] : [['display_type', '=', 'product']])],
            default => [],
        };
    }
}
