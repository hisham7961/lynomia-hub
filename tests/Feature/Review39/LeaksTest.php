<?php

namespace Tests\Feature\Review39;

use App\Support\Insights\Books\Audit\AuditCatalogue;
use App\Support\Insights\Books\Audit\BooksAudit;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Books\BooksCase;

class LeaksTest extends BooksCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->chart();
        $this->partner(7, 'عميل سين');
        $this->product(1, 'صنف أ');
        CompanyFeatures::set($this->owner, BooksAudit::FEATURE, $this->co->id, true, 'ت');
    }

    private function sold(string $name, array $x, array ...$lines): string
    {
        return $this->order('2026-05-03', array_map(fn (array $l) => [1, $l[0], ['quantity' => $l[1], 'unit_cost' => $l[2]]], $lines), ['name' => $name] + $x);
    }

    private function found(string $check): array
    {
        return DB::table('books_findings')->where('check_key', $check)->whereNull('gone_at')->orderBy('reference')->pluck('reference')->all();
    }

    /** ردُّ بضاعةٍ بيعت بربح ليس بيعاً بخسارة */
    public function test_a_return_of_goods_sold_at_a_profit_is_not_a_sale_below_cost(): void
    {
        CompanyFeatures::set($this->owner, AuditCatalogue::LEAKS, $this->co->id, true, 'ت');
        $this->sold('SALE', [], ['100', '2', '30']);
        $this->sold('RETURN', [], ['-100', '-2', '30']);
        BooksAudit::run($this->co->id);
        $this->assertSame([], $this->found('sold_below_cost'));
    }

    public function test_free_lines_and_two_currencies(): void
    {
        CompanyFeatures::set($this->owner, AuditCatalogue::LEAKS, $this->co->id, true, 'ت');
        $this->sold('GIFT-OK', [], ['100', '2', '30'], ['0', '1', '10']);
        $this->sold('GIFT-LOSS', [], ['60', '2', '30'], ['0', '1', '10']);
        $this->sold('USD-LOSS', ['currency_code' => 'USD'], ['50', '1', '60']);
        BooksAudit::run($this->co->id);
        $this->assertSame(['GIFT-LOSS', 'USD-LOSS'], $this->found('sold_below_cost'));
        $this->assertSame('USD', DB::table('books_findings')->where('reference', 'USD-LOSS')->value('currency_code'));
    }

    /** المطفأةُ لا تغيّر شيئاً في التدقيق القائم */
    public function test_with_the_feature_off_the_audit_looks_at_the_same_years_as_before(): void
    {
        BooksAudit::run($this->co->id);
        $before = DB::table('books_checks')->distinct()->orderBy('from_day')->pluck('from_day')->all();
        DB::table('books_checks')->delete();
        $this->order('2023-02-03', [[1, '10', []]], ['name' => 'OLD']);
        BooksAudit::run($this->co->id);
        $this->assertSame($before, DB::table('books_checks')->distinct()->orderBy('from_day')->pluck('from_day')->all());
    }

    public function test_partial_returns_and_discounts_written_as_a_negative_quantity(): void
    {
        CompanyFeatures::set($this->owner, AuditCatalogue::LEAKS, $this->co->id, true, 'ت');
        $this->sold('PART-OK', [], ['100', '10', '6'], ['-50', '-5', '6']);
        $this->sold('PART-LOSS', [], ['50', '10', '6'], ['-10', '-2', '6']);
        $this->sold('USD-RETURN', ['currency_code' => 'USD'], ['-100', '-10', '6']);
        $this->sold('DISCOUNT-QTY1', [], ['100', '10', '9'], ['-20', '1', '0']);
        BooksAudit::run($this->co->id);
        $this->assertSame(['DISCOUNT-QTY1', 'PART-LOSS'], $this->found('sold_below_cost'));
    }

    /** خصمٌ كُتب بنداً بكميّةٍ سالبة: المبيعُ ٨٠ والتكلفةُ ٩٠ */
    public function test_a_discount_written_as_minus_one_still_counts(): void
    {
        CompanyFeatures::set($this->owner, AuditCatalogue::LEAKS, $this->co->id, true, 'ت');
        $this->sold('DISCOUNT-MINUS', [], ['100', '10', '9'], ['-20', '-1', '0']);
        BooksAudit::run($this->co->id);
        $this->assertSame(['DISCOUNT-MINUS'], [...$this->found('sold_below_cost'), ...$this->found('cost_missing')]);
    }
}
