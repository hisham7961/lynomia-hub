<?php

namespace App\Support\Connect\Life;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectBudget;
use App\Models\User;
use App\Support\Connect\Reading\Words;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;

/**
 * ما يجوز أن يكلّفه سؤالُ حسابٍ في شهرٍ من التقويم: يقول شخصٌ مبلغاً وسببَه، ولا يقوم حتى يوافق عليه آخر. وكم بقي منه
 * يقوله {@see Spending}.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Life/Budgets.php
 */
final readonly class Budgets
{
    private const MOST = '9999999999.99';

    public function __construct(private AccountDesk $desk) {}

    /** بعملة السعر الذي يسمّيه البيان */
    public function propose(ConnectAccount $account, string $amount, string $why, User $by): ConnectBudget
    {
        $costs = $this->desk->manifestOf($account)->costs();
        $why = Reason::of($why);
        $amount = self::sum($amount);
        if ($costs === null) throw NotSo::because('asking_is_free');
        $currency = $costs['each']['currency'] ?? throw NotSo::because('costs_without_a_price');

        $budget = null;
        $this->desk->move($account, null, function (ConnectAccount $now) use ($amount, $currency, $why, $by, &$budget): void {
            if ($now->isOver()) throw NotSo::because('account_is_over');
            if ($this->live($now)->where('state', ConnectBudget::PROPOSED)->exists()) throw NotSo::because('sum_waits_already');
            $budget = ConnectBudget::query()->create([
                'company_id' => (string) $now->company_id, 'connect_account_id' => (string) $now->id, 'version' => 1 + (int) ConnectBudget::query()->where('connect_account_id', $now->id)->max('version'),
                'amount' => $amount, 'currency' => $currency, 'why' => $why, 'proposed_by' => (string) $by->id, 'proposed_at' => now(),
            ]);
            $this->desk->written($now, 'budget_proposed', $now->state, $by, ['amount' => $amount, 'currency' => $currency, 'why' => $why]);
        });

        return $budget ?? throw NotSo::because('other');
    }

    /** يقرّر غيرُ من اقترحه، والذي قبله ينتهي به */
    public function decide(ConnectAccount $account, int $budget, bool $isApproved, User $by): ConnectAccount
    {
        return $this->desk->move($account, null, function (ConnectAccount $now) use ($budget, $isApproved, $by): void {
            $its = ConnectBudget::query()->where('connect_account_id', $now->id)->lockForUpdate()->findOrFail($budget);
            if ($now->isOver()) throw NotSo::because('account_is_over');
            if ($its->state !== ConnectBudget::PROPOSED) throw NotSo::because('already_decided');
            if ($isApproved && (string) $its->proposed_by === (string) $by->id) throw NotSo::because('not_your_own');
            if ($isApproved) $this->over($this->live($now)->where('state', ConnectBudget::APPROVED), $by);
            $its->update(['state' => $isApproved ? ConnectBudget::APPROVED : ConnectBudget::REFUSED, 'decided_by' => (string) $by->id, 'decided_at' => now()]);
            $this->desk->written($now, $isApproved ? 'budget_approved' : 'budget_refused', $now->state, $by, ['amount' => $its->amount, 'currency' => $its->currency]);
        });
    }

    /** لا يُسأل بعد الآن سؤالٌ له كلفة */
    public function end(ConnectAccount $account, User $by): ConnectAccount
    {
        return $this->desk->move($account, null, function (ConnectAccount $now) use ($by): void {
            if ($this->ends($now, $by)) $this->desk->written($now, 'budget_ended', $now->state, $by);
        });
    }

    /** @internal داخل {@see AccountDesk::move()} */
    public function ends(ConnectAccount $now, User $by): bool
    {
        return $this->over($this->live($now), $by);
    }

    /** @param  Builder<ConnectBudget>  $which */
    private function over(Builder $which, User $by): bool
    {
        return $which->toBase()->update(['state' => ConnectBudget::ENDED, 'live_state' => null, 'ended_at' => now(), 'ended_by' => (string) $by->id, 'updated_at' => now()]) > 0;
    }

    /** @return Builder<ConnectBudget> */
    private function live(ConnectAccount $account): Builder
    {
        return ConnectBudget::query()->where('connect_account_id', $account->id)->where(static fn ($its) => $its->whereIn('state', ConnectBudget::LIVE));
    }

    private static function sum(string $told): string
    {
        $told = trim($told);
        // بشكله أوّلاً كما يُقرأ رقمُ مزوّد: `1e90000000` عشرةُ أحرفٍ تُكتب أصفاراً بالملايين
        if (preg_match(Words::NUMBER, $told) !== 1) throw NotSo::because('sum_unfit');
        $sum = BigDecimal::of($told);
        if (! $sum->isPositive() || $sum->strippedOfTrailingZeros()->getScale() > 2 || $sum->isGreaterThan(self::MOST)) throw NotSo::because('sum_unfit');

        return (string) $sum->toScale(2);
    }
}
