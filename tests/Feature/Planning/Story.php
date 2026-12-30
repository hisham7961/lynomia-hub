<?php

namespace Tests\Feature\Planning;

use App\Models\Company;
use App\Models\Mirror\OdooCompany;
use App\Support\Metrics\Planning\History;

/** دفترٌ مصنوع. و`story`: ثلاثون شهراً ثابتة: إيرادٌ 1000 وتكلفةٌ 600 تُدفع في يومها ومصروفٌ 100، والتحصيلُ بعد 25 يوماً. والنقدُ بقدر رأس المال */
trait Story
{
    /** دليلُ حساباتٍ صغير، والدفترُ مفعَّلٌ حتى أمس */
    protected function chart(?Company $c = null, ?OdooCompany $s = null): void
    {
        $this->booksOn($c, $s, '2026-09-09 20:59:59');
        foreach ([[1, '101', 'البنك', 'asset_cash'], [2, '121', 'العملاء', 'asset_receivable'], [3, '211', 'الموردون', 'liability_payable'], [4, '401', 'المبيعات', 'income'],
            [5, '501', 'تكلفة المبيعات', 'expense_direct_cost'], [6, '601', 'مصروفات', 'expense'], [7, '602', 'الإهلاك', 'expense_depreciation'], [8, '301', 'رأس المال', 'equity'], [9, '231', 'ضريبة', 'liability_current']] as [$id, $code, $name, $kind]) $this->account($id, $code, $name, $kind, $s);
    }

    /** فاتورةُ عميلٍ أو مورّد، ومعها سدادُها إن كان. موجبٌ على العميل */
    protected function bill(string $day, string $due, string $amount, ?string $paid = null, int $partner = 7, bool $supplier = false, ?OdooCompany $s = null): void
    {
        $x = ['partner_odoo_id' => $partner, 'move_type' => $supplier ? 'in_invoice' : 'out_invoice'];
        [$own] = $supplier ? $this->entry($day, [[3, '0', $amount, ['due_day' => $due]], [5, $amount, '0']], $x, $s) : $this->entry($day, [[2, $amount, '0', ['due_day' => $due]], [4, '0', $amount]], $x, $s);
        if ($paid === null) return;
        [$other] = $supplier ? $this->entry($paid, [[3, $amount, '0'], [1, '0', $amount]], ['partner_odoo_id' => $partner], $s) : $this->entry($paid, [[2, '0', $amount], [1, $amount, '0']], ['partner_odoo_id' => $partner], $s);
        $supplier ? $this->reconcile($other, $own, $amount, $paid, [], $s) : $this->reconcile($own, $other, $amount, $paid, [], $s);
    }

    protected function story(string $capital, ?OdooCompany $s = null, ?Company $c = null): void
    {
        $this->chart($c, $s);
        $this->entry('2024-01-01', [[1, $capital, '0'], [8, '0', $capital]], [], $s);
        for ($i = 0; $i < 30; $i++) {
            $m = History::shift('2024-03', $i);
            $due = date('Y-m-d', strtotime($m . '-10 UTC') + 86400 * 20);
            $paid = date('Y-m-d', strtotime($due . ' UTC') + 86400 * 5);
            $this->bill($m . '-10', $due, '1000', $paid <= '2026-09-09' ? $paid : null, 7, false, $s);
            $this->bill($m . '-10', $m . '-10', '600', $m . '-10', 501, true, $s);
            $this->entry($m . '-20', [[6, '100', '0'], [1, '0', '100']], [], $s);
            $this->order($m . '-10', [[null, '1000']], ['lines_subtotal' => '1000'], $s);
        }
    }
}
