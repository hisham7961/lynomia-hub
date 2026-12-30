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
 * **ما نعرف في Hub أنه يُدفع**: الرواتبُ والاشتراكاتُ والمصروفاتُ المتكرّرة والتزاماتُ العقود، بمواعيدها.
 *
 * ما لا مبلغَ له أو لا موعدَ أو لا سعرَ صرفٍ لا يُحسب صفراً: يُذكر في `gaps` فيُعرف أن الخارجَ أكبر. ومستنداتُ Hub الماليّة لا تدخل:
 * المدفوعُ والمستحقُّ من الدفاتر وحدَها.
 *
 * ولكلِّ موعدٍ حالُه، لأن Hub لا يقول دائماً أدُفع:
 *
 *  - `due` قادمٌ، أو مضى ومكتوبٌ أنه لم يُدفع.
 *  - `passed` مضى ولا يقول Hub أدُفع. فالدفاترُ تجيب (`Booked`).
 *  - `paid` مسجَّلٌ في Hub مدفوعاً أو مكتملاً.
 *  - `before` مضى وتقدّم الموعدُ بعده. لا يُنتظر، ويُعرف به كم من مصروف الأشهر الماضية جاء من هنا.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/CashFlow/{CommitmentSchedule,RecurringCostReader,Cadence}.php
 */
final class Commitments
{
    /** الوحدةُ وحقلا مبلغِها واسمِها: من حُجب عنه واحدٌ منها لا يرى النقدَ القادم. فالفرقُ يكشف المبلغَ، وقائمةُ الالتزامات تكشف الاسم */
    public const RIGHTS = ['payroll' => ['total', 'name', 'مسيّرات الرواتب'], 'subs' => ['amount', 'service', 'الاشتراكات'], 'recur' => ['amount', 'name', 'المصروفات المتكررة'], 'obligations' => ['amount', 'title', 'التزامات العقود']];

    public const DUE = 'due';
    public const PASSED = 'passed';
    public const PAID = 'paid';
    public const BEFORE = 'before';

    /** آخرُ موعدٍ قدّمه العملُ اليوميّ في مصروفٍ متكرّر، في `recurring_docs.meta` */
    public const PASSED_ON = 'passed_on';

    private const CYCLES = ['شهري' => 1, 'ربع سنوي' => 3, 'نصف سنوي' => 6, 'سنوي' => 12];

    /** مسيّرٌ أو مصروفٌ متكرّرٌ مضى على موعده أكثرُ من هذا: الأغلبُ أنه دُفع ولم يُحدَّث */
    private const LATE_DAYS = 31;

    /** كلماتٌ لا تميّز التزاماً من آخر */
    private const COMMON = ['عقد', 'دفعه', 'قسط', 'اشتراك', 'رسوم', 'شهري', 'شهريه', 'سنوي', 'سنويه', 'اولي', 'اول'];

    /** @var list<array<string, mixed>> */
    private array $items = [];

    /** @var list<string> */
    private array $gaps = [];

    /** @var list<string> */
    private array $notes = [];

    private readonly CurrencyConverter $rates;

    private function __construct(private readonly string $companyId, private readonly string $currency, private readonly string $since, private readonly string $first, private readonly string $last)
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
     * @param  string  $since  أقدمُ موعدٍ يُقرأ
     * @param  string  $first  أوّلُ يومٍ قادم
     * @return array{items: list<array{kind: string, id: string, name: string, on: string, state: string, amount: BigDecimal, currency: string, written: BigDecimal, every: int, usual: bool, words: list<list<string>>}>, gaps: list<string>, notes: list<string>, twice: list<array{name: string, with: string, day: string, amount: BigDecimal}>}
     *   `currency` و`written` كما كُتبا في Hub، و`amount` بعملة الدفاتر، و`every` كلَّ كم شهر (0 = مرّةً واحدة)، و`usual` ممّا يتكرّر فيدخل المصروفَ المعتاد
     */
    public static function between(string $companyId, string $currency, string $since, string $first, string $last): array
    {
        $c = new self($companyId, $currency, $since, $first, $last);
        $c->payroll();
        $c->subscriptions();
        $c->recurring();
        $c->obligations();
        usort($c->items, fn (array $a, array $b) => [$a['on'], $a['kind'], $a['id']] <=> [$b['on'], $b['kind'], $b['id']]);
        $twice = $c->once();

        return ['items' => $c->items, 'gaps' => $c->gaps, 'notes' => $c->notes, 'twice' => $twice];
    }

    private function payroll(): void
    {
        $rows = $months = $days = [];
        $old = $blank = 0;
        foreach (DB::table('payroll_runs')->where('company_id', $this->companyId)->whereNull('deleted_at')->orderBy('id')->get(['id', 'name', 'month_key', 'total', 'currency', 'status', 'pay_date']) as $r) {
            $month = $r->month_key === null ? null : substr((string) $r->month_key, 0, 7);
            $day = $r->pay_date !== null ? substr((string) $r->pay_date, 0, 10) : ($month === null ? null : $month . '-' . History::daysIn($month));
            // شهرٌ كُتب بما لا يُفهم يُعرف من يوم صرفه، ولا يُفترض في ذلك الشهر راتبٌ آخر
            if ($month !== null) $months[$month] = true;
            elseif ($day !== null) $days[substr($day, 0, 7)] = true;
            $rows[] = [$month ?? substr((string) $day, 0, 7), (string) $day, (string) $r->id, $r];
        }
        usort($rows, fn (array $a, array $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
        $last = null;
        foreach ($rows as [$month, $day, $id, $r]) {
            $known = $day !== '' && $r->total !== null;
            if ($known && BigDecimal::of((string) $r->total)->isPositive()) $last = [$month, $day, $r];
            $paid = $r->status === 'مدفوع';
            $late = $known && ! $paid && $day < $this->tooOld();
            if (! $known && ! $paid) $blank++;
            if ($late) $old++;
            if ($known) $this->add('payroll', $id, (string) $r->name, $day, $paid ? self::PAID : ($late ? self::BEFORE : self::DUE), $r->total, $r->currency, 1);
        }
        if ($old > 0) $this->gaps[] = 'مسيّراتٌ مضى على موعدها أكثرُ من شهرٍ ولم تُسجَّل مدفوعة (' . $old . ')، فلم تُحسب.';
        if ($blank > 0) $this->gaps[] = 'مسيّراتٌ بلا إجماليٍّ أو بلا موعد (' . $blank . ')، فلم تُحسب.';
        if ($last === null) {
            $this->gaps[] = 'لا مسيّرَ رواتبٍ لهذه الشركة في Hub، فلم يُحسب راتبٌ قادم.';

            return;
        }
        // شهرٌ لا مسيّرَ له: يُفترض مثلُ آخر مسيّر، في اليوم نفسِه من الشهر، ويُقال إنه تكرار
        [$month, $day, $r] = $last;
        if ($month < History::shift(substr($this->first, 0, 7), -2)) {
            $this->gaps[] = "آخرُ مسيّرِ رواتبٍ لشهر {$month}، فلم يُفترض تكرارُه.";

            return;
        }
        $after = self::months($month, substr($day, 0, 7));
        for ($m = History::shift(substr($this->since, 0, 7), -$after); ($on = self::onDay(History::shift($m, $after), (int) substr($day, 8, 2))) <= $this->last; $m = History::shift($m, 1)) {
            if (isset($months[$m]) || isset($days[substr($on, 0, 7)])) continue;
            $this->add('payroll', (string) $r->id, "رواتب {$m}، مثل آخر مسيّر", $on, $on >= $this->first ? self::DUE : ($m > $month ? self::PASSED : self::BEFORE), $r->total, $r->currency, 1);
        }
    }

    private function subscriptions(): void
    {
        $blank = $lapsed = 0;
        foreach (DB::table('subscriptions')->where('company_id', $this->companyId)->whereNull('deleted_at')->where('status', 'نشط')->orderBy('renew')->orderBy('id')->get(['id', 'service', 'cycle', 'renew', 'date_start', 'amount', 'currency', 'auto_renew']) as $r) {
            $step = self::CYCLES[$r->cycle] ?? null;
            if ($r->cycle === 'مرة واحدة') continue;
            $day = substr((string) $r->renew, 0, 10);
            if ($step === null || $r->amount === null || $day === '') {
                if ($day <= $this->last) $blank++;
                continue;
            }
            if ($day < $this->first && ! $r->auto_renew) $lapsed++;
            foreach ($this->dates($day, $step) as $i => $on) {
                if ($on < substr((string) $r->date_start, 0, 10)) continue;
                // لا يتجدّد وحدَه: ما بعد موعده قرارٌ لم يُتَّخذ. وما قبل موعدٍ لم يأتِ بعدُ سُدّد
                if ($i > 0 ? ! $r->auto_renew : ($i < 0 && $on >= $this->first)) continue;
                $this->add('subs', (string) $r->id, (string) $r->service, $on, $on >= $this->first ? self::DUE : ($i < 0 || ! $r->auto_renew ? self::BEFORE : self::PASSED), $r->amount, $r->currency, $step);
            }
        }
        if ($blank > 0) $this->gaps[] = 'اشتراكاتٌ نشطةٌ بلا قيمةٍ أو بلا دورةِ دفع (' . $blank . ')، فلم تُحسب.';
        if ($lapsed > 0) $this->gaps[] = 'اشتراكاتٌ مضى موعدُ تجديدها ولا تتجدّد وحدَها (' . $lapsed . ')، فلم تُحسب.';
    }

    /** العملُ اليوميُّ يقدّم `next` صباحَ يومه، دُفع أم لم يُدفع، ويكتب اليومَ الذي تجاوزه: فهو موعدٌ مضى ولا يُعرف أدُفع */
    private function recurring(): void
    {
        $old = 0;
        foreach (DB::table('recurring_docs')->where('company_id', $this->companyId)->whereNull('deleted_at')->where('status', 'مفعّل')->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', '<>', 'فاتورة مبيعات'))
            ->orderBy('next')->orderBy('id')->get(['id', 'name', 'partner', 'cycle', 'next', 'amount', 'currency', 'meta']) as $r) {
            $step = self::CYCLES[$r->cycle] ?? 1;
            $next = substr((string) $r->next, 0, 10);
            $passed = json_decode((string) $r->meta, true)[self::PASSED_ON] ?? null;
            $passed = is_string($passed) && $passed < min($next, $this->first) ? $passed : null;
            $put = fn (string $on, string $state) => $this->add('recur', (string) $r->id, (string) $r->name, $on, $state, $r->amount, $r->currency, $step, [(string) $r->name, $r->name . ' ' . $r->partner]);
            foreach ($this->dates($next, $step) as $i => $on) {
                if ($i < 0 && ($on >= $this->first || ($passed !== null && self::apart($on, $passed) <= 3))) continue;
                $put($on, $i >= 0 && $on >= $this->tooOld() ? self::DUE : self::BEFORE);
            }
            if ($passed !== null) $put($passed, self::PASSED);
            for ($i = 0; self::plus($next, $i * $step) < $this->tooOld(); $i++) $old++;
        }
        if ($old > 0) $this->gaps[] = 'مواعيدُ مصروفاتٍ متكرّرةٍ مضى عليها أكثرُ من شهر (' . $old . ')، فلم تُحسب.';
    }

    /**
     * ما في عقد العميل التزامٌ له علينا أو دفعةٌ منه لنا: لا يُعرف أيُّهما، فلا يُحسب خارجاً.
     *
     * والمتكرّرُ (`every_months`) يمتدّ حتى نهاية عقده. ودفعاتٌ متساويةٌ لعقدٍ واحد مصروفٌ معتاد كالإيجار، أمّا الدفعةُ الوحيدةُ فقد تكون شراءَ أصلٍ
     * لا يدخل المصروف، فلا تُطرح منه.
     */
    private function obligations(): void
    {
        $blank = 0;
        $rows = DB::table('contract_obligations as o')->leftJoin('contracts as c', 'c.id', '=', 'o.contract_id')->whereNull('o.deleted_at')->whereNull('c.deleted_at')
            ->where(fn ($q) => $q->where('o.company_id', $this->companyId)->orWhere(fn ($w) => $w->whereNull('o.company_id')->where('c.company_id', $this->companyId)))
            ->where(fn ($q) => $q->whereNull('o.status')->orWhere('o.status', '<>', 'ملغي'))->where(fn ($q) => $q->whereNull('c.type')->orWhere('c.type', '<>', 'عقد عميل'))->orderBy('o.due')->orderBy('o.id')
            ->selectRaw("o.id, o.title, o.due, o.amount, o.status, o.every_months, o.contract_id, c.title as contract, c.party, c.date_end, c.renewal, coalesce(nullif(o.currency, ''), c.currency) as currency")->get();
        $alike = $rows->whereNotNull('contract_id')->whereNotNull('amount')->countBy(fn ($r) => $r->contract_id . '|' . $r->amount);
        foreach ($rows as $r) {
            $step = max(0, (int) $r->every_months);
            $open = in_array($r->status, ['قائم', 'متأخر'], true);
            if ($r->amount === null || $r->due === null) {
                if ($open) $blank++;
                continue;
            }
            $due = substr((string) $r->due, 0, 10);
            $usual = $step > 0 || ($alike[$r->contract_id . '|' . $r->amount] ?? 0) > 1;
            $put = fn (string $on, string $state) => $this->add('obligations', (string) $r->id, (string) $r->title, $on, $state, $r->amount, $r->currency, $step, [(string) $r->title, "{$r->title} {$r->contract}", "{$r->title} {$r->contract} {$r->party}"], $usual);
            if ($step === 0) {
                if ($open) $put($due, self::DUE);
                elseif ($r->status === 'مكتمل' && $due >= $this->since && $due < $this->first) $put($due, self::PAID);
                continue;
            }
            $end = $r->date_end === null || $r->renewal === 'تلقائي' ? $this->last : substr((string) $r->date_end, 0, 10);
            foreach ($this->dates($due, $step) as $i => $on) if ($i >= 0 && $on <= $end) $put($on, $on >= $this->first ? self::DUE : ($i > 0 || $open ? self::PASSED : self::PAID));
        }
        if ($blank > 0) $this->gaps[] = 'التزاماتُ عقودٍ بلا مبلغٍ أو بلا موعد (' . $blank . ')، فلم تُحسب.';
        $bare = DB::table('contracts as c')->where('c.company_id', $this->companyId)->whereNull('c.deleted_at')->where('c.status', 'ساري')->where('c.type', '<>', 'عقد عميل')->where('c.value', '>', 0)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('contract_obligations as o')->whereColumn('o.contract_id', 'c.id')->whereNull('o.deleted_at'))->exists();
        if ($bare) $this->gaps[] = 'من العقود الساريةِ ما له قيمةٌ ولم تُسجَّل دفعاتُه بمواعيدها، فلم تُحسب.';   // بلا عددٍ: العقودُ وحدةٌ لها حقُّها
    }

    /** @param list<string> $names ما يُعرف به غيرَ اسمه، للمقارنة وحدَها ولا يُعرض */
    private function add(string $kind, string $id, string $name, string $on, string $state, mixed $amount, ?string $currency, int $every, array $names = [], bool $usual = true): void
    {
        $amount = BigDecimal::of((string) $amount);
        if ($on > $this->last || ! $amount->isPositive()) return;
        $iso = trim((string) $currency) === '' ? $this->currency : CurrencyCode::iso($currency);
        $written = $amount;
        if ($iso !== $this->currency) {
            try {
                if ($iso === null) throw new \InvalidArgumentException();
                $amount = $this->rates->convert(Money::of($amount, $iso), $this->currency, Track::yesterday())->amount;
            } catch (MissingExchangeRateException|\InvalidArgumentException) {
                $gap = 'مبالغُ «' . $name . '» بعملةٍ (' . $currency . ') لا سعرَ لها إلى ' . CurrencyCode::label($this->currency) . '، فلم تُحسب.';
                if (! in_array($state, [self::BEFORE, self::PAID], true) && ! in_array($gap, $this->gaps, true)) $this->gaps[] = $gap;

                return;
            }
        }
        $this->items[] = ['kind' => $kind, 'id' => $id, 'name' => $name, 'on' => $on, 'state' => $state, 'amount' => Money::of($amount, $this->currency)->rounded()->amount, 'currency' => $iso, 'written' => $written, 'every' => $every, 'usual' => $usual,
            'words' => array_map(self::words(...), $names ?: [$name])];
    }

    /**
     * الشيءُ نفسُه في وحدتين (اشتراكٌ ومصروفٌ متكرّر): مبلغٌ واحدٌ واسمٌ متقاربٌ في ثلاثة أيّام. يُحسب مرّةً ويُذكر.
     * واسمان لا يتقاربان يُحسبان كلاهما، ويُقال: قد يكونان واحداً.
     *
     * @return list<array{name: string, with: string, day: string, amount: BigDecimal}>
     */
    private function once(): array
    {
        $twice = $kept = $both = $at = $took = [];
        $rank = [self::BEFORE => 0, self::PAID => 1, self::PASSED => 2, self::DUE => 3];
        foreach ($this->items as $x) {
            foreach ($at[(string) $x['amount']] ?? [] as $i) {
                $k = $kept[$i];
                if ($k['kind'] === $x['kind'] || isset($took[$i][$x['kind']]) || self::apart($k['on'], $x['on']) > 3) continue;
                if (! self::alike($k['words'], $x['words'])) {
                    if ($k['kind'] !== 'payroll' && $x['kind'] !== 'payroll' && $x['state'] === self::DUE && $k['state'] === self::DUE) $both["«{$k['name']}» و«{$x['name']}»"] = true;
                    continue;
                }
                $took[$i][$x['kind']] = true;
                if ($rank[$x['state']] > $rank[$k['state']]) $kept[$i]['state'] = $x['state'];
                if ($rank[$kept[$i]['state']] > 1) $twice[] = ['name' => $x['name'], 'with' => $k['name'], 'day' => $x['on'], 'amount' => $x['amount']];
                $kept[$i]['usual'] = $k['usual'] || $x['usual'];
                continue 2;
            }
            $at[(string) $x['amount']][] = count($kept);
            $kept[] = $x;
        }
        $this->items = $kept;
        if ($both !== []) $this->notes[] = 'مبلغٌ واحدٌ ويومٌ واحدٌ في وحدتين باسمين مختلفين، فحُسب كلاهما: ' . self::few(array_keys($both)) . '. إن كانا شيئاً واحداً فأوقف أحدَهما.';

        return $twice;
    }

    /**
     * اسمان لشيءٍ واحد: كلماتُ أحدهما كلُّها في الآخر، وفيها كلمةٌ من ثلاثة أحرفٍ فأكثر.
     *
     * @param  list<list<string>>  $a
     * @param  list<list<string>>  $b
     */
    private static function alike(array $a, array $b): bool
    {
        foreach ($a as $x) foreach ($b as $y) {
            [$few, $many] = count($x) <= count($y) ? [$x, $y] : [$y, $x];
            if (array_diff($few, $many) === [] && array_filter($few, fn (string $w) => mb_strlen($w) >= 3) !== []) return true;
        }

        return false;
    }

    /** كلماتُ الاسم بلا أداة تعريفٍ ولا ما يتكرّر في كلِّ التزام. و«دفعة» وحدَها تبقى كما هي @return list<string> */
    private static function words(string $name): array
    {
        $all = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(hub_ar_norm($name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $all = array_map(fn (string $w) => mb_strlen($w) > 4 ? (string) preg_replace('/^(وال|بال|كال|لل|ال)/u', '', $w) : $w, $all);

        return array_values(array_unique(array_diff($all, self::COMMON) ?: $all));
    }

    /** ثلاثةُ أسماءٍ وعددُ الباقي @param list<string> $names */
    public static function few(array $names): string
    {
        return implode('، ', array_slice($names, 0, 3)) . (count($names) > 3 ? '، و' . (count($names) - 3) . ' غيرُها' : '');
    }

    private function tooOld(): string
    {
        return CarbonImmutable::parse($this->first, 'UTC')->subDays(self::LATE_DAYS)->toDateString();
    }

    public static function apart(string $a, string $b): int
    {
        return abs(Settling::days($a, $b));
    }

    /** مواعيدُ السلسلة بين `since` و`last`: رقمُ الموعد من المكتوب (0) ⇒ يومُه @return array<int, string> */
    private function dates(string $anchor, int $step): array
    {
        $out = [];
        for ($i = intdiv(self::months(substr($anchor, 0, 7), substr($this->since, 0, 7)), $step) - 1; ($on = self::plus($anchor, $i * $step)) <= $this->last; $i++) if ($on >= $this->since) $out[$i] = $on;

        return $out;
    }

    private static function months(string $from, string $to): int
    {
        return 12 * ((int) substr($to, 0, 4) - (int) substr($from, 0, 4)) + (int) substr($to, 5, 2) - (int) substr($from, 5, 2);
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
