<?php

namespace Tests\Feature\Review43;

use App\Models\User;
use App\Support\Finance\Closing\ClosingBalances;
use App\Support\Finance\Closing\Closings;
use App\Support\Finance\Closing\PeriodLock;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Books\BooksCase;

/** مراجعة ٤٣، E-070: ما لا يُعرف لا يُكتب صفراً، وما وُقّع لا يتبدّل */
class ClosingBalancesAttackTest extends BooksCase
{
    private User $asker;

    private User $signer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->story();
        foreach ([Closings::FEATURE, ClosingBalances::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, $this->co->id, true, 'تجربة');
        $m = array_replace($this->booksMatrix(cash: true), ['entries' => ['v' => 1, 'e' => 1]]);
        $this->asker = $this->reader([$this->co->id], $m);
        $this->signer = $this->reader([$this->co->id], $m, ['flags' => ['approve' => 1]]);
    }

    private function close(): string
    {
        $this->assertTrue(Closings::act($this->asker, $this->co->id, 'ask', ['through' => '2026-05-31'])['ok']);
        $id = (string) DB::table(PeriodLock::TABLE)->where('state', 'asked')->value('id');
        $this->assertTrue(Closings::act($this->signer, $this->co->id, 'approve', ['id' => $id])['ok']);

        return $id;
    }

    private function page(string $id): array
    {
        return (array) ClosingBalances::page($this->signer, $this->co->id, $id);
    }

    /** شركةٌ ثانيةٌ في أودو رُبطت بعد الإقفال ولها 700 منذ يناير: لم تُقَس عند الإقفال، فلا يُقال «كان صفراً ثم تبدّل» */
    public function test_a_source_linked_after_the_closing_was_not_zero_when_it_was_closed(): void
    {
        $id = $this->close();
        $two = $this->source($this->co, 'KWD', 2, $this->src->connection_id);
        $this->booksOn($this->co, $two, '2026-06-15 06:00:00');
        $this->chart($two);
        $this->entry('2026-01-05', [[10, '700', '0'], [30, '0', '700']], [], $two);
        $p = $this->page($id);
        $zero = array_filter($p['differs'] ?? [], fn (array $d) => $d['kept'] === '0.000');
        $this->assertSame([], array_values($zero), 'حسابُ شركةٍ لم تكن مربوطةً يُعرض «عند الإقفال 0.000»');
    }

    /** قيدٌ وصل نصفُه: 50 مدين بلا دائن. الميزانُ يقولها، والنسخةُ الموقّعةُ تُحفظ ولا تقولها */
    public function test_a_version_taken_of_books_that_do_not_balance_says_so(): void
    {
        $this->entry('2026-05-25', [[60, '50', '0']]);
        $p = $this->page($this->close());
        $sum = array_reduce($p['kept'], fn ($s, $k) => $s->plus($k['amount']), \Brick\Math\BigDecimal::zero());
        $this->assertSame('50.000', (string) $sum);
        $this->assertNotNull($p['note'] ?? $p['stop'], 'أرصدةٌ مجموعُها 50 حُفظت ووُقّعت بلا كلمة');
    }

    public function test_changed_archived_and_renamed_accounts_currency_and_a_moved_company(): void
    {
        $id = $this->close();
        $kept = $this->page($id)['kept'];
        DB::table('odoo_accounts')->where('odoo_id', 60)->update(['name' => 'صيانة', 'code' => '6999', 'kind' => 'expense_direct_cost']);
        DB::table('odoo_accounts')->where('odoo_id', 12)->update(['removed_at' => now()]);
        $p = $this->page($id);
        $this->assertSame([$kept, [], true], [$p['kept'], $p['differs'], $p['intact']]);
        DB::table('odoo_ledger_lines')->update(['currency_code' => 'USD']);
        $p = $this->page($id);
        $this->assertSame([$kept, null, 'KWD'], [$p['kept'], $p['differs'], $p['currency']]);
        $this->assertStringContainsString('تبدّلت عملةُ', (string) $p['now']);
        DB::table('odoo_ledger_lines')->where('account_odoo_id', 60)->update(['currency_code' => 'KWD']);
        $this->assertNull($this->page($id)['differs'], 'عملتان');
        DB::table('odoo_ledger_lines')->update(['currency_code' => 'KWD']);
        $b = $this->company('باء');
        foreach ([Closings::FEATURE, ClosingBalances::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, $b->id, true, 'تجربة');
        $this->booksOn($b, $this->src, '2026-06-15 06:00:00');
        $this->src->update(['company_id' => $b->id]);
        $p = $this->page($id);
        $this->assertSame([$kept, null], [$p['kept'] ?: $kept, $p['differs']]);
        $far = $this->reader([$b->id], array_replace($this->booksMatrix(cash: true), ['entries' => ['v' => 1]]));
        $this->assertNull(ClosingBalances::page($far, $this->co->id, $id));
        $this->assertNull(ClosingBalances::page($far, $b->id, $id));
    }
}
