<?php

namespace App\Support\Sources\Odoo;

/**
 * **ما يُقرأ من أودو، حقلاً حقلاً** — لا يُطلب نموذجٌ ولا حقلٌ خارج هذه القائمة.
 *
 * `required` غيابُه يوقف الكيانَ برسالةٍ تسمّيه. و`optional` يُطلب متى أعلنته القاعدةُ في `fields_get`
 * (‏`website_id` مثلاً يحتاج تطبيقَ المتجر). و`link` منها ما يربط السجلَّ بأمره: غيابُه يُحفظ على المؤشّر ليُقال، وظهورُه بعد
 * غيابٍ يُعيد القراءةَ من أوّلها. ومن الأطراف الاسمُ والبلدُ فقط.
 *
 * و`area` مجالٌ في `MirrorScope::AREAS`: كيانُه يُقرأ لكلِّ شركةٍ مفعَّلةٍ فيه وحدَها وبمؤشّرٍ لها (`ledger@3`).
 * والكيانُ بلا مجالٍ من المبيعات، ويُقرأ لشركات الحساب معاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Odoo/ModelRegistry.php (ستّةَ عشرَ نموذجاً من ٣٣)
 */
final class ReadModels
{
    /** أنواعُ مستندات العملاء. فواتيرُ المورّدين تُقرأ من سطور الدفتر */
    public const MOVES = ['out_invoice', 'out_refund', 'out_receipt'];

    /** بترتيب الاستيراد: المبيعاتُ أوّلاً، ثم الصغيرُ، ثم الدفترُ وتسوياتُه آخراً كي لا يحجب طولُه سواه */
    public const SPECS = [
        'orders' => ['model' => 'sale.order', 'table' => 'odoo_sales_orders', 'label' => 'أوامر البيع', 'version' => 3,
            'required' => ['id', 'name', 'company_id', 'partner_id', 'date_order', 'state', 'currency_id', 'amount_untaxed', 'amount_tax', 'amount_total', 'write_date'],
            // حقولُ الاشتراك تأتي مع تطبيقه (أودو ١٧ فما فوق). بلا التطبيق لا يعلنها أودو فتبقى null
            // و`client_order_ref` رقمُ الطلب عند من طلبه: به يُعرف أمرُ متجرٍ من بين أوامر أودو
            'optional' => ['currency_rate', 'team_id', 'website_id', 'client_order_ref', 'is_subscription', 'subscription_state', 'recurring_monthly', 'start_date', 'end_date', 'next_invoice_date']],
        'order_lines' => ['model' => 'sale.order.line', 'table' => 'odoo_sales_order_lines', 'label' => 'بنود الأوامر', 'parent' => 'orders', 'version' => 3,
            'required' => ['id', 'order_id', 'product_id', 'product_uom_qty', 'price_subtotal', 'price_tax', 'price_total', 'write_date'],
            // الكميّةُ بوحدة البند لا بوحدة الصنف: `product_uom` حتى ١٨، ثم `product_uom_id`
            // و`purchase_price` تكلفةُ الوحدة يومَ البيع، مع تطبيق «هامش المبيعات»
            'optional' => ['display_type', 'product_uom_id', 'product_uom', 'purchase_price']],
        'invoices' => ['model' => 'account.move', 'table' => 'odoo_invoices', 'label' => 'الفواتير والمرتجعات',
            'required' => ['id', 'name', 'company_id', 'partner_id', 'move_type', 'state', 'date', 'invoice_date', 'invoice_date_due', 'currency_id',
                'amount_untaxed', 'amount_tax', 'amount_total', 'amount_residual', 'write_date'],
            'optional' => ['payment_state', 'amount_untaxed_signed', 'amount_total_signed', 'team_id', 'reversed_entry_id']],
        'invoice_lines' => ['model' => 'account.move.line', 'table' => 'odoo_invoice_lines', 'label' => 'بنود الفواتير', 'parent' => 'invoices', 'version' => 2, 'link' => 'sale_line_ids',
            'required' => ['id', 'move_id', 'product_id', 'quantity', 'price_subtotal', 'price_total', 'write_date'],
            // `sale_line_ids` أمرُ البيع وراء البند، مع تطبيق المبيعات
            'optional' => ['display_type', 'exclude_from_invoice_tab', 'sale_line_ids']],
        'products' => ['model' => 'product.product', 'table' => 'odoo_products', 'label' => 'الأصناف', 'version' => 4,
            'required' => ['id', 'name', 'write_date'],
            'optional' => ['default_code', 'barcode', 'categ_id', 'active', 'is_storable', 'detailed_type', 'type', 'uom_id']],
        // قائمةٌ قصيرةٌ تُقرأ كلُّها كلَّ مرّة: حجمُ الوحدة يتبدّل بتبدّل ما عُرّفت به. ولا تُقرأ إلا لمن فُعّل مخزونُه
        'uoms' => ['model' => 'uom.uom', 'table' => 'odoo_uoms', 'label' => 'وحدات القياس', 'for' => 'stock', 'whole' => true,
            'required' => ['id', 'name', 'write_date'],
            // الفئةُ ومعاملُها حتى ١٨، ثم شجرةٌ من وحدةٍ إلى وحدة
            'optional' => ['category_id', 'factor', 'factor_inv', 'relative_uom_id', 'parent_path']],
        'partners' => ['model' => 'res.partner', 'table' => 'odoo_partners', 'label' => 'أسماء العملاء',
            'required' => ['id', 'name', 'write_date'],
            'optional' => ['country_code', 'country_id', 'commercial_partner_id']],

        'accounts' => ['model' => 'account.account', 'table' => 'odoo_accounts', 'label' => 'دليل الحسابات', 'area' => 'books', 'version' => 2,
            'required' => ['id', 'name', 'code', 'write_date'],
            // نوعُ الحساب `account_type` منذ ١٦، وقبلها ثلاثةُ حقول. والشركةُ `company_ids` منذ ١٨. و`active` منذ ١٩
            'optional' => ['account_type', 'user_type_id', 'internal_type', 'internal_group', 'company_id', 'company_ids', 'deprecated', 'active', 'reconcile']],
        'journals' => ['model' => 'account.journal', 'table' => 'odoo_journals', 'label' => 'دفاتر اليوميّة', 'area' => 'books', 'version' => 2,
            'required' => ['id', 'name', 'type', 'company_id', 'write_date'],
            // حسابُ التعليق في دفتر البنك منذ ١٤
            'optional' => ['currency_id', 'default_account_id', 'suspense_account_id', 'active']],
        // الضريبةُ بنوعها ونسبتها. قائمةٌ قصيرةٌ تُقرأ كلُّها كلَّ مرّة
        'taxes' => ['model' => 'account.tax', 'table' => 'odoo_taxes', 'label' => 'الضرائب', 'area' => 'books', 'whole' => true,
            'required' => ['id', 'name', 'company_id', 'amount_type', 'type_tax_use', 'write_date'],
            // أهي في السعر؟ منذ ١٩ من الضريبة ومن إعداد الشركة معاً، و`price_include` يقول الحاصل
            'optional' => ['amount', 'tax_group_id', 'price_include', 'active']],
        'payments' => ['model' => 'account.payment', 'table' => 'odoo_payments', 'label' => 'الدفعات', 'area' => 'books',
            'required' => ['id', 'company_id', 'amount', 'currency_id', 'state', 'payment_type', 'date', 'write_date'],
            // التحويلُ الداخليّ حقلٌ صريحٌ حتى ١٧، ثم يُعرف من الدفعة المقابلة
            'optional' => ['name', 'partner_type', 'partner_id', 'journal_id', 'move_id', 'is_internal_transfer', 'paired_internal_transfer_payment_id']],
        'stock' => ['model' => 'stock.quant', 'table' => 'odoo_stock_levels', 'label' => 'كميّات المخزون', 'area' => 'stock',
            'required' => ['id', 'product_id', 'location_id', 'company_id', 'quantity', 'write_date'],
            'optional' => ['reserved_quantity']],
        'purchases' => ['model' => 'purchase.order', 'table' => 'odoo_purchase_orders', 'label' => 'أوامر الشراء', 'area' => 'purchases',
            'required' => ['id', 'name', 'company_id', 'partner_id', 'date_order', 'state', 'currency_id', 'amount_untaxed', 'amount_tax', 'amount_total', 'write_date'],
            'optional' => ['date_planned']],
        'purchase_lines' => ['model' => 'purchase.order.line', 'table' => 'odoo_purchase_order_lines', 'label' => 'بنود أوامر الشراء', 'area' => 'purchases', 'parent' => 'purchases', 'version' => 2,
            'required' => ['id', 'order_id', 'company_id', 'product_id', 'product_qty', 'price_subtotal', 'write_date'],
            'optional' => ['qty_received', 'date_planned', 'display_type', 'product_uom_id', 'product_uom']],
        'ledger' => ['model' => 'account.move.line', 'table' => 'odoo_ledger_lines', 'label' => 'سطور الدفتر', 'area' => 'books', 'page' => 1000, 'index' => 5000, 'version' => 3, 'link' => 'purchase_line_id',
            'required' => ['id', 'move_id', 'company_id', 'account_id', 'date', 'debit', 'credit', 'parent_state', 'write_date'],
            // نوعُ القيد على السطر منذ ١٦، وقبلها يُقرأ من القيد نفسِه (`MirrorSync::kindsOfMoves`). و`purchase_line_id` مع تطبيق المشتريات
            'optional' => ['move_name', 'move_type', 'journal_id', 'partner_id', 'date_maturity', 'currency_id', 'amount_currency', 'tax_line_id', 'tax_group_id', 'purchase_line_id', 'tax_base_amount', 'tax_repartition_line_id']],
        'reconciles' => ['model' => 'account.partial.reconcile', 'table' => 'odoo_reconciles', 'label' => 'التسويات', 'area' => 'books', 'page' => 1000, 'index' => 5000,
            'required' => ['id', 'debit_move_id', 'credit_move_id', 'amount', 'company_id', 'write_date'],
            'optional' => ['max_date']],
    ];

    /** يُقرأ ولا يُحفظ: القيودُ التي تبدّلت، لتُعاد قراءةُ سطورها كلِّها. والمتبقّي من سطور الذمم كما يقوله أودو، ليُقابَل بما نحسبه من التسويات */
    private const ASIDE = [
        'ledger_moves' => ['model' => 'account.move', 'table' => '', 'label' => 'القيود', 'area' => 'books',
            'required' => ['id', 'company_id', 'move_type', 'write_date'], 'optional' => []],
        'residuals' => ['model' => 'account.move.line', 'table' => 'odoo_ledger_lines', 'label' => 'المتبقّي من سطور الذمم', 'area' => 'books',
            'required' => ['id', 'move_id', 'company_id', 'account_id', 'date', 'amount_residual', 'parent_state', 'write_date'], 'optional' => []],
    ];

    /** البنودُ ⇒ حقلُ مستندها في أودو */
    public const PARENT_FIELD = ['order_lines' => 'order_id', 'invoice_lines' => 'move_id', 'purchase_lines' => 'order_id', 'ledger' => 'move_id'];

    /** المستندُ ⇒ بنودُه وعمودُه فيها: تُطابَق معه حين يتبدّل */
    public const LINES = ['orders' => ['order_lines', 'order_id'], 'invoices' => ['invoice_lines', 'invoice_id'], 'purchases' => ['purchase_lines', 'purchase_id']];

    /** كياناتُ أرقام المبيعات: عمودُ شركةٍ فيها، وتُطابَق أرقامُها دوريّاً لكشف المحذوف */
    public const FIGURES = ['orders', 'order_lines', 'invoices', 'invoice_lines'];

    /** @return array{model: string, table: string, label: string, required: list<string>, optional: list<string>, parent?: string, area?: string, page?: int, index?: int, version?: int, for?: string, whole?: bool, link?: string} */
    public static function spec(string $entity): array
    {
        return self::SPECS[$entity] ?? self::ASIDE[$entity] ?? throw new \InvalidArgumentException("كيانٌ غيرُ معروف: {$entity}");
    }

    /** كياناتُ المجالات بترتيبها @return list<string> */
    public static function ofAreas(?string $area = null): array
    {
        return array_keys(array_filter(self::SPECS, fn (array $s) => isset($s['area']) && ($area === null || $s['area'] === $area)));
    }

    /** نسخةُ قراءة الكيان: تُرفع حين يُقرأ منه حقلٌ جديد، فيُعاد جلبُ ما استُورد قبلها */
    public static function version(string $entity): int
    {
        // بلا عمود التكلفة تبقى النسخةُ السابقة: يُعاد الجلبُ حين تُشغَّل الهجرةُ لا قبلها
        if ($entity === 'order_lines' && ! hub_has_col('odoo_sales_order_lines', 'unit_cost')) return 2;
        if ($entity === 'ledger' && ! hub_has_col('odoo_ledger_lines', 'tax_odoo_id')) return 1;
        if ($entity === 'ledger' && ! (hub_has_col('odoo_ledger_lines', 'purchase_line_odoo_id') && hub_has_col('odoo_ledger_lines', 'tax_base'))) return 2;
        if ($entity === 'invoice_lines' && ! hub_has_col('odoo_invoice_lines', 'sale_line_odoo_ids')) return 1;

        return self::spec($entity)['version'] ?? 1;
    }

    /**
     * ما يخصّ الكيانَ من سجلات نموذجه.
     *
     * @param  list<string>  $fields  الحقولُ المتاحة في هذه القاعدة
     * @param  list<int>  $companies
     * @param  list<int>  $above  الشركاتُ التي هذه فرعٌ منها: دليلُ حساباتها دليلُه
     * @return list<array{0: string, 1: string, 2: mixed}>
     */
    public static function domain(string $entity, array $fields, array $companies, array $above = []): array
    {
        $own = ['company_id', 'in', $companies];

        return match ($entity) {
            'orders', 'journals', 'taxes', 'payments', 'purchases', 'reconciles', 'ledger_moves' => [$own],
            // الأقسامُ والملاحظاتُ نصٌّ حرٌّ بلا مبلغ
            'order_lines', 'purchase_lines' => in_array('display_type', $fields, true) ? [$own, ['display_type', '=', false]] : [$own],
            'invoices' => [$own, ['move_type', 'in', self::MOVES]],
            // بنودُ المستند وحدها، لا سطورُ القيد (الذمّة والضريبة وتكلفةُ المبيع). والتمييزُ حتى الإصدار ١٥ بحقلٍ آخر
            'invoice_lines' => [$own, ['move_id.move_type', 'in', self::MOVES], ...(in_array('exclude_from_invoice_tab', $fields, true)
                ? [['exclude_from_invoice_tab', '=', false], ['display_type', '=', false]] : [['display_type', '=', 'product']])],
            // عناوينُ الفاتورة وملاحظاتُها سطورٌ بلا حساب. وكلُّ سطرٍ له مبلغٌ له حساب
            'ledger', 'residuals' => [$own, ['account_id', '!=', false]],
            'accounts' => [[in_array('company_ids', $fields, true) ? 'company_ids' : 'company_id', 'in', [...$companies, ...$above]]],
            // الموقعُ الداخليّ وحدَه: ما عند العميل والمورّد وفي الطريق ليس مخزوناً
            'stock' => [$own, ['location_id.usage', '=', 'internal']],
            default => [],
        };
    }

    /**
     * ما تبدّل منذ لحظة. وحالُ الدفعة حتى أودو ١٧ حالُ قيدها، فتبدُّلُها لا يمسّ وقتَ تعديل الدفعة نفسِها.
     *
     * @param  list<string>  $fields
     * @return list<string|array{0: string, 1: string, 2: string}>
     */
    public static function since(string $entity, array $fields, string $utc): array
    {
        $own = ['write_date', '>=', $utc];

        return $entity === 'payments' && in_array('move_id', $fields, true) ? ['|', ['move_id.write_date', '>=', $utc], $own] : [$own];
    }
}
