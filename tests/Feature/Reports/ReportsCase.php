<?php

namespace Tests\Feature\Reports;

use App\Models\User;
use Tests\Feature\Books\BooksCase;

/** شركةٌ لها دفترٌ ومبيعاتٌ ومخزونٌ وعملاء، تُقرأ في ١٥ يونيو ٢٠٢٦ */
abstract class ReportsCase extends BooksCase
{
    protected const MATRIX = ['fin' => ['v' => 1, 'export' => 1], 'entries' => ['v' => 1, 'export' => 1], 'stock' => ['v' => 1, 'export' => 1], 'clients' => ['v' => 1]];

    /** كلُّ ما يُشغَّل */
    protected const KEYS = ['profit', 'balance', 'trial', 'cashflow', 'receivable', 'payable', 'receipts', 'cash', 'sales_confirmed', 'sales_invoiced', 'classes', 'customers', 'lapsed', 'stock'];

    protected function world(): void
    {
        $this->story();
        $this->supplied();
        $this->product(1, 'شاشة عرض');
        $this->product(2, 'كابل');
        $this->item(3, 'حامل');
        $this->stock(3, '14');
        $this->customer(7, 'مجموعة الندى');
        $this->customer(9, 'مؤسسة الساحل');
        foreach ([['2025-08-10', 9, '410.125'], ['2026-04-12', 7, '300.5'], ['2026-05-04', 7, '777.333'], ['2026-05-25', 9, '61.007']] as [$day, $who, $sum]) {
            $this->order($day, [[1, $sum]], ['partner_odoo_id' => $who]);
        }
        $this->customer(11, 'دار الخليج');
        foreach (['2026-02-01', '2026-02-11', '2026-02-21', '2026-03-03'] as $day) $this->order($day, [[2, '88.45']], ['partner_odoo_id' => 11]);   // توقّفت
        $this->invoice('2026-05-05', '777.333', [[1, '777.333']], ['partner_odoo_id' => 7]);
    }

    protected function manager(): User
    {
        $u = $this->reader([$this->co->id], self::booksMatrix(true, true) + self::MATRIX);
        $u->role->update(['matrix' => array_replace_recursive((array) $u->role->matrix, self::MATRIX)]);

        return $u->fresh('role');
    }
}
