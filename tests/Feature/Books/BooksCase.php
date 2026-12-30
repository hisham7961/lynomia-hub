<?php

namespace Tests\Feature\Books;

use App\Support\Finance\Currency;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** دفترٌ صغيرٌ لشركةٍ واحدة تُحسب أرقامُه على الورق */
abstract class BooksCase extends TestCase
{
    use MirrorFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
        $this->bootMirror();
        $this->booksOn(throughUtc: '2026-06-15 06:00:00');
    }

    protected function tearDown(): void
    {
        Currency::flush();
        parent::tearDown();
    }

    protected function chart(?\App\Models\Mirror\OdooCompany $s = null): void
    {
        foreach ([[10, '1010', 'البنك', 'asset_cash'], [12, '1200', 'العملاء', 'asset_receivable'], [21, '2100', 'المورّدون', 'liability_payable'], [30, '3000', 'رأس المال', 'equity'],
            [40, '4000', 'مبيعات', 'income'], [50, '5000', 'تكلفة البضاعة', 'expense_direct_cost'], [60, '6000', 'إيجار', 'expense']] as [$id, $code, $name, $kind]) $this->account($id, $code, $name, $kind, $s);
    }

    /**
     * نوفمبر ٢٠٢٥: رأسُ مالٍ ١٠٠٠، وبيعٌ نقديٌّ ٢٠٠. أبريل: بيعٌ نقديٌّ ٥٠٠.
     * مايو: فاتورةٌ آجلة ١٠٠٠٫٢٥٠ وتكلفتُها ٤٠٠٫١٠٠ على المورّد، وقُبض منها ٣٠٠، ودُفع إيجارٌ ١٥٠.
     */
    protected function story(?\App\Models\Mirror\OdooCompany $s = null): void
    {
        $this->chart($s);
        $this->entry('2025-11-01', [[10, '1000', '0'], [30, '0', '1000']], [], $s);
        $this->entry('2025-11-15', [[10, '200', '0'], [40, '0', '200']], [], $s);
        $this->entry('2026-04-10', [[10, '500', '0'], [40, '0', '500']], [], $s);
        [$inv] = $this->entry('2026-05-02', [[12, '1000.25', '0', ['due_day' => '2026-05-12', 'partner_odoo_id' => 7]], [40, '0', '1000.25']], ['move_type' => 'out_invoice'], $s);
        $this->entry('2026-05-03', [[50, '400.1', '0'], [21, '0', '400.1', ['due_day' => '2026-07-01', 'partner_odoo_id' => 8]]], ['move_type' => 'in_invoice'], $s);
        [, $pay] = $this->entry('2026-05-15', [[10, '300', '0'], [12, '0', '300', ['partner_odoo_id' => 7]]], [], $s);
        $this->reconcile($inv, $pay, '300', '2026-05-15', [], $s);
        $this->entry('2026-05-20', [[60, '150', '0'], [10, '0', '150']], [], $s);
    }
}
