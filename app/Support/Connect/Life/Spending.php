<?php

namespace App\Support\Connect\Life;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectBudget;
use App\Models\Connect\ConnectSpending;
use App\Support\Connect\Contracts\CountsWhatAskingCosts;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * هل يجوز سؤالٌ له كلفة: يُعدّ كلٌّ منها بالسعر الذي يسمّيه بيانُه قبل أن يُسأل، في حدود مبلغِ شهرٍ اتّفق عليه شخصان. وبلا
 * مبلغٍ، أو وقد نفد، أو حيث لا يُعرف السعر، لا يُسأل.
 *
 * ما صُرف محسوبٌ هنا. وما يحاسب به المزوّدُ تقوله فاتورتُه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Life/Spending.php
 */
final readonly class Spending implements CountsWhatAskingCosts
{
    public function mayAsk(ConnectAccount $account): bool
    {
        return $this->inForce($account) !== null;
    }

    public function whyNot(ConnectAccount $account, array $costs): ?string
    {
        return $this->why($account, $costs, $this->inForce($account), $this->thisMonth(...));
    }

    /** السطرُ مقفولٌ من السؤال عنه إلى زيادته: من اثنين يريدان آخرَ فلسٍ يأخذه واحد */
    public function count(ConnectAccount $account, array $costs): ?string
    {
        $currency = $costs['each']['currency'] ?? null;
        if ($currency === null) return $this->whyNot($account, $costs);
        $its = ['connect_account_id' => (string) $account->id, 'month' => self::month()->toDateString(), 'currency' => $currency];

        return DB::transaction(function () use ($account, $costs, $its): ?string {
            ConnectSpending::query()->insertOrIgnore([...$its, 'company_id' => (string) $account->company_id, 'questions' => 0, 'amount' => '0', 'created_at' => now(), 'updated_at' => now()]);
            $line = ConnectSpending::where($its)->lockForUpdate()->firstOrFail();
            $why = $this->why($account, $costs, $this->inForce($account), static fn (): ConnectSpending => $line);
            if ($why !== null) return $why;
            $line->update(['questions' => $line->questions + 1, 'amount' => (string) BigDecimal::of($line->amount)->plus($costs['each']['amount'] ?? '0')]);

            return null;
        }, 3);
    }

    /** ما بلغته أسئلةُ هذا الشهر بسعر الموصل */
    public function spent(ConnectAccount $account, string $currency): BigDecimal
    {
        return BigDecimal::of($this->thisMonth($account, $currency)->amount ?? '0');
    }

    public function thisMonth(ConnectAccount $account, string $currency): ?ConnectSpending
    {
        return ConnectSpending::query()->where('connect_account_id', $account->id)->where('month', self::month()->toDateString())->where('currency', $currency)->first();
    }

    public function inForce(ConnectAccount $account): ?ConnectBudget
    {
        return ConnectBudget::query()->where('connect_account_id', $account->id)->where('state', ConnectBudget::APPROVED)->first();
    }

    /**
     * @param  array{en: string, ar: string, each?: array{amount: string, currency: string}}  $costs
     * @param  Closure(ConnectAccount, string): ?ConnectSpending  $spent
     */
    private function why(ConnectAccount $account, array $costs, ?ConnectBudget $budget, Closure $spent): ?string
    {
        return match (true) {
            $budget === null => 'costs_without_a_budget',
            ! isset($costs['each']) || $costs['each']['currency'] !== $budget->currency => 'costs_without_a_price',
            BigDecimal::of($spent($account, $budget->currency)->amount ?? '0')->plus($costs['each']['amount'])->isGreaterThan($budget->amount) => 'costs_used_up',
            default => null,
        };
    }

    private static function month(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfMonth();
    }
}
