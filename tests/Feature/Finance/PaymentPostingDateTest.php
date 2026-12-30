<?php

namespace Tests\Feature\Finance;

use App\Models\FinDocument;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** قيدُ الدفعة بتاريخ الدفعة، والشهرُ المقفلُ لا يدخله قيدٌ جديد */
class PaymentPostingDateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        foreach ([['1010', 'الصندوق'], ['1020', 'البنك'], ['4100', 'المبيعات'], ['5200', 'مصروفات']] as [$c, $n]) {
            LedgerAccount::create(['code' => $c, 'name' => $n, 'type' => 'أصول']);
        }
        $this->artisan('hub:set', ['key' => 'finance.accounts', 'value' => json_encode(['cash' => '1010', 'bank' => '1020', 'sales' => '4100', 'exp' => '5200'])]);
        $this->artisan('hub:set', ['key' => 'finance.auto_journal', 'value' => '1']);
        Carbon::setTestNow('2026-02-03 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pay(string $no, ?string $day): JournalEntry
    {
        $doc = FinDocument::create(['doc_no' => $no, 'kind' => 'فاتورة مبيعات', 'total' => 100, 'paid' => 0, 'state' => 'مرسلة']);
        $this->actingAs($this->owner)->post("/fin/{$doc->id}/act", array_filter(['do' => 'pay', 'amount' => 40, 'payDate' => $day]))->assertRedirect();

        return JournalEntry::where('fin_id', $doc->id)->sole();
    }

    public function test_the_entry_carries_the_payment_date_and_never_a_future_one(): void
    {
        $late = $this->pay('INV-1', '2026-01-28');
        $this->assertSame('2026-01-28', $late->date->toDateString());
        $this->assertStringStartsWith('2026-02-03', (string) $late->meta['posted_at']);
        $this->assertSame('2026-02-03', $this->pay('INV-2', null)->date->toDateString());
        $this->assertSame('2026-02-03', $this->pay('INV-3', '2026-03-01')->date->toDateString());
    }

    public function test_a_closed_month_moves_the_entry_to_the_first_open_day_and_says_so(): void
    {
        $this->artisan('hub:set', ['key' => 'finance.closed_through', 'value' => '2026-01-31']);
        $e = $this->pay('INV-1', '2026-01-28');
        $this->assertSame('2026-02-01', $e->date->toDateString());
        $this->assertStringContainsString('2026-01-28', (string) $e->description);
        $this->assertStringNotContainsString('مقفلة', (string) $this->pay('INV-2', '2026-02-02')->description);
    }

    public function test_a_manual_entry_inside_the_closed_month_is_refused_and_an_unreadable_date_is_not_saved(): void
    {
        $this->artisan('hub:set', ['key' => 'finance.closed_through', 'value' => '2026-01-31']);
        foreach (['2026-01-31' => 'مسودة', '2026-02-01' => 'مرحّل'] as $day => $state) {
            $e = JournalEntry::create(['doc_no' => 'JE-' . $day, 'date' => $day, 'state' => 'مسودة']);
            foreach ([['1010', 5, 0], ['4100', 0, 5]] as [$code, $debit, $credit]) {
                JournalLine::create(['entry_id' => $e->id, 'acc_id' => LedgerAccount::where('code', $code)->value('id'), 'debit' => $debit, 'credit' => $credit]);
            }
            $this->actingAs($this->owner)->post("/entry/{$e->id}/post");
            $this->assertSame($state, $e->fresh()->state, $day);
        }
        $this->artisan('hub:set', ['key' => 'finance.closed_through', 'value' => '31/1/2026'])->assertFailed();
    }
}
