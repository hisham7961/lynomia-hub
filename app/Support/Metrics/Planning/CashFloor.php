<?php

namespace App\Support\Metrics\Planning;

use App\Models\Company;
use App\Models\PlanningCashFloor;
use App\Models\User;
use App\Support\Metrics\Books\Books;
use App\Support\Money\CurrencyCode;
use App\Support\Platform\TwoPeople;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

/** الحدُّ الذي لا يريد المالكُ أن ينزل النقدُ عنه. يكتبه هو وحدَه، وبعملة الدفتر */
final class CashFloor
{
    public const AUDIT_SET = 'حد النقد';

    public static function maySet(?User $u): bool
    {
        return $u !== null && hub_is_owner($u) && TwoPeople::isPerson($u) && Books::seesCash($u);
    }

    public static function set(User $u, string $companyId, mixed $amount): void
    {
        abort_unless(self::maySet($u), 403, 'حدُّ النقد يكتبه المالك');
        $b = Books::for($u, $companyId);
        if ($b->stop !== null) throw ValidationException::withMessages(['floor' => 'لا دفترَ متاحاً لهذه الشركة يُقاس عليه الحدّ']);
        $v = BudgetPlan::number($amount, 'الحدّ', 'floor');
        if ($v === null || $v->isNegative()) throw ValidationException::withMessages(['floor' => 'اكتب الحدَّ رقماً، صفراً أو أكثر']);
        $scale = CurrencyCode::decimals($b->currency);
        if (! $v->isEqualTo($v->toScale($scale, RoundingMode::Down))) throw ValidationException::withMessages(['floor' => "منازلُه أكثرُ من منازل العملة ({$scale})"]);
        $was = PlanningCashFloor::query()->where('company_id', $companyId)->orderBy('id')->first(['amount', 'currency']);
        PlanningCashFloor::query()->updateOrCreate(['company_id' => $companyId], ['amount' => (string) $v, 'currency' => $b->currency, 'set_by' => $u->id]);
        // على «البنوك» وباسم حقل الرصيد: من حُجب عنه الرصيدُ لا يقرأ الحدَّ من التدقيق. وبلا رقم سجلّ: ليس حسابَ بنكٍ فيُفتح
        hub_audit(self::AUDIT_SET, 'banks', null, 'الحدُّ الأدنى لنقد ' . Company::query()->whereKey($companyId)->value('name_ar'), ['company_id' => $companyId,
            'before' => $was === null ? null : ['balance' => BudgetPlan::text(BigDecimal::of($was->amount), $was->currency), 'currency' => $was->currency], 'after' => ['balance' => BudgetPlan::text($v, $b->currency), 'currency' => $b->currency]]);
    }
}
