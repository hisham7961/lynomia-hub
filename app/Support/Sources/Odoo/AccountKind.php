<?php

namespace App\Support\Sources\Odoo;

/**
 * نوعُ الحساب بأسماء أودو ١٦ فما فوق، أيّاً كان الإصدار.
 *
 * حتى ١٥ كان النوعُ سجلّاً له اسم. والمنشأةُ قد تعيد تسميتَه أو تنشئ غيرَه، فلا يُؤخذ بالاسم إلا إن وافقته
 * المجموعةُ التي يقولها أودو. وما لم يُعرف يبقى null ولا يُخمَّن: حسابٌ يُوضع في غير قائمته يفسدها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Sync/Support/AccountKind.php
 */
final class AccountKind
{
    /** أنواعُ أودو ١٤ و١٥ كما تُسلَّم: الاسمُ ⇒ النوعُ ومجموعتُه */
    private const NAMED = [
        'Receivable' => ['asset_receivable', 'asset'], 'Payable' => ['liability_payable', 'liability'],
        'Bank and Cash' => ['asset_cash', 'asset'], 'Credit Card' => ['liability_credit_card', 'liability'],
        'Current Assets' => ['asset_current', 'asset'], 'Non-current Assets' => ['asset_non_current', 'asset'],
        'Prepayments' => ['asset_prepayments', 'asset'], 'Fixed Assets' => ['asset_fixed', 'asset'],
        'Current Liabilities' => ['liability_current', 'liability'], 'Non-current Liabilities' => ['liability_non_current', 'liability'],
        'Equity' => ['equity', 'equity'], 'Current Year Earnings' => ['equity_unaffected', 'equity'],
        'Income' => ['income', 'income'], 'Other Income' => ['income_other', 'income'],
        'Expenses' => ['expense', 'expense'], 'Depreciation' => ['expense_depreciation', 'expense'],
        'Cost of Revenue' => ['expense_direct_cost', 'expense'], 'Off-Balance Sheet' => ['off_balance', 'off_balance'],
    ];

    /** غرضُ الحساب في ١٤ و١٥ حيث يكفي وحدَه لمعرفة نوعه */
    private const BY_PURPOSE = [
        'receivable' => ['asset' => 'asset_receivable'],
        'payable' => ['liability' => 'liability_payable'],
        'liquidity' => ['asset' => 'asset_cash', 'liability' => 'liability_credit_card'],
    ];

    /** @param array<string, mixed> $r حسابٌ كما جاء من أودو */
    public static function of(array $r): ?string
    {
        if (($kind = OdooValue::string($r['account_type'] ?? null, 40)) !== null) return $kind;
        $group = OdooValue::string($r['internal_group'] ?? null);
        if ($group === 'off') $group = 'off_balance';
        $purpose = self::BY_PURPOSE[(string) OdooValue::string($r['internal_type'] ?? null)] ?? null;
        if ($purpose !== null) return $purpose[(string) $group] ?? null;
        [$named, $of] = self::NAMED[(string) OdooValue::label($r['user_type_id'] ?? null)] ?? [null, null];

        return $named !== null && $of === $group ? $named : null;
    }
}
