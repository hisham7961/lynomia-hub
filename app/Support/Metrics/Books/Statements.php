<?php

namespace App\Support\Metrics\Books;

use App\Models\Mirror\OdooCompany;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\Unavailable;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * **القوائمُ من الدفتر**: قائمةُ الدخل، والميزانيةُ العموميّة، وميزانُ المراجعة، وحركةُ النقد.
 *
 * كلُّ حسابٍ تحرّك له موضعٌ في الصفحة. وما لا نوعَ له يظهر في قسمه بمبلغه، والقائمةُ التي لا تتوازن تقول بكم (`gaps`).
 *
 * شكلُ السطر: `key`، و`level` (‏`heading` · `account` · `total` · `gap`)، و`label`، و`code`، و`note`، و`amounts` (العمودُ ⇒ نصٌّ عشريٌّ
 * أو null)، و`open` ما يُفتح منه إلى سطوره، أو null.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Reporting/Statements/{ProfitAndLoss,BalanceSheet,TrialBalance,CashMovement}.php
 */
final class Statements
{
    public const KINDS = ['profit', 'balance', 'trial', 'cashflow'];

    /** @return array<string, mixed> */
    public static function of(Books $b, string $kind, DateRange $range, string $mode = DateRange::PREVIOUS): array
    {
        return match ($kind) {
            'profit' => self::profit($b, $range, $mode),
            'balance' => self::balance($b, $range->to()),
            'trial' => self::trial($b, $range),
            'cashflow' => self::cashFlow($b, $range),
            'expense_kinds', 'income_kinds' => Kinds\KindTotals::of($b, $kind, $range, $mode),
            Tax\RecordedTax::SHEET => Tax\RecordedTax::of($b, $range),
            default => throw new \InvalidArgumentException("قائمةٌ غيرُ معروفة: {$kind}"),
        };
    }

    /** قائمةُ الدخل ومقابلُها. و`figures.gross` مجهولٌ حين لا تكلفةَ مرحّلة: ربحٌ إجماليٌّ يساوي الإيرادَ كذب. @return array<string, mixed> */
    public static function profit(Books $b, DateRange $range, string $mode = DateRange::PREVIOUS): array
    {
        $w = $b->during('books', $range, $mode);
        $out = $b->frame('profit', $w) + ['columns' => ['amount' => 'هذه الفترة', 'previous' => DateRange::MODES[$mode]],
            'comparison' => ['mode' => $mode] + ($w->before ?? $w->range)->toArray(), 'comparison_reason' => $w->beforeStop, 'figures' => null, 'gaps' => [], 'lines' => []];
        if ($w->stop !== null || $w->before === null) return $out;

        $known = $w->beforeStop === null;
        $now = self::byKey($b->ledger->accounts($w->range->from(), $w->range->to(), true));
        $then = $known ? self::byKey($b->ledger->accounts($w->before->from(), $w->before->to(), true)) : [];
        $all = $now + $then;   // ما تحرّك في إحدى الفترتين يظهر، بترتيب الرمز
        uasort($all, fn ($x, $y) => [$x->code === null, (string) $x->code, $x->key] <=> [$y->code === null, (string) $y->code, $y->key]);
        $open = ['from' => $w->range->from(), 'to' => $w->range->to()];

        $lines = $sum = $was = [];
        $costed = $costedWas = false;   // كلُّ فترةٍ من تكلفتها هي: تكلفةُ إحداهما لا تجعل مجملَ الأخرى معلوماً
        foreach (AccountKinds::RESULT as $section => [$heading, $total]) {
            $sum[$section] = $was[$section] = BigDecimal::zero();
            $any = false;
            $lines[] = self::line("heading:{$section}", 'heading', $heading);
            foreach ($all as $key => $a) {
                if (AccountKinds::place($a->kind) !== $section) continue;
                $any = $any || isset($now[$key]);
                if ($section === 'cost_of_sales') {
                    $costed = $any;
                    $costedWas = $costedWas || isset($then[$key]);
                }
                $of = fn (?AccountBalance $x) => $x === null ? BigDecimal::zero() : ($section === 'income' ? $x->movement()->negated() : $x->movement());
                [$n, $p] = [$of($now[$key] ?? null), $of($then[$key] ?? null)];
                $sum[$section] = $sum[$section]->plus($n);
                $was[$section] = $was[$section]->plus($p);
                $lines[] = self::account($a, ['amount' => $b->text($n), 'previous' => $known ? $b->text($p) : null], isset($now[$key]) ? $open : null);
            }
            $lines[] = self::line("total:{$section}", 'total', $total, ['amount' => $b->text($sum[$section]), 'previous' => $known ? $b->text($was[$section]) : null], open: $any ? ['section' => $section] + $open : null);
            if ($section === 'cost_of_sales') {
                $gross = $costed ? $b->text($sum['income']->minus($sum[$section])) : null;
                $grossWas = $costedWas ? $b->text($was['income']->minus($was[$section])) : null;
                $lines[] = self::line('gross', 'total', 'الربح الإجماليّ', ['amount' => $gross, 'previous' => $grossWas], note: match (true) {
                    ! $costed => Unavailable::text(Unavailable::NO_COST),
                    $known && ! $costedWas => 'لا تكلفةَ مبيعاتٍ مرحّلةً في فترة المقارنة، فلا ربحَ إجماليّاً لها',
                    default => null,
                });
            }
        }
        $net = $sum['income']->minus($sum['cost_of_sales'])->minus($sum['operating_expenses']);
        $netWas = $known ? $was['income']->minus($was['cost_of_sales'])->minus($was['operating_expenses']) : null;
        $lines[] = self::line('net', 'total', 'الربح في الدفاتر', ['amount' => $b->text($net), 'previous' => $netWas === null ? null : $b->text($netWas)]);

        $gaps = [];
        $loose = array_filter($all, fn ($a) => AccountKinds::place($a->kind) === AccountKinds::UNPLACED);
        if (Tax\HiddenTax::among($b, $loose)) {
            $gaps[] = ['code' => 'unplaced', 'amount' => null, 'open' => null, 'text' => 'حساباتٌ بلا موضعٍ في القوائم لم تدخل الربح، وفيها ضريبةٌ محجوبةٌ عن حسابك أو لم تُعرف بعد، فلا تُعرض مبالغُها.'];
        } elseif ($loose !== []) {
            $lines[] = self::line('heading:unplaced', 'heading', 'حساباتٌ بلا موضع، لم تدخل الربح');
            foreach ($loose as $key => $a) {
                $lines[] = self::account($a, ['amount' => $b->text(($now[$key] ?? null)?->movement() ?? BigDecimal::zero()), 'previous' => $known ? $b->text(($then[$key] ?? null)?->movement() ?? BigDecimal::zero()) : null],
                    isset($now[$key]) && $b->cash ? $open : null, AccountKinds::label($a->kind));
            }
            $gaps[] = self::unplaced($b, array_intersect_key($now, $loose), fn ($a) => $a->movement(), 'فإن كانت إيراداً أو مصروفاً تغيّر الربحُ بقدرها');
        }
        $gaps[] = self::unbalanced($b, $now);
        $gaps[] = self::closing($b, $w->range, $net, 'هذه الفترة');
        if ($netWas !== null) $gaps[] = self::closing($b, $w->before, $netWas, 'فترة المقارنة');

        return ['figures' => ['income' => $b->text($sum['income']), 'cost_of_sales' => $costed ? $b->text($sum['cost_of_sales']) : null, 'expenses' => $b->text($sum['operating_expenses']),
            'gross' => $gross ?? null, 'net' => $b->text($net),
            'previous' => $netWas === null ? null : ['income' => $b->text($was['income']), 'cost_of_sales' => $costedWas ? $b->text($was['cost_of_sales']) : null, 'expenses' => $b->text($was['operating_expenses']), 'gross' => $grossWas ?? null, 'net' => $b->text($netWas)]]
            + $b->change($net, $netWas), 'gaps' => array_values(array_filter($gaps)), 'lines' => $lines] + $out;
    }

    /** ما للشركة وما عليها في نهاية يوم @return array<string, mixed> */
    public static function balance(Books $b, string $day): array
    {
        $w = Tax\HiddenTax::window($b, $b->withCash($b->at('books', $day)));
        $out = $b->frame('balance', $w) + ['columns' => ['amount' => 'الرصيد'], 'year_start' => Books::yearStart($w->day()), 'figures' => null, 'gaps' => [], 'lines' => []];
        if ($w->stop !== null) return $out;

        $accounts = Tax\HiddenTax::fold($b, $b->ledger->accounts($out['year_start'], $w->day()));
        if ($accounts === null) return $b->frame('balance', Tax\HiddenTax::stopped($w)) + $out;
        $open = ['to' => $w->day()];
        $before = $during = $off = BigDecimal::zero();
        $by = $loose = [];
        foreach ($accounts as $a) {
            $place = AccountKinds::place($a->kind);
            if (AccountKinds::isResult($a->kind)) {
                $before = $before->minus($a->opening);
                $during = $during->minus($a->movement());
            } elseif ($place === AccountKinds::OFF_BALANCE) {
                $off = $off->plus($a->closing());
            } elseif ($place === AccountKinds::UNPLACED) {
                if (! $a->closing()->isZero()) $loose[$a->key] = $a;
            } else {
                $by[$a->kind][] = $a;
            }
        }

        $lines = $totals = [];
        foreach (AccountKinds::BALANCE as $side => $heading) {
            $lines[] = self::line("heading:{$side}", 'heading', $heading);
            $total = BigDecimal::zero();
            foreach (AccountKinds::in($side) as $kind) {
                foreach ($by[$kind] ?? [] as $a) {
                    if ($a->closing()->isZero()) continue;
                    $v = $side === 'assets' ? $a->closing() : $a->closing()->negated();
                    $total = $total->plus($v);
                    $lines[] = self::account($a, ['amount' => $b->text($v)], $open, AccountKinds::label($kind));
                }
            }
            if ($side === 'equity') {
                $lines[] = self::line('result_before', 'account', 'أرباحُ ما قبل السنة الماليّة غيرُ الموزّعة', ['amount' => $b->text($before)], note: "حتى ما قبل {$out['year_start']}");
                $lines[] = self::line('result_of_year', 'account', 'ربحُ السنة الماليّة الجارية', ['amount' => $b->text($during)], note: "من {$out['year_start']} إلى {$w->day()}");
                $total = $total->plus($before)->plus($during);
            }
            $totals[$side] = $total;
            $lines[] = self::line("total:{$side}", 'total', 'مجموع ' . $heading, ['amount' => $b->text($total)]);
        }
        $claims = $totals['liabilities']->plus($totals['equity']);
        $lines[] = self::line('total:claims', 'total', 'مجموع الالتزامات وحقوق الملكيّة', ['amount' => $b->text($claims)]);

        $gaps = [];
        if ($loose !== []) {
            $lines[] = self::line('heading:unplaced', 'heading', 'حساباتٌ بلا موضع');
            foreach ($loose as $a) $lines[] = self::account($a, ['amount' => $b->text($a->closing())], $open, AccountKinds::label($a->kind));
            $gaps[] = self::unplaced($b, $loose, fn ($a) => $a->closing(), 'فيختلف جانبا الميزانية بقدرها');
        }
        if (! $off->isZero()) $lines[] = self::line('off_balance', 'account', 'حساباتٌ خارج الميزانية', ['amount' => $b->text($off)], note: 'يحتفظ بها أودو بجانب الميزانية، ومجموعُها يُفترض صفراً');
        $gaps[] = self::unbalanced($b, $accounts, true);

        return ['figures' => array_map(fn ($v) => $b->text($v), $totals + ['claims' => $claims, 'result_before' => $before, 'result_of_year' => $during]),
            'gaps' => array_values(array_filter($gaps)), 'lines' => $lines] + $out;
    }

    /** @return array<string, mixed> */
    public static function trial(Books $b, DateRange $range): array
    {
        $w = Tax\HiddenTax::window($b, $b->withCash($b->during('books', $range)));
        $out = $b->frame('trial', $w) + ['columns' => ['opening' => 'رصيد أوّل الفترة', 'debit' => 'مدين', 'credit' => 'دائن', 'closing' => 'رصيد آخر الفترة'], 'figures' => null, 'gaps' => [], 'lines' => []];
        if ($w->stop !== null) return $out;

        $accounts = Tax\HiddenTax::fold($b, $b->ledger->accounts($w->range->from(), $w->range->to()), true);
        if ($accounts === null) return $b->frame('trial', Tax\HiddenTax::stopped($w)) + $out;
        $lines = [];
        $sum = array_fill_keys(array_keys($out['columns']), BigDecimal::zero());
        foreach ($accounts as $a) {
            if ($a->isEmpty()) continue;
            $v = ['opening' => $a->opening, 'debit' => $a->debit, 'credit' => $a->credit, 'closing' => $a->closing()];
            foreach ($v as $k => $x) $sum[$k] = $sum[$k]->plus($x);
            // حسابٌ لم يتحرّك في الفترة يُفتح إلى ما صنع رصيدَه
            $open = $a->debit->isZero() && $a->credit->isZero() ? ['to' => $w->range->to()] : ['from' => $w->range->from(), 'to' => $w->range->to()];
            $lines[] = self::account($a, array_map(fn ($x) => $b->text($x), $v), $open, AccountKinds::label($a->kind));
        }
        $figures = array_map(fn ($x) => $b->text($x), $sum);
        $lines[] = self::line('total', 'total', 'المجموع', $figures);
        $loose = array_filter($accounts, fn ($a) => AccountKinds::place($a->kind) === AccountKinds::UNPLACED && ! $a->closing()->isZero());

        return ['figures' => $figures, 'gaps' => array_values(array_filter([self::unbalanced($b, $accounts, true),
            $loose === [] ? null : self::unplaced($b, $loose, fn ($a) => $a->closing(), 'فلا تدخل قائمةَ الدخل ولا جانباً من الميزانية')])), 'lines' => $lines] + $out;
    }

    /** ما الذي زاد النقدَ وما الذي نقّصه: الأطرافُ الأخرى لقيود النقد، دائنٌ ناقص مدين كي يُقرأ الداخلُ موجباً @return array<string, mixed> */
    public static function cashFlow(Books $b, DateRange $range): array
    {
        $w = Tax\HiddenTax::window($b, $b->withCash($b->during('books', $range)));
        $out = $b->frame('cashflow', $w) + ['columns' => ['amount' => 'المبلغ'], 'figures' => null, 'gaps' => [], 'lines' => []];
        if ($w->stop !== null) return $out;

        [$from, $to] = [$w->range->from(), $w->range->to()];
        $opening = $closing = BigDecimal::zero();
        $sides = $others = [];
        $roles = Choices\AccountRoles::of($b);
        foreach ($b->ledger->sources as $s) {
            $cash = $b->ledger->idsOf($s, [AccountKinds::CASH]);
            if ($cash === []) continue;
            $one = Ledger::exactly('l.debit - l.credit');
            $r = Ledger::posted($s)->whereIn('l.account_odoo_id', $cash)->where('l.entry_day', '<', Ledger::after($to))
                ->selectRaw("sum(case when l.entry_day < ? then {$one} end) as opening, sum({$one}) as closing", [$from])->first();
            $opening = $opening->plus(Ledger::decimal($r->opening ?? null));
            $closing = $closing->plus(Ledger::decimal($r->closing ?? null));
            $rows = Ledger::posted($s)->joinSub(self::touching($s, $cash, $from, $to), 't', 't.move', '=', 'l.move_odoo_id')
                ->where('l.entry_day', '>=', $from)->where('l.entry_day', '<', Ledger::after($to))
                ->where(fn ($q) => $q->whereNull('l.account_odoo_id')->orWhereNotIn('l.account_odoo_id', $cash))
                ->groupBy('l.account_odoo_id')->selectRaw('l.account_odoo_id as account, sum(' . Ledger::exactly('l.credit - l.debit') . ') as amount')->get();
            foreach ($rows as $x) {
                $kind = $b->ledger->account((string) $s->id, $x->account === null ? null : (int) $x->account)['kind'];
                $role = $roles[$s->id . ':' . (int) $x->account] ?? null;   // حسابُ قرضٍ أو مالكٍ اعتُمد دورُه: قسمُه بدوره لا بنوعه
                $kind = $role !== null ? "role:{$role}" : (AccountKinds::known($kind) ? (string) $kind : '');
                if (! Tax\HiddenTax::is($b, (string) $s->id, $x->account === null ? null : (int) $x->account) && ! Ledger::decimal($x->amount)->isZero()) $others[$kind] = true;
                $sides[$kind] = ($sides[$kind] ?? BigDecimal::zero())->plus(Ledger::decimal($x->amount));
            }
        }

        foreach ($sides as $kind => $v) if (! $v->isZero() && Tax\HiddenTax::alone($b, (string) $kind, $others)) return $b->frame('cashflow', Tax\HiddenTax::stopped($w)) + $out;

        $lines = [self::line('opening', 'total', 'النقد في الدفتر أوّلَ الفترة', ['amount' => $b->text($opening)])];
        $net = BigDecimal::zero();
        $parts = $loose = [];
        foreach (AccountKinds::CASH_FLOW as $section => $heading) {
            $total = BigDecimal::zero();
            $rows = [];
            foreach ($sides as $kind => $v) {
                $role = str_starts_with((string) $kind, 'role:');
                [$of, $name] = $role ? Choices\AccountRoles::cashFlow(substr((string) $kind, 5)) : AccountKinds::cashFlow($kind);
                if ($of !== $section || $v->isZero()) continue;
                $total = $total->plus($v);
                $rows[] = self::line('from:' . ($kind ?: 'none'), 'account', $name, ['amount' => $b->text($v)],
                    note: $kind === 'asset_current' ? 'تشمل ما مرّ بحسابٍ وسيطٍ قبل البنك' : null, open: ['section' => $role ? (string) $kind : ($kind === '' ? AccountKinds::UNPLACED : "kind:{$kind}"), 'cash' => '1', 'from' => $from, 'to' => $to]);
            }
            $parts[$section] = $total;
            $net = $net->plus($total);
            if ($rows === []) continue;
            array_push($lines, self::line("heading:{$section}", 'heading', $heading), ...$rows);
            $lines[] = self::line("total:{$section}", 'total', 'صافي ' . $heading, ['amount' => $b->text($total)]);
            if ($section === AccountKinds::UNPLACED) $loose[] = ['code' => 'unplaced', 'amount' => $b->text($total), 'text' => 'حركةُ نقدٍ مقابلَ حساباتٍ بلا موضعٍ صافيها ' . $b->said($total) . '.', 'open' => null];
        }
        $lines[] = self::line('net', 'total', 'صافي الحركة', ['amount' => $b->text($net)]);
        $lost = $closing->minus($opening)->minus($net);
        if (! $lost->isZero()) {
            $lines[] = self::line('unexplained', 'gap', 'حركةٌ بلا طرفٍ مقابل', ['amount' => $b->text($lost)]);
            $loose[] = ['code' => 'unbalanced', 'amount' => $b->text($lost), 'text' => 'قيودُ نقدٍ لا يتساوى طرفاها، والفرقُ ' . $b->said($lost) . '.', 'open' => null];
        }
        $lines[] = self::line('closing', 'total', 'النقد في الدفتر آخرَ الفترة', ['amount' => $b->text($closing)], open: ['section' => 'kind:' . AccountKinds::CASH, 'to' => $to]);

        return ['figures' => ['opening' => $b->text($opening), 'net' => $b->text($net), 'closing' => $b->text($closing)] + array_map(fn ($v) => $b->text($v), $parts), 'gaps' => $loose, 'lines' => $lines] + $out;
    }

    /** قيودٌ مسّت حسابَ نقد @param list<int> $cash */
    public static function touching(OdooCompany $s, array $cash, ?string $from, string $to): Builder
    {
        return DB::table('odoo_ledger_lines as c')->where('c.odoo_company_id', $s->id)->where('c.state', 'posted')->whereNull('c.removed_at')
            ->whereIn('c.account_odoo_id', $cash)->when($from !== null, fn ($q) => $q->where('c.entry_day', '>=', $from))->where('c.entry_day', '<', Ledger::after($to))
            ->select('c.move_odoo_id as move')->distinct();
    }

    /** @param list<AccountBalance> $accounts @return array<string, AccountBalance> */
    private static function byKey(array $accounts): array
    {
        $out = [];
        foreach ($accounts as $a) $out[$a->key] = $a;

        return $out;
    }

    /** @param array<string, ?string> $amounts @param array<string, string>|null $open @return array<string, mixed> */
    private static function line(string $key, string $level, string $label, array $amounts = [], ?string $code = null, ?string $note = null, ?array $open = null): array
    {
        return ['key' => $key, 'level' => $level, 'label' => $label, 'code' => $code, 'note' => $note, 'amounts' => $amounts, 'open' => $open];
    }

    /** @param array<string, ?string> $amounts @param array<string, string>|null $open @return array<string, mixed> */
    private static function account(AccountBalance $a, array $amounts, ?array $open, ?string $note = null): array
    {
        return self::line('account:' . $a->key, 'account', $a->name, $amounts, $a->code, $note, $open === null || $a->source === '' ? null : ['account' => $a->key] + $open);   // بلا مصدر = حساباتٌ جُمعت لأن فيها محجوباً
    }

    /** @param array<array-key, AccountBalance> $loose @return array<string, mixed>|null */
    private static function unplaced(Books $b, array $loose, callable $amount, string $so): ?array
    {
        $sum = BigDecimal::zero();
        foreach ($loose as $a) $sum = $sum->plus($amount($a));
        $n = count($loose);
        if ($n === 0) return null;

        return ['code' => 'unplaced', 'amount' => $b->text($sum), 'open' => null,
            'text' => ($n === 1 ? 'حسابٌ واحدٌ بلا موضعٍ في القوائم' : "حساباتٌ بلا موضعٍ في القوائم، عددُها {$n}") . '، ومجموعُها ' . $b->said($sum) . ' (مدين − دائن)، ' . $so . '.'];
    }

    /**
     * قيدٌ نقل الأرباحَ إلى حقوق الملكيّة داخل الفترة يجعل إيرادَها ومصروفَها صفراً. لا يُستبعد (هو في الدفتر)، بل يُقال
     * ويُقال الربحُ قبله. ويُعرف بأنه يعكس: إيرادٌ مدينٌ أو مصروفٌ دائن مقابلَ حقوق الملكيّة. فمصروفٌ دفعه المالكُ ليس إقفالاً.
     *
     * @return array<string, mixed>|null
     */
    private static function closing(Books $b, DateRange $r, BigDecimal $net, string $when): ?array
    {
        $moved = BigDecimal::zero();
        $names = [];
        foreach ($b->ledger->sources as $s) {
            $equity = $b->ledger->idsOf($s, AccountKinds::in('equity'));
            $income = $b->ledger->idsOf($s, AccountKinds::in('income'));
            $spent = $b->ledger->idsOf($s, [...AccountKinds::in('cost_of_sales'), ...AccountKinds::in('operating_expenses')]);
            if ($equity === [] || [...$income, ...$spent] === []) continue;
            $one = Ledger::exactly('l.credit - l.debit');
            $in = fn (array $ids) => 'l.account_odoo_id in (' . (implode(',', $ids) ?: '0') . ')';   // أرقامٌ صحيحةٌ من الدليل
            foreach (Ledger::posted($s)->joinSub(self::touching($s, $equity, $r->from(), $r->to()), 't', 't.move', '=', 'l.move_odoo_id')->where('l.connection_id', $s->connection_id)   // يفتح فهرسَ القيد، فلا يُمسح الدفتر
                ->whereIn('l.account_odoo_id', [...$income, ...$spent])->groupBy('l.move_odoo_id')->orderBy('l.move_odoo_id')->selectRaw("max(l.move_name) as name, sum({$one}) as net, sum(case when {$in($income)} then {$one} end) as income, sum(case when {$in($spent)} then {$one} end) as spent")->get() as $x) {
                if (! Ledger::decimal($x->income)->isNegative() && ! Ledger::decimal($x->spent)->isPositive()) continue;
                $moved = $moved->plus(Ledger::decimal($x->net));
                $names[] = (string) ($x->name ?: '—');
            }
        }
        if ($names === []) return null;
        $n = count($names);

        return ['code' => 'closing_entry', 'amount' => $b->text($moved->negated()), 'open' => null,
            'text' => "في {$when} " . ($n === 1 ? 'قيدٌ نقل' : "قيودٌ عددُها {$n} نقلت") . ' الإيراداتِ والمصروفاتِ إلى حقوق الملكيّة: ' . implode('، ', array_slice($names, 0, 3)) . ($n > 3 ? ' وغيرُها' : '')
                . '. الربحُ قبل هذا الإقفال ' . $b->said($net->minus($moved)) . '.'];
    }

    /** @param iterable<AccountBalance> $accounts @return array<string, mixed>|null */
    private static function unbalanced(Books $b, iterable $accounts, bool $closing = false): ?array
    {
        $sum = BigDecimal::zero();
        foreach ($accounts as $a) $sum = $sum->plus($closing ? $a->closing() : $a->movement());
        if ($sum->isZero()) return null;

        return ['code' => 'unbalanced', 'amount' => $b->text($sum), 'open' => null,
            'text' => 'الدفاترُ غيرُ متوازنة: المدينُ ' . ($sum->isNegative() ? 'ينقص عن' : 'يزيد على') . ' الدائن بـ' . $b->said($sum->abs()) . '. إمّا قيدٌ وصل بعضُه، وإمّا قيدٌ غيرُ متوازنٍ في أودو.'];
    }
}
