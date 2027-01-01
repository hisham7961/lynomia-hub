<?php

namespace App\Support\Metrics\Books;

use App\Models\CashHold;
use App\Models\Company;
use App\Models\User;
use App\Support\Access\CompanyAuthority;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Money\CurrencyCode;
use App\Support\Platform\TwoPeople;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * النقدُ المحجوز: في الدفاتر ولا يُصرف. يكتبه من يحرّر البنوكَ ويرى أرصدتها، ويراه من يرى النقد. رصيدُ الدفتر لا يتغيّر،
 * والمتاحُ ما بقي منه. والحجزُ ينتهي بيومه أو بيد من يُنهيه، ويبقى مكتوباً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/EnterpriseRestriction.php
 */
final class HeldCash
{
    public const REASONS = ['pledge' => 'رهن', 'guarantee' => 'خطاب ضمان', 'deposit' => 'وديعة لأجل', 'court' => 'أمر قضائي', 'customers' => 'مال عملاء', 'project' => 'مخصص لمشروع', 'tax' => 'ضريبة مستحقة', 'other' => 'سبب آخر'];

    public const AUDIT_HELD = 'حجز نقد';

    public const AUDIT_ENDED = 'إنهاء حجز نقد';

    public static function mayWrite(?User $u, string $companyId): bool
    {
        return $u !== null && TwoPeople::isPerson($u) && Books::seesCash($u) && CompanyAuthority::in($u, 'banks', 'e', $companyId);
    }

    /**
     * ما لم يُنهَ ولم يمضِ يومُه، بعملة الدفتر. و`$then` معه ما أُنهي بعد ذلك اليوم: كان محجوزاً فيه. وما أُنهي يومَ كُتب
     * خطأُ كتابةٍ لم يُحجز به شيء.
     *
     * @return Collection<int, CashHold>
     */
    public static function standing(Books $b, string $day, bool $then = false): Collection
    {
        return CashHold::query()->tap(fn ($q) => $q->where('company_id', $b->companyId)->where('currency', $b->currency)
            ->where(fn ($w) => $w->whereNull('ended_at')->when($then, fn ($o) => $o->orWhere(fn ($e) => $e->whereDate('ended_at', '>', $day)->whereRaw('date(ended_at) > date(created_at)'))))
            ->where(fn ($w) => $w->whereNull('until_day')->orWhereDate('until_day', '>=', $day))->orderBy('from_day')->orderBy('id'))->get();
    }

    /** المحجوزُ في يومٍ والمتاحُ بعده. وبلا حجزٍ قائمٍ فيه لا يُقال شيء @return array{held: ?string, available: ?string, holds: list<array<string, mixed>>} */
    public static function at(Books $b, string $day, BigDecimal $total): array
    {
        $rows = self::standing($b, $day, true)->filter(fn (CashHold $h) => $h->ended_at === null || $h->from_day->toDateString() <= $day);
        $now = $rows->filter(fn (CashHold $h) => $h->from_day->toDateString() <= $day);
        $sum = $now->reduce(fn (BigDecimal $c, CashHold $h) => $c->plus((string) $h->amount), BigDecimal::zero());

        $holds = [];
        foreach ($rows as $h) {
            $holds[] = ['id' => (string) $h->id, 'amount' => $b->text(BigDecimal::of((string) $h->amount)), 'reason' => self::REASONS[$h->reason] ?? self::REASONS['other'], 'note' => $h->note,
                'from' => $h->from_day->toDateString(), 'until' => $h->until_day?->toDateString(), 'now' => $h->from_day->toDateString() <= $day, 'ended' => $h->ended_at?->toDateString()];
        }

        return ['held' => $now->isEmpty() ? null : $b->text($sum), 'available' => $now->isEmpty() ? null : $b->text($total->minus($sum)), 'holds' => $holds];
    }

    /** @param array{amount: mixed, reason: string, note: string, from: string, until: ?string} $in */
    public static function hold(User $u, string $companyId, array $in): CashHold
    {
        abort_unless(self::mayWrite($u, $companyId), 403, 'حجزُ النقد لمن يحرّر البنوك ويرى أرصدتها');
        $b = Books::for($u, $companyId);
        if ($b->stop !== null) throw ValidationException::withMessages(['amount' => 'لا دفترَ متاحاً لهذه الشركة يُحجز منه']);
        $v = BudgetPlan::number($in['amount'], 'المبلغ', 'amount');
        $scale = CurrencyCode::decimals($b->currency);
        if ($v === null || ! $v->isPositive() || $v->isGreaterThan('999999999999')) throw ValidationException::withMessages(['amount' => 'اكتب المبلغ رقماً أكبر من صفر']);
        if (! $v->isEqualTo($v->toScale($scale, RoundingMode::Down))) throw ValidationException::withMessages(['amount' => "منازلُه أكثرُ من منازل العملة ({$scale})"]);

        return DB::transaction(function () use ($u, $b, $v, $in, $companyId) {
            // ضغطتان على الزرّ حجزٌ واحد
            Company::query()->whereKey($companyId)->lockForUpdate()->sole();
            $as = ['amount' => (string) $v->toScale(3), 'reason' => $in['reason'], 'note' => trim($in['note']), 'from' => $in['from'], 'until' => $in['until']];
            foreach (self::standing($b, $in['from']) as $h) {
                if ($as === ['amount' => (string) $h->amount, 'reason' => $h->reason, 'note' => $h->note, 'from' => $h->from_day->toDateString(), 'until' => $h->until_day?->toDateString()]) throw ValidationException::withMessages(['amount' => 'هذا الحجزُ مكتوبٌ من قبل']);
            }
            $h = CashHold::create(['company_id' => $companyId, 'amount' => $as['amount'], 'currency' => $b->currency, 'reason' => $as['reason'], 'note' => $as['note'], 'from_day' => $as['from'], 'until_day' => $as['until'], 'written_by' => $u->id]);
            self::told(self::AUDIT_HELD, $h);

            return $h;
        });
    }

    public static function end(User $u, string $companyId, string $id): void
    {
        abort_unless(self::mayWrite($u, $companyId), 403, 'حجزُ النقد لمن يحرّر البنوك ويرى أرصدتها');
        DB::transaction(function () use ($u, $companyId, $id) {
            $h = CashHold::query()->tap(fn ($q) => $q->whereKey($id)->where('company_id', $companyId)->orderBy('id')->lockForUpdate())->first();
            abort_if($h === null, 404);
            if ($h->ended_at !== null) throw ValidationException::withMessages(['amount' => 'أُنهي هذا الحجزُ من قبل']);
            $h->update(['ended_at' => now(), 'ended_by' => $u->id]);
            self::told(self::AUDIT_ENDED, $h);
        });
    }

    /** على «البنوك» وباسم حقل الرصيد، كما في حدِّ النقد: من حُجب عنه الرصيدُ لا يقرؤه من التدقيق */
    private static function told(string $action, CashHold $h): void
    {
        hub_audit($action, 'banks', null, $action . ' في ' . Company::query()->whereKey($h->company_id)->value('name_ar'), ['company_id' => $h->company_id,
            'after' => ['balance' => BudgetPlan::text(BigDecimal::of((string) $h->amount), $h->currency), 'currency' => $h->currency]]);
    }

    /** ما يبقى محجوزاً في أوّل يومٍ قادم، وnull = لا شيء */
    public static function locked(Books $b, string $day): ?BigDecimal
    {
        $first = Ledger::after($day);
        $its = self::standing($b, $first)->filter(fn (CashHold $h) => $h->from_day->toDateString() <= $first);

        return $its->isEmpty() ? null : $its->reduce(fn (BigDecimal $c, CashHold $h) => $c->plus((string) $h->amount), BigDecimal::zero());
    }

    /**
     * في الأيام القادمة: يخرج يومَ حجزه (وما هو قائمٌ في أوّل يوم) ويعود بعد آخرِ يومٍ له.
     *
     * @return list<array{day: string, amount: BigDecimal}>
     */
    public static function ahead(Books $b, string $day): array
    {
        $first = Ledger::after($day);
        $out = [];
        foreach (self::standing($b, $first) as $h) {
            $v = BigDecimal::of((string) $h->amount);
            $out[] = ['day' => max($first, $h->from_day->toDateString()), 'amount' => $v->negated()];
            if ($h->until_day !== null) $out[] = ['day' => CarbonImmutable::parse($h->until_day->toDateString())->addDay()->toDateString(), 'amount' => $v];
        }

        return $out;
    }
}
