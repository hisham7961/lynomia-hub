<?php

namespace Tests\Feature\Review4;

use App\Models\Budget;
use App\Models\User;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Metrics\Planning\BudgetReading;
use App\Support\Metrics\Planning\CashAhead;
use App\Support\Metrics\Planning\Levers;
use App\Support\Metrics\Planning\Track;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** بياناتٌ صغيرةٌ يُحسب جوابُها على الورق، لاختبارات مراجعة التخطيط */
trait OnPaper
{
    // ── النقد ──

    /** دفترٌ فيه رأسُ المال في البنك ولا شيءَ غيرُه */
    protected function capital(string $v = '10000'): void
    {
        $this->chart();
        $this->entry('2025-01-01', [[1, $v, '0'], [8, '0', $v]]);
    }

    protected function recur(string $name, string $next, string $amount, string $cycle = 'شهري'): string
    {
        DB::table('recurring_docs')->insert(['id' => $id = (string) Str::uuid(), 'name' => $name, 'kind' => 'مصروف', 'amount' => $amount, 'currency' => 'KWD', 'cycle' => $cycle, 'next' => $next, 'company_id' => $this->co->id, 'status' => 'مفعّل', 'auto_post' => false,
            'version' => 1, 'archived' => false, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    protected function obligation(string $contract, string $title, string $due, string $amount, string $currency = 'د.ك'): void
    {
        DB::table('contracts')->insert(['id' => $c = (string) Str::uuid(), 'title' => $contract, 'type' => 'عقد مورد', 'value' => $amount, 'currency' => 'د.ك', 'status' => 'ساري', 'company_id' => $this->co->id, 'version' => 1, 'archived' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('contract_obligations')->insert(['id' => (string) Str::uuid(), 'title' => $title, 'contract_id' => $c, 'due' => $due, 'amount' => $amount, 'currency' => $currency, 'status' => 'قائم', 'company_id' => $this->co->id, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** النقدُ القادم كما يُقرأ الآن، بلا ما حُفظ @return array<string, mixed> */
    protected function cash(?Levers $x = null): array
    {
        Cache::flush();
        $r = CashAhead::forCompany($this->co->id)->run($x);
        $this->assertSame('ok', $r['state'], (string) $r['reason']);

        return $r;
    }

    /** الرصيدُ بعد 13 أسبوعاً ممّا هو مسجَّل */
    protected function recordedEnd(): string
    {
        return $this->cash()['recorded']['end'];
    }

    protected static function gap(string $a, string $b): string
    {
        return (string) BigDecimal::of($b)->minus($a)->toScale(3);
    }

    // ── الموازنة ──

    /** @return array<string, array{amount: string, quantity: ?string}> */
    protected static function twelve(string $amount, ?string $quantity = null, string $year = '2026-01'): array
    {
        return array_fill_keys(BudgetPlan::months($year), ['amount' => $amount, 'quantity' => $quantity]);
    }

    /** موازنةٌ كتبها وأرسلها واحد، واعتمدها المالك @param array<string, array{amount: string, quantity: ?string}> $rows */
    protected function planned(array $rows, string $basis = Basis::SALES, string $year = '2026-01', ?User $by = null): Budget
    {
        $w = $by ?? $this->owner;
        $b = Budget::findOrFail(BudgetPlan::save($w, $this->co->id, $basis, $year, 'KWD', $rows, null)->budget_id);
        BudgetPlan::submit($w, $b);
        BudgetPlan::approve($this->owner, $b->refresh(), BudgetPlan::fingerprint($b, BudgetPlan::open($b)));

        return $b->refresh();
    }

    /** @return array<string, mixed> */
    protected function reading(?Budget $b, string $basis = Basis::SALES, string $year = '2026-01'): array
    {
        Cache::flush();
        $r = BudgetReading::of(Track::forCompany($this->co->id, $basis), $b, $year);
        $this->assertSame('ok', $r['state'], (string) $r['reason']);

        return $r;
    }
}
