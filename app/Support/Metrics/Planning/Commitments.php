<?php

namespace App\Support\Metrics\Planning;

use App\Models\User;
use App\Support\Money\CurrencyCode;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\MissingExchangeRateException;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **ما نعرف في Hub أنه سيُدفع**: الرواتبُ والاشتراكاتُ والمصروفاتُ المتكرّرة والتزاماتُ العقود، بمواعيدها.
 *
 * ما لا مبلغَ له أو لا موعدَ أو لا سعرَ صرفٍ لا يُحسب صفراً: يُذكر في `gaps` فيُعرف أن الخارجَ أكبر. ومستنداتُ Hub الماليّة لا تدخل:
 * المدفوعُ والمستحقُّ من الدفاتر وحدَها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/CashFlow/{CommitmentSchedule,RecurringCostReader,Cadence}.php
 */
final class Commitments
{
    /** الوحدةُ وحقلا مبلغِها واسمِها: من حُجب عنه واحدٌ منها لا يرى النقدَ القادم. فالفرقُ يكشف المبلغَ، وقائمةُ الالتزامات تكشف الاسم */
    public const RIGHTS = ['payroll' => ['total', 'name', 'مسيّرات الرواتب'], 'subs' => ['amount', 'service', 'الاشتراكات'], 'recur' => ['amount', 'name', 'المصروفات المتكررة'], 'obligations' => ['amount', 'title', 'التزامات العقود']];

    private const CYCLES = ['شهري' => 1, 'ربع سنوي' => 3, 'نصف سنوي' => 6, 'سنوي' => 12];

    /** مسيّرٌ أو مصروفٌ متكرّرٌ مضى على موعده أكثرُ من هذا: الأغلبُ أنه دُفع ولم يُحدَّث */
    private const LATE_DAYS = 31;

    /** @var list<array{kind: string, module: string, id: string, name: string, day: string, amount: BigDecimal, repeated: bool}> */
    private array $items = [];

    /** @var list<string> */
    private array $gaps = [];

    private readonly CurrencyConverter $rates;

    private function __construct(private readonly string $companyId, private readonly string $currency, private readonly string $first, private readonly string $last)
    {
        $this->rates = new CurrencyConverter(new HubExchangeRates());
    }

    /** ما ينقص هذا القارئَ منها، بالاسم. فارغٌ = يراها كلَّها @return list<string> */
    public static function missingRights(?User $u): array
    {
        $no = [];
        foreach (self::RIGHTS as $m => [$amount, $called, $name]) if ($u === null || ! hub_can($u, $m, 'v') || hub_field_mode($u, $m, $amount) === 'hide' || hub_field_mode($u, $m, $called) === 'hide') $no[] = $name;

        return $no;
    }

    /**
     * @param  string  $first  أوّلُ يومٍ قادم: ما فات موعدُه ولم يُدفع يُحسب فيه
     * @return array{items: list<array{kind: string, module: string, id: string, name: string, day: string, amount: BigDecimal, repeated: bool}>, gaps: list<string>, twice: list<array{name: string, with: string, amount: BigDecimal}>}
     */
    public static function between(string $companyId, string $currency, string $first, string $last): array
    {
        $c = new self($companyId, $currency, $first, $last);
        $c->payroll();
        $c->subscriptions();
        $c->recurring();
        $c->obligations();
        $twice = $c->once();
        usort($c->items, fn (array $a, array $b) => [$a['day'], $a['kind'], $a['id']] <=> [$b['day'], $b['kind'], $b['id']]);

        return ['items' => $c->items, 'gaps' => $c->gaps, 'twice' => $twice];
    }

    private function payroll(): void
    {
        $runs = DB::table('payroll_runs')->where('company_id', $this->companyId)->whereNull('deleted_at')->orderBy('month_key')->orderBy('id')->get(['id', 'name', 'month_key', 'total', 'currency', 'status', 'pay_date']);
        $old = $blank = 0;
        $last = null;
        foreach ($runs as $r) {
            $month = $r->month_key === null ? null : substr((string) $r->month_key, 0, 7);
            $day = $r->pay_date !== null ? substr((string) $r->pay_date, 0, 10) : ($month === null ? null : $month . '-' . History::daysIn($month));
            if ($month !== null && $r->total !== null && BigDecimal::of((string) $r->total)->isPositive()) $last = [$month, $day, $r];
            if ($r->status === 'مدفوع') continue;
            if ($day === null || $r->total === null) {
                $blank++;
            } elseif ($day < $this->tooOld()) {
                $old++;
            } else {
                $this->add('payroll', 'payroll', (string) $r->id, (string) $r->name, $day, $r->total, $r->currency);
            }
        }
        if ($old > 0) $this->gaps[] = 'مسيّراتٌ مضى على موعدها أكثرُ من شهرٍ ولم تُسجَّل مدفوعة (' . $old . ')، فلم تُحسب.';
        if ($blank > 0) $this->gaps[] = 'مسيّراتٌ بلا إجماليٍّ أو بلا موعد (' . $blank . ')، فلم تُحسب.';
        if ($last === null) {
            $this->gaps[] = 'لا مسيّرَ رواتبٍ لهذه الشركة في Hub، فلم يُحسب راتبٌ قادم.';

            return;
        }
        // شهرٌ لا مسيّرَ له بعد: يُفترض مثلُ آخر مسيّر، في اليوم نفسِه من الشهر، ويُقال إنه تكرار
        [$month, $day, $r] = $last;
        if ($month < History::shift(substr($this->first, 0, 7), -2)) {
            $this->gaps[] = "آخرُ مسيّرِ رواتبٍ لشهر {$month}، فلم يُفترض تكرارُه.";

            return;
        }
        $offset = (int) CarbonImmutable::parse($month . '-01', 'UTC')->diffInMonths(CarbonImmutable::parse(substr((string) $day, 0, 7) . '-01', 'UTC'));
        for ($m = History::shift($month, 1); $m <= substr($this->last, 0, 7); $m = History::shift($m, 1)) {
            $on = self::onDay(History::shift($m, $offset), (int) substr((string) $day, 8, 2));
            if ($on >= $this->first) $this->add('payroll', 'payroll', (string) $r->id, "رواتب {$m}، مثل آخر مسيّر", $on, $r->total, $r->currency, true);
        }
    }

    private function subscriptions(): void
    {
        $blank = $lapsed = 0;
        foreach (DB::table('subscriptions')->where('company_id', $this->companyId)->whereNull('deleted_at')->where('status', 'نشط')->orderBy('renew')->orderBy('id')->get(['id', 'service', 'cycle', 'renew', 'amount', 'currency', 'auto_renew']) as $r) {
            $step = self::CYCLES[$r->cycle] ?? null;
            if ($r->cycle === 'مرة واحدة' || substr((string) $r->renew, 0, 10) > $this->last) continue;
            if ($step === null || $r->amount === null) {
                $blank++;
                continue;
            }
            $day = substr((string) $r->renew, 0, 10);
            if ($day < $this->first && ! $r->auto_renew) {
                $lapsed++;
                continue;
            }
            for ($i = 0; ($on = self::plus($day, $i * $step)) <= $this->last; $i++) {
                if ($on >= $this->first) $this->add('subs', 'subs', (string) $r->id, (string) $r->service, $on, $r->amount, $r->currency, $i > 0);
                if (! $r->auto_renew) break;   // لا يتجدّد وحدَه: ما بعد موعده قرارٌ لم يُتَّخذ
            }
        }
        if ($blank > 0) $this->gaps[] = 'اشتراكاتٌ نشطةٌ بلا قيمةٍ أو بلا دورةِ دفع (' . $blank . ')، فلم تُحسب.';
        if ($lapsed > 0) $this->gaps[] = 'اشتراكاتٌ مضى موعدُ تجديدها ولا تتجدّد وحدَها (' . $lapsed . ')، فلم تُحسب.';
    }

    private function recurring(): void
    {
        $old = 0;
        foreach (DB::table('recurring_docs')->where('company_id', $this->companyId)->whereNull('deleted_at')->where('status', 'مفعّل')->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', '<>', 'فاتورة مبيعات'))
            ->orderBy('next')->orderBy('id')->get(['id', 'name', 'cycle', 'next', 'amount', 'currency']) as $r) {
            $day = substr((string) $r->next, 0, 10);
            for ($i = 0; ($on = self::plus($day, $i * (self::CYCLES[$r->cycle] ?? 1))) <= $this->last; $i++) {
                if ($on < $this->tooOld()) $old++;
                else $this->add('recur', 'recur', (string) $r->id, (string) $r->name, $on, $r->amount, $r->currency, $i > 0);
            }
        }
        if ($old > 0) $this->gaps[] = 'مواعيدُ مصروفاتٍ متكرّرةٍ مضى عليها أكثرُ من شهر (' . $old . ')، فلم تُحسب.';
    }

    private function tooOld(): string
    {
        return CarbonImmutable::parse($this->first, 'UTC')->subDays(self::LATE_DAYS)->toDateString();
    }

    /** ما في عقد العميل التزامٌ له علينا أو دفعةٌ منه لنا: لا يُعرف أيُّهما، فلا يُحسب خارجاً */
    private function obligations(): void
    {
        $blank = 0;
        foreach (DB::table('contract_obligations as o')->leftJoin('contracts as c', 'c.id', '=', 'o.contract_id')->whereNull('o.deleted_at')->whereNull('c.deleted_at')
            ->where(fn ($q) => $q->where('o.company_id', $this->companyId)->orWhere(fn ($w) => $w->whereNull('o.company_id')->where('c.company_id', $this->companyId)))
            ->whereIn('o.status', ['قائم', 'متأخر'])->where(fn ($q) => $q->whereNull('c.type')->orWhere('c.type', '<>', 'عقد عميل'))->orderBy('o.due')->orderBy('o.id')->selectRaw("o.id, o.title, o.due, o.amount, coalesce(nullif(o.currency, ''), c.currency) as currency")->get() as $r) {
            if ($r->amount === null || $r->due === null) {
                $blank++;
                continue;
            }
            $this->add('obligations', 'obligations', (string) $r->id, (string) $r->title, substr((string) $r->due, 0, 10), $r->amount, $r->currency);
        }
        if ($blank > 0) $this->gaps[] = 'التزاماتُ عقودٍ بلا مبلغٍ أو بلا موعد (' . $blank . ')، فلم تُحسب.';
        $bare = DB::table('contracts as c')->where('c.company_id', $this->companyId)->whereNull('c.deleted_at')->where('c.status', 'ساري')->where('c.type', '<>', 'عقد عميل')->where('c.value', '>', 0)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('contract_obligations as o')->whereColumn('o.contract_id', 'c.id')->whereNull('o.deleted_at'))->exists();
        if ($bare) $this->gaps[] = 'من العقود الساريةِ ما له قيمةٌ ولم تُسجَّل دفعاتُه بمواعيدها، فلم تُحسب.';   // بلا عددٍ: العقودُ وحدةٌ لها حقُّها
    }

    private function add(string $kind, string $module, string $id, string $name, string $day, mixed $amount, ?string $currency, bool $repeated = false): void
    {
        $amount = BigDecimal::of((string) $amount);
        if ($day > $this->last || ! $amount->isPositive()) return;
        $day = max($day, $this->first);
        $iso = trim((string) $currency) === '' ? $this->currency : CurrencyCode::iso($currency);
        if ($iso !== $this->currency) {
            try {
                if ($iso === null) throw new \InvalidArgumentException();
                $amount = $this->rates->convert(Money::of($amount, $iso), $this->currency, Track::yesterday())->amount;
            } catch (MissingExchangeRateException|\InvalidArgumentException) {
                $gap = 'مبالغُ «' . $name . '» بعملةٍ (' . $currency . ') لا سعرَ لها إلى ' . CurrencyCode::label($this->currency) . '، فلم تُحسب.';
                if (! in_array($gap, $this->gaps, true)) $this->gaps[] = $gap;

                return;
            }
        }
        $this->items[] = ['kind' => $kind, 'module' => $module, 'id' => $id, 'name' => $name, 'day' => $day, 'amount' => Money::of($amount, $this->currency)->rounded()->amount, 'repeated' => $repeated];
    }

    /**
     * الشيءُ نفسُه في وحدتين (اشتراكٌ ومصروفٌ متكرّر): مبلغٌ واحدٌ واسمٌ متقاربٌ في ثلاثة أيّام. يُحسب مرّةً ويُذكر.
     *
     * @return list<array{name: string, with: string, amount: BigDecimal}>
     */
    private function once(): array
    {
        $twice = $kept = [];
        foreach ($this->items as $x) {
            foreach ($kept as $k) {
                if ($k['kind'] !== $x['kind'] && $k['amount']->isEqualTo($x['amount']) && self::apart($k['day'], $x['day']) <= 3 && self::alike($k['name'], $x['name'])) {
                    $twice[] = ['name' => $x['name'], 'with' => $k['name'], 'amount' => $x['amount']];
                    continue 2;
                }
            }
            $kept[] = $x;
        }
        $this->items = $kept;

        return $twice;
    }

    private static function alike(string $a, string $b): bool
    {
        [$a, $b] = array_map(fn (string $s) => mb_strtolower(trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s))), [$a, $b]);
        if (min(mb_strlen($a), mb_strlen($b)) < 3) return $a === $b;

        return str_contains($a, $b) || str_contains($b, $a);
    }

    public static function apart(string $a, string $b): int
    {
        return (int) abs(CarbonImmutable::parse($a, 'UTC')->diffInDays(CarbonImmutable::parse($b, 'UTC')));
    }

    private static function plus(string $day, int $months): string
    {
        return CarbonImmutable::parse($day, 'UTC')->addMonthsNoOverflow($months)->toDateString();
    }

    private static function onDay(string $month, int $day): string
    {
        return $month . '-' . str_pad((string) min($day, History::daysIn($month)), 2, '0', STR_PAD_LEFT);
    }

}
