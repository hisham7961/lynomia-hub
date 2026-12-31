<?php

namespace App\Support\Metrics\Planning;

use App\Models\PlanningCashFloor;
use App\Models\User;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Cash;
use App\Support\Metrics\Books\HeldCash;
use App\Support\Metrics\Books\Ledger;
use App\Support\Metrics\Unavailable;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * **النقدُ في 13 أسبوعاً قادمة، ومتى ينزل عن الحدّ.**
 *
 * يبدأ من نقد الدفاتر في آخر يومٍ مكتمل، ثم خطّان لا يُخلطان:
 *
 *  - `recorded` ممّا هو مسجَّل: ذممُ العملاء في الموعد الذي اعتادوا السدادَ فيه، وذممُ المورّدين في استحقاقها، وما في الطريق إلى البنك، والتزاماتُ Hub.
 *  - `expected` فوقه ما نتوقعه: تحصيلُ ما سيُباع، ناقصَ تكلفته، ناقصَ المصروف المعتاد.
 *
 * ولا يُعدّ شيءٌ مرّتين: ما وصل من التزامات Hub إلى الدفاتر يُحسب منها (`Booked`)، وما كُتب منها في وحدتين يُحسب مرّة، والمصروفُ المعتادُ بلا ما حلّ منها فيه.
 * ولا يسقط شيءٌ بلا كلمة: البدايةُ نقدُ الدفاتر، فموعدٌ مضى ولا أثرَ له فيها لم يخرج منها بعد.
 *
 * والتجربةُ (`Levers`) تمرّ بالحساب نفسِه، فتجربةٌ صفريّةٌ هي الأصلُ حرفاً بحرف. ولا يُكتب شيء.
 *
 * من حُجب عنه رصيدُ البنوك أو نقصه حقٌّ في مكوّنٍ واحدٍ لا يرى شيئاً من هذا: الباقي يكشف المحجوبَ بالطرح.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/CashFlow/{CashFlowEngine,OpenItemSchedule,BalanceChain}.php
 */
final class CashAhead
{
    public const WEEKS = 13;
    private const DAYS = self::WEEKS * 7;

    /** التكلفةُ من آخر سنة، والمصروفُ المعتادُ من آخر نصفها */
    private const COST_MONTHS = 12;
    private const EXPENSE_MONTHS = 6;

    /** موعدٌ مضى ولا أثرَ له في الدفاتر: يُنتظر أثرُه هذه المدّة، ثم يُقال ولا يُحسب حتى يمضيَ شهر */
    private const WAIT_DAYS = 10;
    private const SAY_DAYS = 31;

    /** المكوّنُ ⇒ [اسمُه، أمسجَّلٌ هو، أساسُه] */
    public const PARTS = [
        'receivable' => ['تحصيل ما على العملاء', true, 'فواتيرُ قائمةٌ في الدفاتر، في الموعد الذي اعتاد كلُّ عميلٍ السدادَ فيه'],
        'payable' => ['سداد ما علينا', true, 'فواتيرُ المورّدين القائمةُ في الدفاتر، في استحقاقها'],
        'transit' => ['في الطريق إلى البنك', true, 'شيكاتٌ ودفعاتٌ سُجّلت في آخر ' . InTransit::DAYS . ' يوماً ولم يظهر صرفُها في دفتر البنك، داخلةً وخارجة، في أوّل يوم'],
        'held' => ['نقد محجوز', true, 'ما حُجز في «دفاتر الشركة»: يخرج من المتاح في أوّل يومٍ لحجزه، ويعود بعد آخره'],
        'payroll' => ['الرواتب', true, 'مسيّراتُ Hub، والشهرُ الذي لا مسيّرَ له مثلُ آخرِ مسيّر'],
        'subs' => ['الاشتراكات', true, 'اشتراكاتُ Hub النشطةُ في مواعيد تجديدها'],
        'recur' => ['المصروفات المتكررة', true, 'مصروفاتُ Hub المتكرّرةُ في مواعيدها'],
        'obligations' => ['التزامات العقود', true, 'التزاماتُ العقود القائمةُ في Hub، عدا عقودِ العملاء'],
        'trial' => ['المصروف الجديد', true, 'من التجربة'],
        'sales' => ['تحصيل ما سيُباع', false, 'توقعُ إيراد الدفاتر، بعد المدّة المعتادة بين الفاتورة وسدادها'],
        'cost' => ['تكلفة ما سيُباع', false, 'نسبةُ التكلفة من الإيراد في آخر 12 شهراً، بعد المدّة المعتادة لسداد المورّدين'],
        'expense' => ['المصروف المعتاد', false, 'متوسطُ آخر 6 أشهرٍ بلا إهلاك، بعد طرح ما حلّ فيها من التزامات Hub المتكرّرة: فتلك محسوبةٌ بأسمائها'],
    ];

    /** @var array<string, mixed> */
    private array $facts = [];

    private function __construct(private readonly Books $b, private readonly string $state, private readonly ?string $reason, private readonly ?string $day = null,
        private readonly ?string $through = null)
    {
    }

    public static function for(?User $u, string $companyId): self
    {
        $b = Books::for($u, $companyId);
        if ($b->stop === null && ! $b->cash) return new self($b, Unavailable::CASH_HIDDEN, Unavailable::text(Unavailable::CASH_HIDDEN));
        $no = $b->stop === null ? Commitments::missingRights($u) : [];

        return $no === [] ? self::over($b) : new self($b, Unavailable::NOT_PERMITTED, 'النقدُ القادم يجمع ما لا تراه في Hub: ' . implode('، ', $no) . '. ولا يُعرض بعضُه، فالفرقُ يكشف المحجوب');
    }

    /** للعمل المجدول بلا مستخدم. الناتجُ لا يُعرض إلا على من يجتاز `for` */
    public static function forCompany(string $companyId): self
    {
        return self::over(Books::forCompany($companyId));
    }

    private static function over(Books $b): self
    {
        $w = $b->at('aging', Track::yesterday());
        if ($w->stop !== null) return new self($b, $w->stop, Unavailable::text($w->stop, $w->detail));
        $day = $w->whole ? $w->day() : CarbonImmutable::parse($w->day(), 'UTC')->subDay()->toDateString();
        if (Settling::days($day, Track::yesterday()) > Track::STALE_DAYS) return new self($b, Unavailable::SOURCE_BEHIND, "الدفترُ المستوردُ واقفٌ عند {$day}، فلا يُبنى عليه ما يأتي");
        $cash = Cash::at($b, $day);
        if ($cash['state'] !== 'ok') return new self($b, $cash['state'], $cash['reason']);
        $c = new self($b, 'ok', null, $day, $w->through);
        $c->load($cash, $w->held);

        return $c;
    }

    public function isOk(): bool
    {
        return $this->state === 'ok';
    }

    /** أيُحكم به آليّاً؟ مكتملٌ حتى أمس، ومطابَقٌ بأودو، ولم يسقط منه شيء */
    public function isWhole(): bool
    {
        return $this->isOk() && $this->day === Track::yesterday() && $this->facts['whole'];
    }

    /** ما يُقرأ مرّةً واحدة، ثم تُجرَّب عليه المقابضُ بلا استعلام @param array<string, mixed> $cash */
    private function load(array $cash, int $held): void
    {
        $b = $this->b;
        $day = (string) $this->day;
        $first = Ledger::after($day);
        $last = CarbonImmutable::parse($day, 'UTC')->addDays(self::DAYS)->toDateString();

        [$in, $credit] = $this->openLines('receivable');
        [$out, , $unmatched] = $this->openLines('payable');
        $collect = Settling::read($b, 'receivable', $day, $in);
        $pay = Settling::read($b, 'payable', $day, $out);
        $ahead = $this->ahead();
        $known = Commitments::between($b->companyId, $b->currency, min($ahead['from'] ?? $first, CarbonImmutable::parse($first, 'UTC')->subDays(self::SAY_DAYS + Booked::WITHIN_DAYS)->toDateString()), $first, $last);
        [$items, $same, $said] = $this->unpaid($known['items'], $unmatched, $first);
        if ($ahead['reason'] === null) $ahead['usual'] = $this->usual($ahead, $known['items']);

        $floor = PlanningCashFloor::query()->where('company_id', $b->companyId)->orderBy('id')->first();
        $fits = $floor !== null && $floor->currency === $b->currency;
        $gaps = $known['gaps'];
        if ($floor !== null && ! $fits) $gaps[] = "الحدُّ مكتوبٌ بعملة {$floor->currency} والدفترُ بغيرها، فالقياسُ على الصفر. أعد كتابتَه.";
        $behind = \App\Support\Sources\MirrorFreshness::for($b->sources, 'aging')['unmatched'];
        $notes = [...$said, ...$known['notes'], ...($ahead['reason'] !== null ? [] : array_map(fn (string $n) => 'في توقع الإيراد: ' . $n, BudgetReading::doubts($ahead['forecast'], $ahead['history'], $b->currency))), ...($held > 0 ? ["صفوفٌ وصلت من المصدر ولم تُحفظ بعد ({$held})، فالرقمُ قد ينقصها."] : []), ...\App\Support\Sources\MirrorFreshness::unmatchedNote($behind),
            ...($day < Track::yesterday() ? ["المستوردُ كاملاً حتى {$day}، فالبدايةُ من نقد ذلك اليوم."] : [])];
        $this->facts = ['opening' => BigDecimal::of($cash['total']), 'past' => $cash['weeks'], 'in' => $in, 'out' => $out, 'items' => $items, 'collect' => $collect, 'pay' => $pay,
            'same' => $same, 'twice' => $known['twice'], 'gaps' => $gaps, 'notes' => $notes, 'whole' => $held === 0 && $behind === null, 'credit' => $credit,
            'floor' => $fits ? BigDecimal::of($floor->amount) : null, 'other' => $this->undated($day), 'transit' => InTransit::of($b, $day), 'held' => HeldCash::ahead($b, $day), 'locked' => $cash['held'], 'ahead' => $ahead];
    }

    /**
     * السطورُ الموجبةُ بعد خصم ما للطرف من دفعاتٍ وإشعاراتٍ لم تُطابَق، من أقدم ما عليه. رصيدُ طرفٍ لا يُنقص ما على غيره.
     *
     * @return array{0: list<array{key: string, entry: string, due: string, rest: BigDecimal}>, 1: BigDecimal, 2: array<string, list<int>>} والثاني ما بقي للأطراف بلا مقابل، والثالثُ
     *   سطورُه: ما لم يُستهلك من أحدثِ دفعاتهم
     */
    private function openLines(string $side): array
    {
        $credit = $lines = $minus = [];
        foreach ($this->b->ledger->sources as $s) {
            $accounts = $this->b->ledger->idsOf($s, [Aging::SIDES[$side]]);
            if ($accounts === []) continue;
            foreach (Aging::open($s, $accounts, (string) $this->day, $side === 'receivable')->orderBy('r.due')->orderBy('r.line')->get(['r.line', 'r.partner', 'r.entry', 'r.due', 'r.rest']) as $r) {
                $key = $s->id . ':' . (int) $r->partner;
                $rest = Ledger::decimal($r->rest);
                if ($rest->isNegative()) {
                    $credit[$key] = ($credit[$key] ?? BigDecimal::zero())->plus($rest->negated());
                    $minus[$key][] = [substr((string) $r->entry, 0, 10), (int) $r->line, $rest->negated()];
                } else $lines[] = ['key' => $key, 'entry' => substr((string) $r->entry, 0, 10), 'due' => substr((string) $r->due, 0, 10), 'rest' => $rest];
            }
        }
        usort($lines, fn (array $a, array $b) => $a['due'] <=> $b['due']);
        $out = [];
        foreach ($lines as $l) {
            $use = BigDecimal::min($l['rest'], $credit[$l['key']] ?? BigDecimal::zero());
            if ($use->isPositive()) {
                $credit[$l['key']] = $credit[$l['key']]->minus($use);
                $l['rest'] = $l['rest']->minus($use);
            }
            if ($l['rest']->isPositive()) $out[] = $l;
        }

        $left = [];
        foreach ($credit as $key => $rest) {
            rsort($minus[$key]);
            foreach ($minus[$key] as [, $line, $amount]) {
                if ($amount->isGreaterThan($rest)) break;
                $rest = $rest->minus($amount);
                $left[explode(':', $key, 2)[0]][] = $line;
            }
        }

        return [$out, array_reduce($credit, fn (BigDecimal $c, BigDecimal $v) => $c->plus($v), BigDecimal::zero()), $left];
    }

    /**
     * ما لم يصل من التزامات Hub إلى الدفاتر. وموعدٌ مضى ولا يقول Hub أدُفع: يُحسب في أوّل يومٍ ما دام قريباً، ثم يُقال ولا يُحسب.
     * وما سُجّل في Hub مدفوعاً ولا قيدَ له يُقال ولا يُحسب: قد لا يكون قُيّد بعد، وقد يكون قُيّد مجزَّأً.
     *
     * @param  list<array<string, mixed>>  $all  كما تخرج من `Commitments`
     * @param  array<string, list<int>>  $unmatched
     * @return array{0: list<array{kind: string, name: string, on: string, day: string, amount: BigDecimal}>, 1: list<array<string, mixed>>, 2: list<string>}
     */
    private function unpaid(array $all, array $unmatched, string $first): array
    {
        $back = fn (int $days) => CarbonImmutable::parse($first, 'UTC')->subDays($days)->toDateString();
        // وما تقدّم موعدُه بعده يأخذ قيدَه، فلا يُؤخذ لغيره
        $ask = array_values(array_filter($all, fn (array $x) => $x['state'] === Commitments::DUE || $x['on'] >= $back(self::SAY_DAYS + Booked::WITHIN_DAYS)));
        $found = Booked::traces($this->b, (string) $this->day, $ask, $unmatched);
        $items = $same = $waits = $gone = $paid = [];
        foreach ($ask as $i => $x) {
            $called = "«{$x['name']}» ({$x['on']})";
            if (isset($found[$i])) {
                if ($x['state'] === Commitments::DUE) $same[] = ['name' => $x['name'], 'day' => $x['on'], 'amount' => $x['amount'], 'document' => $found[$i]['name'], 'document_day' => $found[$i]['day']];
                continue;
            }
            if ($x['state'] === Commitments::PAID && $x['on'] >= $back(self::WAIT_DAYS)) $paid[] = $called;
            if (in_array($x['state'], [Commitments::BEFORE, Commitments::PAID], true)) continue;
            if ($x['state'] === Commitments::PASSED && $x['on'] < $back(self::WAIT_DAYS)) {
                if ($x['on'] >= $back(self::SAY_DAYS) && $x['kind'] !== 'subs') $gone[] = $called;   // الاشتراكُ يُخصم وحدَه: لا ينتظر من يدفعه
                continue;
            }
            if ($x['state'] === Commitments::PASSED) $waits[] = $called;
            $items[] = ['kind' => $x['kind'], 'name' => $x['name'], 'on' => $x['on'], 'day' => max($x['on'], $first), 'amount' => $x['amount']];
        }

        return [$items, $same, [...($waits === [] ? [] : ['حلّ موعدُها ولا قيدَ بمبلغها في الدفاتر، فحُسبت في أوّل يوم: ' . Commitments::few($waits) . '.']),
            ...($gone === [] ? [] : ['مضى على موعدها أكثرُ من ' . self::WAIT_DAYS . ' أيامٍ ولا قيدَ بمبلغها في الدفاتر، فلم تُحسب: ' . Commitments::few($gone) . '. إن لم تُدفع فالنقدُ أقلُّ بها.']),
            ...($paid === [] ? [] : ['مسجَّلةٌ في Hub مدفوعةً أو مكتملة، ولا قيدَ بمبلغها في الدفاتر، فلم تُحسب: ' . Commitments::few($paid) . '. إن لم تُقيَّد بعدُ فالنقدُ أقلُّ بها.'])]];
    }

    /**
     * متوسطُ المصروف في الشهر بلا ما حلّ في تلك الأشهر من التزامات Hub: ما هو آتٍ منها محسوبٌ باسمه. فاشتراكٌ سنويّ يحلّ لأوّل مرّةٍ لا يُنقص المعتاد،
     * وتأمينٌ دُفع في الربيع لا يُنتظر في الخريف.
     *
     * @param  array<string, mixed>  $ahead
     * @param  list<array<string, mixed>>  $known
     */
    private function usual(array $ahead, array $known): BigDecimal
    {
        $rest = $ahead['spent'];
        foreach ($known as $x) if ($x['usual'] && $x['on'] >= $ahead['from'] && $x['on'] < $ahead['until']) $rest = $rest->minus($x['amount']);

        return BigDecimal::max($rest, BigDecimal::zero())->dividedBy(self::EXPENSE_MONTHS, 6, RoundingMode::HalfUp);
    }

    /** ضرائبُ والتزاماتٌ متداولةٌ أخرى: رصيدٌ علينا بلا موعد، فلا يدخل ويُقال */
    private function undated(string $day): BigDecimal
    {
        $sum = BigDecimal::zero();
        foreach ($this->b->ledger->sources as $s) {
            $ids = $this->b->ledger->idsOf($s, ['liability_current', 'liability_credit_card']);
            if ($ids !== []) $sum = $sum->minus(Ledger::decimal(Ledger::posted($s)->whereIn('l.account_odoo_id', $ids)->where('l.entry_day', '<', Ledger::after($day))->selectRaw('sum(' . Ledger::exactly('l.debit - l.credit') . ') as v')->value('v')));
        }

        return $sum;
    }

    /** ما يُبنى منه الخطُّ الثاني: الإيرادُ المتوقَّعُ لكلِّ شهر، ونسبةُ التكلفة، وما صُرف في آخر الأشهر ومداها. أو سببُ غيابه @return array<string, mixed> */
    private function ahead(): array
    {
        $t = Track::ofOpenBooks($this->b, Basis::INCOME);
        $f = $t->forecast(5);
        if ($f['state'] !== 'ok') return ['reason' => (string) $f['reason']];
        $h = $t->history();
        $n = $h->count();
        $days = Track::bookDays($this->b, (string) $t->readFrom, (string) $t->asOf);
        $sum = function (int $months, string $part) use ($days, $h, $n): BigDecimal {
            $v = BigDecimal::zero();
            foreach ($days as $d => $parts) if ($d >= $h->months[$n - $months] . '-01' && $d < $h->next . '-01') $v = $v->plus($parts[$part]);

            return $v;
        };
        [$income, $cost] = [$sum(self::COST_MONTHS, 'income'), $sum(self::COST_MONTHS, 'cost')];
        if (! $income->isPositive()) return ['reason' => 'لا إيرادَ في الدفاتر في آخر سنة'];
        if (! $cost->isPositive()) return ['reason' => 'لا تكلفةَ مبيعاتٍ مرحّلةً في آخر سنة، فلا يُعرف ما يحتاجه البيعُ القادم من شراء'];

        return ['reason' => null, 'forecast' => $f, 'history' => $h, 'ratio' => $cost->dividedBy($income, 8, RoundingMode::HalfUp),
            'spent' => $sum(self::EXPENSE_MONTHS, 'expense'), 'from' => $h->months[$n - self::EXPENSE_MONTHS] . '-01', 'until' => $h->next . '-01'];
    }

    // ── الحساب ──

    /** @return array<string, mixed> `weeks` لكلِّ أسبوعٍ رصيداه في آخره ومداهما وأدنى يومٍ فيه ومكوّناتُه، و`recorded` و`expected` أدنى نقطةٍ في كلٍّ وأوّلُ نزولٍ عن الحدّ */
    public function run(?Levers $x = null): array
    {
        $x ??= Levers::none();
        $out = ['state' => $this->state, 'reason' => $this->reason, 'currency' => $this->isOk() ? $this->b->currency : null, 'as_of' => $this->day, 'complete_through' => $this->through, 'opening' => null, 'floor' => null, 'past' => [], 'weeks' => [], 'days' => [],
            'recorded' => null, 'expected' => null, 'expected_reason' => null, 'stuck' => null, 'gaps' => [], 'notes' => [], 'same' => [], 'twice' => [], 'items' => [], 'basis' => []];
        if (! $this->isOk()) return $out;

        $f = $this->facts;
        $flows = ['base' => $this->flows($x, 50, 'value'), 'fast' => $this->flows($x, 25, 'high'), 'slow' => $this->flows($x, 75, 'low')];
        $second = $f['ahead']['reason'] === null && $f['collect']->isMeasured();
        $why = $second ? null : ($f['ahead']['reason'] ?? 'فواتيرُ العملاء المسدَّدةُ في آخر سنتين ' . $f['collect']->settled() . '، ويلزم ' . Settling::COMPANY_MIN . ' ليُعرف متى يُحصَّل ما سيُباع');
        $ranged = $second && $flows['fast']['ranged'] && $flows['slow']['ranged'];

        $line = function (string $flow, bool $onlyRecorded) use ($flows, $f): array {
            $run = $f['opening'];
            $out = [];
            for ($d = 1; $d <= self::DAYS; $d++) {
                foreach ($flows[$flow]['by'] as $part => $days) if (isset($days[$d]) && (! $onlyRecorded || self::PARTS[$part][1])) $run = $run->plus($days[$d]);
                $out[$d] = $run;
            }

            return $out;
        };
        $recorded = [$line('base', true), $line('slow', true), $line('fast', true)];
        $expected = $second ? [$line('base', false), $ranged ? $line('slow', false) : null, $ranged ? $line('fast', false) : null] : [null, null, null];

        // تحصيلٌ أسرعُ لا يرفع الرصيدَ كلَّ يوم: ما جاء مبكّراً لا يجيء بعده. فالمدى غلافُ الثلاثة، ولا يخرج الرقمُ منه
        foreach ([&$recorded, &$expected] as &$three) {
            if (($three[1] ?? null) === null) continue;
            foreach ($three[0] as $d => $v) [$three[1][$d], $three[2][$d]] = [BigDecimal::min($v, $three[1][$d], $three[2][$d]), BigDecimal::max($v, $three[1][$d], $three[2][$d])];
        }
        unset($three);

        $start = CarbonImmutable::parse((string) $this->day, 'UTC');
        $on = fn (int $d) => $start->addDays($d)->toDateString();
        $floor = $f['floor'] ?? BigDecimal::zero();
        $text = fn (?BigDecimal $v) => $v === null ? null : Money::of($v, $this->b->currency)->toString();
        $judge = function (?array $line, ?array $low, ?array $high) use ($floor, $on, $text): ?array {
            if ($line === null) return null;
            $day = 1;
            foreach ($line as $d => $v) if ($v->isLessThan($line[$day])) $day = $d;
            $under = fn (?array $l) => $l === null ? null : array_key_first(array_filter($l, fn (BigDecimal $v) => $v->isLessThan($floor)));
            $when = fn (?int $d) => $d === null ? null : ['day' => $on($d), 'week' => intdiv($d - 1, 7) + 1];
            $first = $under($line);

            return ['end' => $text($line[self::DAYS]), 'lowest' => ['day' => $on($day), 'amount' => $text($line[$day])], 'short' => $line[$day]->isLessThan($floor) ? $text($floor->minus($line[$day])) : null, 'below' => $when($first), 'below_even_at_best' => $first !== null && $under($high) !== null, 'may_below' => $first === null ? $when($under($low)) : null];
        };

        $weeks = [];
        for ($i = 1; $i <= self::WEEKS; $i++) {
            $end = 7 * $i;
            $parts = [];
            foreach ($flows['base']['by'] as $part => $days) {
                if (($part === 'trial' && $x->expense->isZero()) || ($part === 'held' && $f['held'] === []) || (! $second && ! self::PARTS[$part][1])) continue;
                $v = BigDecimal::zero();
                for ($d = $end - 6; $d <= $end; $d++) $v = $v->plus($days[$d] ?? 0);
                $parts[$part] = $text($v);
            }
            $weeks[] = ['week' => $i, 'from' => $on($end - 6), 'to' => $on($end), 'recorded' => $text($recorded[0][$end]), 'recorded_low' => $text($recorded[1][$end]), 'recorded_high' => $text($recorded[2][$end]),
                'expected' => $text($expected[0][$end] ?? null), 'low' => $text($expected[1][$end] ?? null), 'high' => $text($expected[2][$end] ?? null),
                'lowest' => $text(BigDecimal::min(...array_slice($expected[0] ?? $recorded[0], $end - 7, 7))), 'parts' => $parts];
        }
        // الخطُّ يوماً بيوم للرسم: أدنى نقطةٍ قد تقع وسطَ أسبوع
        [$v, $low, $high] = $second ? $expected : $recorded;
        $days = array_map(fn (int $d) => ['day' => $on($d), 'value' => $text($v[$d]), 'low' => $text($low[$d] ?? null), 'high' => $text($high[$d] ?? null)], range(1, self::DAYS));
        $money = fn (array $rows) => array_map(fn (array $r) => ['amount' => $text($r['amount'])] + $r, $rows);
        $base = $flows['base'];

        return ['opening' => $text($f['opening']), 'floor' => $text($f['floor']), 'past' => $f['past'], 'weeks' => $weeks, 'days' => $days, 'recorded' => $judge(...$recorded), 'expected' => $judge(...$expected), 'expected_reason' => $why,
            'stuck' => $base['stuck']->isZero() ? null : ['amount' => $text($base['stuck']), 'documents' => $base['stuck_n'], 'measured' => $f['collect']->isMeasured()], 'gaps' => $f['gaps'], 'notes' => $this->notes($base, $x, $second),
            'same' => $money($f['same']), 'twice' => $money($f['twice']), 'items' => $money($f['items']),
            'basis' => array_map(fn (string $k) => ['key' => $k, 'label' => self::PARTS[$k][0], 'recorded' => self::PARTS[$k][1], 'from' => self::PARTS[$k][2]], array_keys($weeks[0]['parts']))] + $out;
    }

    /**
     * حركاتُ الأيّام القادمة بإشارتها، ومعها ما لا يُقدَّر موعدُه.
     *
     * @param  int  $percent  25 تحصيلٌ أسرع، و50 المعتاد، و75 أبطأ
     * @param  'value'|'low'|'high'  $sales  أيُّ حدٍّ من توقع الإيراد
     * @return array{by: array<string, array<int, BigDecimal>>, stuck: BigDecimal, stuck_n: int, ranged: bool}
     */
    private function flows(Levers $x, int $percent, string $sales): array
    {
        $f = $this->facts;
        $today = (string) $this->day;
        $by = array_fill_keys(array_keys(self::PARTS), []);
        $put = function (string $part, int $d, BigDecimal $v) use (&$by): void {
            $d = max(1, $d);
            if ($d <= self::DAYS) $by[$part][$d] = ($by[$part][$d] ?? BigDecimal::zero())->plus($v);
        };
        $measured = $f['collect']->isMeasured();
        $stuck = BigDecimal::zero();
        $n = 0;
        foreach ($f['in'] as $l) {
            $late = Settling::days($l['due'], $today);
            $wait = $measured ? $f['collect']->wait($l['key'], $late, $percent) : ($late < 0 ? -$late : null);   // بلا عادةٍ مقيسة: ما لم يستحقّ بعد في استحقاقه
            if ($wait === null) {
                $stuck = $stuck->plus($l['rest']);
                $n++;
            } else {
                $put('receivable', max(1, $wait) + $x->delay, $l['rest']);
            }
        }
        foreach ($f['out'] as $l) $put('payable', Settling::days($today, $l['due']), $l['rest']->negated());
        foreach ($f['transit']['lines'] as $l) $put('transit', Settling::days($today, $l['day']), $l['amount']);
        foreach ($f['held'] as $l) $put('held', Settling::days($today, $l['day']), $l['amount']);
        foreach ($f['items'] as $i) $put($i['kind'], Settling::days($today, $i['day']), $i['amount']->negated());
        $tomorrow = CarbonImmutable::parse($today, 'UTC')->addDay();
        if ($x->expense->isPositive()) for ($m = 0; $m <= ($x->monthly ? 3 : 0); $m++) $put('trial', Settling::days($today, $tomorrow->addMonthsNoOverflow($m)->toDateString()), $x->expense->negated());

        $a = $f['ahead'];
        $ranged = false;
        if ($a['reason'] === null && $measured) {
            $ranged = true;
            // ما سيُباع: بقيّةُ الشهر الجاري ثم ما بعده، على الأيّام بالتساوي
            [$lag, $slow, $h] = [$f['collect']->lag($percent), $f['pay']->lag() ?? 0, $a['history']];
            foreach ($a['forecast']['months'] as $k => $m) {
                $dim = History::daysIn($m['month']);
                $done = $k === 0 ? $h->day : 0;
                $until = Settling::days($today, $m['month'] . '-01') - 1;   // اليومُ الذي قبل أوّل الشهر، بعدّاد الأيّام القادمة
                if ($until + $done >= self::DAYS) break;
                if ($m[$sales] === null || $lag === null) {
                    $ranged = false;
                    continue;
                }
                $daily = ($k === 0 ? $m[$sales]->minus($h->soFar()) : $m[$sales])->dividedBy($dim - $done, 6, RoundingMode::HalfUp);
                $in = $daily->multipliedBy($x->onSales())->toScale(6, RoundingMode::HalfUp);
                $cost = $daily->multipliedBy($a['ratio'])->multipliedBy($x->onCost())->toScale(6, RoundingMode::HalfUp)->negated();
                for ($day = $done + 1; $day <= $dim; $day++) {
                    if (($d = $until + $day) < 1) continue;
                    $put('sales', $d + $lag + $x->delay, $in);
                    $put('cost', $d + $slow, $cost);
                }
            }
            if ($a['usual']->isPositive()) for ($d = 1; $d <= self::DAYS; $d++) $put('expense', $d, $a['usual']->dividedBy(History::daysIn($tomorrow->addDays($d - 1)->format('Y-m')), 6, RoundingMode::HalfUp)->negated());
        }

        return ['by' => $by, 'stuck' => $stuck, 'stuck_n' => $n, 'ranged' => $ranged];
    }

    /** @param array<string, mixed> $flow @return list<string> */
    private function notes(array $flow, Levers $x, bool $second): array
    {
        $f = $this->facts;
        $said = fn (BigDecimal $v) => $this->b->said($v);
        $n = $f['notes'];
        if ($f['locked'] !== null) $n[] = 'من نقد الدفاتر ' . $said(BigDecimal::of($f['locked'])) . ' محجوزٌ لا يُصرف، فالأيامُ القادمةُ على ما بقي منه.';
        $measured = $f['collect']->isMeasured();
        if (! $measured) $n[] = 'فواتيرُ العملاء المسدَّدةُ في آخر سنتين ' . $f['collect']->settled() . '، ولا تكفي لمعرفة عادة السداد: ما لم يستحقّ حُسب في استحقاقه، والمتأخّرُ لم يُحسب.';
        if (! $flow['stuck']->isZero()) $n[] = 'على العملاء ' . $said($flow['stuck']) . ' لا يُقدَّر موعدُها' . ($measured ? ': تأخّرت أكثرَ من كلِّ ما سُدّد من قبل، فلم تُحسب داخلاً.' : '.');
        if ($f['other']->isPositive()) $n[] = 'في الدفاتر التزاماتٌ أخرى رصيدُها ' . $said($f['other']) . ' بلا موعد (كالضرائب والرواتب المستحقّة)، فلم تُحسب خارجاً.';
        ['old' => $old, 'unknown' => $unknown] = $f['transit'];
        $both = fn (array $v) => implode(' و', array_filter([$v['in']->isZero() ? '' : 'داخلٌ ' . $said($v['in']), $v['out']->isZero() ? '' : 'خارجٌ ' . $said($v['out'])]));
        if ($both($old) !== '') $n[] = 'دفعاتٌ سُجّلت قبل أكثر من ' . InTransit::DAYS . ' يوماً ولم تُطابَق بكشف البنك: ' . $both($old) . '. فلم تُحسب، والأغلبُ أنها صُرفت: طابِقها في أودو ليصحّ نقدُ الدفاتر.';
        if ($both($unknown) !== '') $n[] = 'في كشف البنك حركاتٌ لم تُطابَق بالدفاتر: ' . $both($unknown) . '. وقد يكون منها سدادٌ ما زال محسوباً قادماً هنا.';
        if ($f['credit']->isPositive()) $n[] = 'للعملاء دفعاتٌ لا فاتورةَ مقابلها، قدرُها ' . $said($f['credit']) . '، ولم يُحسب ردُّها.';
        if (! $second && ! ($x->sales->isZero() && $x->price->isZero())) $n[] = 'الكميّةُ والسعرُ لا يحرّكان النقدَ هنا: لا توقعَ للإيراد يُبنى عليه.';

        return $n;
    }
}
