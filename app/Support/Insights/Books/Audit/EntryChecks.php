<?php

namespace App\Support\Insights\Books\Audit;

use App\Support\Insights\Books\BooksWatch;
use App\Support\Metrics\Books\AccountKinds;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Ledger;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * فحوصُ القيود: توازنُها، وتسلسلُ أرقامها، وتواريخُها، ومسوّداتُها، وما سُوّي منها فوق مبلغه، وما كُتب منها بيدٍ على غير عادة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Audit/Checks/{EntriesBalance,DocumentNumbering,PostingDates,UnpostedDocuments,ReconciliationConsistency,UnusualEntries}.php
 */
final class EntryChecks
{
    public const DRAFT_DAYS = 7;

    /** تسلسلٌ أقصرُ من هذا لا يُسمّى تسلسلاً */
    private const SERIES = 3;

    /** وفجوةٌ أكبرُ من هذا ترقيمٌ بدأ من جديد */
    private const JUMP = 1000;

    private const ROUND = 1000;
    private const ENOUGH = 20;

    public static function balance(AuditScope $a): AuditAnswer
    {
        $n = 0;
        $rows = [];
        foreach ($a->b->sources as $s) {
            $n += $a->posted($s)->distinct()->count('l.move_odoo_id');
            foreach (BooksWatch::unequal($s, $a->from, $a->to)->orderByDesc('move')->limit(AuditAnswer::MOST)->get() as $x) {
                [$debit, $credit] = [Ledger::decimal($x->debit), Ledger::decimal($x->credit)];
                $rows[] = AuditScope::row('debits_differ', $s, 'entry', (int) $x->move, $x->name, $x->day, $debit->minus($credit)->abs(), $a->b->currency, [
                    AuditScope::money('مدينُ القيد', $debit, $a->b->currency), AuditScope::money('دائنُ القيد', $credit, $a->b->currency), AuditScope::fact('سطورُه عندنا', (int) $x->n)]);
            }
        }

        return AuditAnswer::of($n, $rows);
    }

    public static function postingDates(AuditScope $a): AuditAnswer
    {
        $n = 0;
        $rows = [];
        foreach ($a->b->sources as $s) {
            $n += (int) Ledger::posted($s)->exists();
            foreach (self::moves(Ledger::posted($s)->where('l.entry_day', '>=', Ledger::after($a->today)))->orderByDesc('move')->limit(AuditAnswer::MOST)->get() as $x) {
                $rows[] = AuditScope::row('after_today', $s, 'entry', (int) $x->move, $x->name, $x->day, Ledger::decimal($x->debit), $a->b->currency, [AuditScope::fact('تاريخُ القيد', $x->day, 'day')]);
            }
        }

        return AuditAnswer::of($n, $rows);
    }

    public static function drafts(AuditScope $a): AuditAnswer
    {
        $before = CarbonImmutable::parse($a->today, 'UTC')->subDays(self::DRAFT_DAYS)->toDateString();
        $n = 0;
        $rows = [];
        foreach ($a->b->sources as $s) {
            $draft = fn () => DB::table('odoo_ledger_lines as l')->where('l.odoo_company_id', $s->id)->where('l.state', 'draft')->whereNull('l.removed_at');
            $n += (int) (Ledger::posted($s)->exists() || $draft()->exists());
            foreach (self::moves($draft()->where('l.entry_day', '<', $before))->orderBy('day')->orderBy('move')->limit(AuditAnswer::MOST)->get() as $x) {
                $rows[] = AuditScope::row('still_draft', $s, 'entry', (int) $x->move, $x->name, $x->day, Ledger::decimal($x->debit), $a->b->currency, [
                    AuditScope::fact('تاريخُ المسوّدة', $x->day, 'day'), AuditScope::fact('صنفُها', self::type($x->type))]);
            }
        }

        return AuditAnswer::of($n, $rows);
    }

    /** ما طُرح منه أكثرُ من مبلغه: بقيّتُه بإشارةٍ تخالف إشارتَه */
    public static function overSettled(AuditScope $a): AuditAnswer
    {
        $n = 0;
        $rows = [];
        foreach ($a->b->sources as $s) {
            $accounts = $a->b->ledger->idsOf($s, [AccountKinds::RECEIVABLE, AccountKinds::PAYABLE]);
            $n += Ledger::posted($s)->whereIn('l.account_odoo_id', $accounts)->where('l.entry_day', '<', Ledger::after($a->to))->count();
            $bad = Aging::open($s, $accounts, $a->to)->where(fn ($q) => $q->where(fn ($w) => $w->where('r.amount', '>=', 0)->where('r.rest', '<', 0))->orWhere(fn ($w) => $w->where('r.amount', '<', 0)->where('r.rest', '>', 0)))
                ->join('odoo_ledger_lines as x', fn ($j) => $j->on('x.odoo_id', '=', 'r.line')->where('x.odoo_company_id', $s->id))
                ->orderByDesc('r.line')->limit(AuditAnswer::MOST)->get(['r.line', 'r.partner', 'r.entry', 'r.amount', 'r.rest', 'x.move_odoo_id as move', 'x.move_name as name']);
            foreach ($bad as $x) {
                [$amount, $rest] = [Ledger::decimal($x->amount), Ledger::decimal($x->rest)];
                if ($rest->abs()->isLessThan('0.0005')) continue;   // تقريبُ أودو
                $rows[] = AuditScope::row('settled_beyond', $s, 'entry', (int) $x->move, $x->name, $x->entry, $rest->abs(), $a->b->currency, [
                    AuditScope::money('مبلغُ السطر', $amount->abs(), $a->b->currency), AuditScope::money('ما سُوّي منه', $amount->minus($rest)->abs(), $a->b->currency)],
                    ['identity' => 'line:' . $x->line, 'partner' => $x->partner]);
            }
        }

        return AuditAnswer::of($n, $rows);
    }

    /**
     * أرقامُ كلِّ دفترِ يوميةٍ ولكلِّ بادئة. والرقمُ الغائبُ من المدّة يُبحث عنه في مستورد حساب أودو كلِّه، بأيِّ حالٍ وأيِّ سنة
     * وعند أيِّ فرع، قبل أن يُسمّى ناقصاً. وما قبل أوّل رقمٍ لا يُسأل عنه: لا يُعرف أبدأ التسلسلُ من واحد. ودفترُ يوميةٍ للشركة
     * الأمّ تتقاسم أرقامَه فروعُها: لا يُحكم على تتابعه من دفاتر واحدةٍ منها.
     */
    public static function numbering(AuditScope $a): AuditAnswer
    {
        $n = $jumps = $shared = 0;
        $rows = [];
        foreach ($a->b->sources as $s) {
            $named = fn (array $companies) => DB::table('odoo_ledger_lines as l')->whereIn('l.odoo_company_id', $companies)->whereNull('l.removed_at')->whereNotNull('l.journal_odoo_id')->whereNotNull('l.move_name');
            $all = $named([(string) $s->id])->where('l.entry_day', '>=', $a->from)->where('l.entry_day', '<', Ledger::after($a->to))->groupBy('l.journal_odoo_id', 'l.move_odoo_id')->orderBy('l.move_odoo_id')
                ->selectRaw('l.journal_odoo_id as journal, l.move_odoo_id as move, max(l.move_name) as name, min(l.entry_day) as day, max(l.state) as state');
            $by = [];
            foreach ($all->cursor() as $x) {
                if (preg_match('/^(.*?)(\d{1,12})$/u', trim((string) $x->name), $m) !== 1) continue;
                $n++;
                $by[$x->journal . '|' . $m[1]][(int) $m[2]][] = [(int) $x->move, trim((string) $x->name), substr((string) $x->day, 0, 10), (string) $x->state, strlen($m[2])];
            }
            [$journals, $together] = [AuditScope::journals($s), AuditScope::together($s)];
            foreach ($by as $key => $numbers) {
                [$journal, $prefix] = explode('|', (string) $key, 2);
                $about = [AuditScope::fact('دفترُ اليومية', $journals[(int) $journal][1] ?? "رقمُه {$journal}")];
                foreach ($numbers as $held) {
                    $posted = array_values(array_filter($held, fn (array $h) => $h[3] === 'posted'));
                    if (count($posted) < 2) continue;
                    [$move, $name, $day] = end($posted);
                    $rows[] = AuditScope::row('used_twice', $s, 'entry', $move, $name, $day, null, null, [...$about, AuditScope::fact('قيودٌ مرحَّلةٌ تحمله', count($posted))], ['identity' => "{$journal}|{$name}", 'state' => (string) count($posted)]);
                }
                if (count($numbers) < self::SERIES) continue;
                if (! ($journals[(int) $journal][2] ?? false)) {
                    $shared++;
                    continue;
                }
                ksort($numbers);
                $gaps = self::gaps($numbers, $prefix, $jumps, fn (array $names) => $named($together)->where('l.journal_odoo_id', (int) $journal)->whereIn('l.move_name', $names)->distinct()->orderBy('l.move_name')->pluck('l.move_name')->all());
                $missing = array_sum(array_column($gaps, 'n'));
                if (count($gaps) > 5 && $missing * 10 > count($numbers) + $missing) {
                    [$first, $last] = [reset($numbers)[0][1], end($numbers)[0][1]];
                    $rows[] = AuditScope::row('often_broken', $s, 'series', "{$journal}|{$prefix}|" . substr($a->from, 0, 4), $prefix === '' ? $first : $prefix, end($numbers)[0][2], null, null,
                        [...$about, AuditScope::fact('من', $first), AuditScope::fact('إلى', $last), AuditScope::fact('الناقصُ من الأرقام', $missing), AuditScope::fact('مواضعُ النقص', count($gaps))], ['state' => 'broken']);
                    continue;
                }
                foreach ($gaps as $g) {
                    [$move, $name, $day] = $g['after'];
                    $rows[] = AuditScope::row('numbers_missing', $s, 'entry', $move, $name, $day, null, null, [...$about, AuditScope::fact('أوّلُ رقمٍ ناقص', $g['from']), AuditScope::fact('آخرُه', $g['to']), AuditScope::fact('عددُها', $g['n'])],
                        ['identity' => "{$journal}|{$g['from']}|{$g['to']}", 'state' => (string) $g['n']]);
                }
            }
        }

        return AuditAnswer::of($n, $rows, [...AuditAnswer::note($jumps, 'قفز الترقيمُ أكثرَ من ' . self::JUMP . ' رقمٍ في {n} من المواضع: يُقرأ ترقيماً بدأ من جديد، لا أرقاماً ناقصة.'),
            ...AuditAnswer::note($shared, 'تسلسلاتٌ في دفاتر يوميةٍ ليست لهذه الشركة وحدَها في أودو، عددُها {n}: لا يُسأل عن فجواتها.')]);
    }

    /**
     * @param  array<int, list<array{0: int, 1: string, 2: string, 3: string, 4: int}>>  $numbers  الرقمُ ⇒ من يحمله، بترتيبه
     * @param  int  $jumps  يُزاد بقفزات الترقيم الكبيرة
     * @param  callable(list<string>): list<string>  $elsewhere  ما وُجد منها في المستورد كلِّه
     * @return list<array{from: string, to: string, n: int, after: array{0: int, 1: string, 2: string, 3: string, 4: int}}>
     */
    private static function gaps(array $numbers, string $prefix, int &$jumps, callable $elsewhere): array
    {
        $out = $ask = [];
        $before = null;
        foreach ($numbers as $no => $held) {
            $skipped = $before === null ? 0 : $no - $before - 1;
            if ($skipped > self::JUMP) $jumps++;
            elseif ($skipped > 0) $ask[] = [$before + 1, $no - 1, $held[0]];
            $before = $no;
        }
        $name = fn (int $no, int $width) => $prefix . str_pad((string) $no, $width, '0', STR_PAD_LEFT);
        $wanted = [];
        foreach ($ask as [$from, $to, $after]) for ($i = $from; $i <= $to; $i++) $wanted[] = $name($i, $after[4]);
        $there = [];
        foreach (array_chunk($wanted, 400) as $some) $there += array_flip($elsewhere($some));
        foreach ($ask as [$from, $to, $after]) {
            $n = 0;
            for ($i = $from; $i <= $to; $i++) $n += (int) ! isset($there[$name($i, $after[4])]);
            if ($n > 0) $out[] = ['from' => $name($from, $after[4]), 'to' => $name($to, $after[4]), 'n' => $n, 'after' => $after];
        }

        return $out;
    }

    /** قيدٌ يدويٌّ في دفتر الفواتير، وقيدٌ متنوّعٌ بالآلاف الصحيحة من أكبر عُشر سنته ولا مثيلَ لمبلغه. وأُدخل متأخّراً لا يُعرف: وقتُ الإدخال ليس في المستورد */
    public static function unusual(AuditScope $a): AuditAnswer
    {
        $n = 0;
        $rows = $notes = [];
        foreach ($a->b->sources as $s) {
            $journals = AuditScope::journals($s);
            $by = fn (array $types) => $a->posted($s)->where('l.move_type', 'entry')->whereIn('l.journal_odoo_id', array_keys(array_filter($journals, fn (array $j) => in_array($j[0], $types, true))));
            foreach (self::moves($by(['sale', 'purchase']))->orderByDesc('move')->limit(AuditAnswer::MOST)->get() as $x) {
                $rows[] = AuditScope::row('typed_by_hand', $s, 'entry', (int) $x->move, $x->name, $x->day, Ledger::decimal($x->debit), $a->b->currency);
            }
            $general = fn () => DB::query()->fromSub(self::moves($by(['general'])), 'g');
            $count = $general()->count();
            $n += $count + $by(['sale', 'purchase'])->distinct()->count('l.move_odoo_id');
            if ($count < self::ENOUGH) {
                if ($count > 0) $notes[] = "القيودُ المتنوّعةُ {$count}، وأقلُّ ما يُقاس به كبيرُها " . self::ENOUGH . '.';
                continue;
            }
            $large = $general()->orderByDesc('g.debit')->orderBy('g.move')->offset(intdiv($count, 10))->limit(1)->value('g.debit');
            $same = $general()->where('g.debit', '>=', $large)->groupBy('g.debit')->havingRaw('count(*) = 1')->pluck('g.debit')->map(fn ($v) => (string) Ledger::decimal($v)->strippedOfTrailingZeros())->flip()->all();
            foreach ($general()->where('g.debit', '>=', $large)->orderByDesc('g.debit')->orderByDesc('g.move')->limit(AuditAnswer::MOST)->get() as $x) {
                $v = Ledger::decimal($x->debit)->strippedOfTrailingZeros();
                if (! $v->isPositive() || ! $v->remainder(BigDecimal::of(self::ROUND))->isZero() || ! isset($same[(string) $v])) continue;
                $rows[] = AuditScope::row('large_and_round', $s, 'entry', (int) $x->move, $x->name, $x->day, $v, $a->b->currency, [AuditScope::fact('قيودٌ متنوّعةٌ قورن بها', $count)]);
            }
        }

        return AuditAnswer::of($n, $rows, $notes);
    }

    /** قيدٌ واحدٌ لكلِّ صفّ: (move, name, type, day, debit) */
    private static function moves(Builder $lines): Builder
    {
        return $lines->groupBy('l.move_odoo_id')->selectRaw('l.move_odoo_id as move, max(l.move_name) as name, max(l.move_type) as type, min(l.entry_day) as day, sum(' . Ledger::exactly('l.debit') . ') as debit');
    }

    public static function type(?string $t): string
    {
        return ['entry' => 'قيد', 'out_invoice' => 'فاتورةُ بيع', 'out_refund' => 'مرتجعُ بيع', 'out_receipt' => 'إيصالُ بيع', 'in_invoice' => 'فاتورةُ مورّد', 'in_refund' => 'مرتجعُ شراء', 'in_receipt' => 'إيصالُ شراء'][$t ?? ''] ?? 'قيد';
    }
}
