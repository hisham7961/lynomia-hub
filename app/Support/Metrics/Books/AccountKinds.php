<?php

namespace App\Support\Metrics\Books;

/**
 * أين يقف كلُّ نوعِ حسابٍ في القوائم — من تصنيف أودو وحدَه، لا من رمز الحساب ولا اسمه: معناهما يختلف من دليلٍ إلى آخر.
 * وما ليس هنا لا يُخمَّن: يظهر في سطرٍ مستقلٍّ بمبلغه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Reporting/Statements/{Accounts,CashMovement,ProfitAndLoss}.php
 */
final class AccountKinds
{
    public const RECEIVABLE = 'asset_receivable';
    public const PAYABLE = 'liability_payable';
    public const CASH = 'asset_cash';
    public const OFF_BALANCE = 'off_balance';

    /** الموضعُ لما لا نوعَ له أو لا نعرف نوعَه */
    public const UNPLACED = 'unplaced';

    /** نوعُ الحساب ⇒ [القسم، الاسم، قسمُه في حركة النقد، اسمُه فيها] */
    private const KINDS = [
        'asset_cash' => ['assets', 'النقد في الصندوق والبنوك', null, null],
        'asset_receivable' => ['assets', 'ذمم العملاء', 'operating', 'من العملاء'],
        'asset_prepayments' => ['assets', 'مصروفات مدفوعة مقدّماً', 'operating', 'مصروفات مدفوعة مقدّماً'],
        'asset_current' => ['assets', 'أصول متداولة أخرى', 'operating', 'حسابات وسيطة وأصول متداولة أخرى'],
        'asset_fixed' => ['assets', 'أصول ثابتة', 'investing', 'أصول ثابتة'],
        'asset_non_current' => ['assets', 'أصول غير متداولة أخرى', 'investing', 'أصول غير متداولة أخرى'],
        'liability_payable' => ['liabilities', 'ذمم المورّدين', 'operating', 'إلى المورّدين'],
        'liability_credit_card' => ['liabilities', 'بطاقات الائتمان', 'operating', 'بطاقات الائتمان'],
        'liability_current' => ['liabilities', 'التزامات متداولة أخرى', 'operating', 'ضرائب والتزامات متداولة أخرى'],
        'liability_non_current' => ['liabilities', 'التزامات غير متداولة', 'financing', 'قروض والتزامات غير متداولة'],
        'equity' => ['equity', 'رأس المال والاحتياطيّات', 'financing', 'رأس المال والاحتياطيّات'],
        'equity_retained' => ['equity', 'أرباح محتجزة', 'financing', 'أرباح محتجزة'],
        'equity_unaffected' => ['equity', 'حساب الأرباح غير الموزّعة', 'financing', 'حساب الأرباح غير الموزّعة'],
        'income' => ['income', 'إيرادات النشاط', 'operating', 'إيرادات قُبضت مباشرة'],
        'income_other' => ['income', 'إيرادات أخرى', 'operating', 'إيرادات أخرى قُبضت مباشرة'],
        'expense_direct_cost' => ['cost_of_sales', 'تكلفة المبيعات', 'operating', 'تكلفة مبيعات دُفعت مباشرة'],
        'expense' => ['operating_expenses', 'مصروفات تشغيليّة', 'operating', 'مصروفات دُفعت مباشرة'],
        'expense_other' => ['operating_expenses', 'مصروفات أخرى', 'operating', 'مصروفات أخرى دُفعت مباشرة'],
        'expense_depreciation' => ['operating_expenses', 'الإهلاك', 'operating', 'قُيّد مقابل الإهلاك'],
        'off_balance' => ['off_balance', 'خارج الميزانية', self::UNPLACED, 'حسابات خارج الميزانية'],
    ];

    /** أقسامُ قائمة الدخل: الاسمُ، وسطرُ مجموعها */
    public const RESULT = [
        'income' => ['الإيرادات', 'إيراد الدفاتر'],
        'cost_of_sales' => ['تكلفة المبيعات', 'مجموع تكلفة المبيعات'],
        'operating_expenses' => ['المصروفات', 'مجموع المصروفات'],
    ];

    public const BALANCE = ['assets' => 'الأصول', 'liabilities' => 'الالتزامات', 'equity' => 'حقوق الملكيّة'];

    public const CASH_FLOW = ['operating' => 'التشغيل', 'investing' => 'الاستثمار', 'financing' => 'التمويل', self::UNPLACED => 'غير مصنَّفة'];

    public static function place(?string $kind): string
    {
        return self::KINDS[$kind ?? ''][0] ?? self::UNPLACED;
    }

    public static function isResult(?string $kind): bool
    {
        return isset(self::RESULT[self::place($kind)]);
    }

    /** أنواعٌ لا يُستخرج منها رصيدُ البنوك: ما عداها يُجمع مع الربح والذمم فيبقى النقد @return list<string> */
    public static function besideCash(): array
    {
        return array_keys(array_filter(self::KINDS, fn (array $k, string $kind) => isset(self::RESULT[$k[0]]) || in_array($kind, [self::RECEIVABLE, self::PAYABLE], true), ARRAY_FILTER_USE_BOTH));
    }

    public static function label(?string $kind): string
    {
        return self::KINDS[$kind ?? ''][1] ?? (($kind ?? '') === '' ? 'بلا نوعٍ في أودو' : "نوعٌ لا موضعَ له: {$kind}");
    }

    /** @return array{0: string, 1: string} قسمُه في حركة النقد واسمُه فيها */
    public static function cashFlow(?string $kind): array
    {
        $k = self::KINDS[$kind ?? ''] ?? null;

        return $k === null || $k[2] === null ? [self::UNPLACED, self::label($kind)] : [$k[2], (string) $k[3]];
    }

    /** أنواعُ قسمٍ بترتيب طباعتها @return list<string> */
    public static function in(string $place): array
    {
        return array_keys(array_filter(self::KINDS, fn ($k) => $k[0] === $place));
    }

    public static function known(?string $kind): bool
    {
        return isset(self::KINDS[$kind ?? '']);
    }
}
