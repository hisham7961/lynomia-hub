<?php

namespace App\Support\Insights\Changes;

use App\Models\Company;
use App\Models\PaymentWatchLimit;
use App\Models\User;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Money\CurrencyCode;
use App\Support\Platform\TwoPeople;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

/** حدُّ الدفعة الكبيرة لشركة: يكتبه المالكُ وحدَه وبعملة دفاترها. وبلا حدٍّ لا يُنظر في الدفعات أصلاً، ويُقال */
final class PaymentLimit
{
    public const AUDIT_SET = 'حد الدفعة الكبيرة';

    public static function maySet(?User $u): bool
    {
        return $u !== null && hub_is_owner($u) && TwoPeople::isPerson($u);
    }

    /** @return array{amount: BigDecimal, currency: string}|null */
    public static function of(string $companyId): ?array
    {
        $x = PaymentWatchLimit::query()->where('company_id', $companyId)->orderBy('id')->first(['amount', 'currency']);

        return $x === null ? null : ['amount' => BigDecimal::of((string) $x->amount), 'currency' => (string) $x->currency];
    }

    /** كما يُعرض @return array{amount: string, currency: string}|null */
    public static function told(string $companyId): ?array
    {
        $x = self::of($companyId);

        return $x === null ? null : ['amount' => BudgetPlan::text($x['amount'], $x['currency']), 'currency' => $x['currency']];
    }

    /** مبلغٌ يُكتب، أو فراغٌ يرفع الحدّ */
    public static function set(User $u, string $companyId, mixed $amount): void
    {
        abort_unless(self::maySet($u), 403, 'حدُّ الدفعة الكبيرة يكتبه المالك');
        $b = Books::for($u, $companyId);
        if ($b->stop !== null) throw ValidationException::withMessages(['limit' => 'لا دفترَ متاحاً لهذه الشركة يُقاس عليه الحدّ']);
        $v = BudgetPlan::number($amount, 'الحدّ', 'limit');
        if ($v !== null && ! $v->isPositive()) throw ValidationException::withMessages(['limit' => 'اكتب مبلغاً أكبرَ من صفر، أو اتركه فارغاً لرفع الحدّ']);
        $scale = CurrencyCode::decimals($b->currency);
        if ($v !== null && ! $v->isEqualTo($v->toScale($scale, RoundingMode::Down))) throw ValidationException::withMessages(['limit' => "منازلُه أكثرُ من منازل العملة ({$scale})"]);
        $was = self::of($companyId);
        if ($v === null) PaymentWatchLimit::query()->where('company_id', $companyId)->delete();
        else PaymentWatchLimit::query()->updateOrCreate(['company_id' => $companyId], ['amount' => (string) $v, 'currency' => $b->currency, 'set_by' => $u->id]);
        $told = fn (?BigDecimal $a, string $currency) => $a === null ? null : ['total' => BudgetPlan::text($a, $currency), 'currency' => $currency];
        // على «المحاسبة» وباسم حقل المبلغ: من حُجب عنه المبلغُ لا يقرأ الحدَّ من التدقيق
        hub_audit(self::AUDIT_SET, 'fin', null, 'حدُّ الدفعة الكبيرة في ' . Company::query()->whereKey($companyId)->value('name_ar'),
            ['company_id' => $companyId, 'before' => $told($was['amount'] ?? null, $was['currency'] ?? ''), 'after' => $told($v, $b->currency)]);
    }
}
