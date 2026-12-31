<?php

namespace App\Support\Insights\Books\Audit;

use App\Models\Mirror\OdooCompany;
use App\Support\Metrics\Books\AccountKinds;
use App\Support\Metrics\Books\Ledger;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\SalesQuestion;
use App\Support\Money\CurrencyCode;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * فحوصُ فواتير العملاء ومرتجعاتهم: أيُّ رقمين مسجَّلين فيها كان يجب أن يتّفقا ولم يتّفقا. وفواتيرُ المورّدين لا تُستورد
 * مستنداتٍ، بل سطورُ دفترها وحدها: فلا يُسأل عنها هنا، ويُقال ذلك.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Audit/Checks/{DocumentTotalsAgreement,PaymentStatusAgreement,CreditNoteOrigins,ExchangeRatesPresent,PeriodCutoff,LedgerRevenueAgreement}.php
 */
final class DocumentChecks
{
    private const TOLERANCE = '0.0005';

    /** ما بعد الدفع في أودو، ولا متبقّيَ معه */
    private const SETTLED = ['paid', 'in_payment', 'reversed'];

    public const TAX = 'الضريبة';
    public const TOTAL = 'الإجماليّ';
    public const REST = 'المتبقّي';
    /** مبالغُ المستند التي لا تُعرف منها الضريبة. وما عداها يُحجب بحجب حقلها: يُطرح منه ما قبلها فتُعرف */
    private const UNTAXED = ['ما قبل الضريبة', 'مجموعُ البنود'];
    private const UNTAXED_AMOUNT = ['parts_differ', 'lines_differ', 'two_months'];

    /** مبلغُ الملاحظة لمن حُجبت عنه الضريبة */
    public static function amountTells(object $f): bool
    {
        return $f->kind === 'document' && ! in_array($f->found_as, self::UNTAXED_AMOUNT, true);
    }

    /** @param array<string, mixed> $fact */
    public static function factTells(object $f, array $fact): bool
    {
        return in_array($fact['label'] ?? null, [self::TAX, self::TOTAL, self::REST], true) || ($f->kind === 'document' && ($fact['type'] ?? null) === 'money' && ! in_array($fact['label'] ?? null, self::UNTAXED, true));
    }

    public static function totals(AuditScope $a): AuditAnswer
    {
        $n = $bare = 0;
        $rows = [];
        $all = Ledger::exactly('i.amount_total');
        $parts = Ledger::exactly('i.amount_untaxed') . ' + ' . Ledger::exactly('i.amount_tax');
        foreach ($a->b->sources as $s) {
            $n += $a->documents($s)->count();
            foreach ($a->documents($s)->whereRaw("abs({$all} - ({$parts})) >= " . Ledger::exactly(self::TOLERANCE))->orderByDesc('i.odoo_id')->limit(AuditAnswer::MOST)->get(['i.*']) as $i) {
                $rows[] = self::document('parts_differ', $s, $i, BigDecimal::of($i->amount_total)->minus($i->amount_untaxed)->minus($i->amount_tax)->abs(), [
                    AuditScope::money('ما قبل الضريبة', $i->amount_untaxed, $i->currency_code), AuditScope::money(self::TAX, $i->amount_tax, $i->currency_code), AuditScope::money(self::TOTAL, $i->amount_total, $i->currency_code)]);
            }
            // مبلغُ كلِّ بندٍ مقرَّبٌ لمنازل عملته: يُسمح بأصغر وحدةٍ لكلِّ بند
            $lines = DB::table('odoo_invoice_lines as x')->where('x.odoo_company_id', $s->id)->whereNull('x.removed_at')->groupBy('x.invoice_id')->selectRaw('x.invoice_id as invoice, count(*) as n, sum(' . Ledger::exactly('x.price_subtotal') . ') as total');
            foreach ($a->documents($s)->leftJoinSub($lines, 'b', 'b.invoice', '=', 'i.id')->where(fn ($q) => $q->whereNull('b.n')->orWhereRaw('b.total <> ' . Ledger::exactly('i.amount_untaxed')))
                ->orderByDesc('i.odoo_id')->limit(AuditAnswer::MOST)->get(['i.*', 'b.n', 'b.total']) as $i) {
                if ($i->n === null) {
                    $bare += (int) ! BigDecimal::of($i->amount_untaxed)->isZero();
                    continue;
                }
                $total = Ledger::decimal($i->total);
                $off = $total->minus($i->amount_untaxed)->abs();
                if ($off->isLessThanOrEqualTo(self::unit($i->currency_code)->multipliedBy((int) $i->n))) continue;
                $rows[] = self::document('lines_differ', $s, $i, $off, [AuditScope::money('مجموعُ البنود', $total, $i->currency_code), AuditScope::money('ما قبل الضريبة', $i->amount_untaxed, $i->currency_code), AuditScope::fact('البنود', (int) $i->n)]);
            }
        }

        return AuditAnswer::of($n, $rows, AuditAnswer::note($bare, 'فواتيرُ بلا بنودٍ مستوردة، عددُها {n}: لا تُجمع بنودُها.'));
    }

    public static function paymentStatus(AuditScope $a): AuditAnswer
    {
        $n = $unsaid = 0;
        $rows = [];
        foreach ($a->b->sources as $s) {
            $n += $a->documents($s)->whereNotNull('i.payment_state')->count();
            $unsaid += $a->documents($s)->whereNull('i.payment_state')->count();
            $rest = 'abs(i.amount_residual)';
            foreach ($a->documents($s)->where(fn ($q) => $q->where(fn ($w) => $w->whereIn('i.payment_state', self::SETTLED)->whereRaw("{$rest} >= " . self::TOLERANCE))
                ->orWhere(fn ($w) => $w->whereIn('i.payment_state', ['not_paid', 'partial'])->whereRaw("{$rest} < " . self::TOLERANCE)->where('i.amount_total', '<>', 0)))
                ->orderByDesc('i.odoo_id')->limit(AuditAnswer::MOST)->get(['i.*']) as $i) {
                $paid = in_array($i->payment_state, self::SETTLED, true);
                $rows[] = self::document($paid ? 'paid_with_balance' : 'open_without_balance', $s, $i, $paid ? BigDecimal::of($i->amount_residual)->abs() : $i->amount_total, [
                    AuditScope::fact('حالُ السداد في أودو', self::PAYMENT[$i->payment_state] ?? $i->payment_state), AuditScope::money(self::REST, $i->amount_residual, $i->currency_code), AuditScope::money(self::TOTAL, $i->amount_total, $i->currency_code)],
                    ['state' => $i->payment_state . '|' . BigDecimal::of($i->amount_residual)->strippedOfTrailingZeros()]);
            }
        }

        return AuditAnswer::of($n, $rows, AuditAnswer::note($unsaid, 'فواتيرُ لم يصل حالُ سدادها من أودو، عددُها {n}.'));
    }

    public const PAYMENT = ['paid' => 'مدفوعة', 'in_payment' => 'قيد التحصيل', 'reversed' => 'معكوسة', 'not_paid' => 'غير مدفوعة', 'partial' => 'مدفوعة جزئيّاً'];

    public static function creditNotes(AuditScope $a): AuditAnswer
    {
        $n = $before = 0;
        $rows = [];
        foreach ($a->b->sources as $s) {
            $n += $a->documents($s)->where('i.move_type', 'out_refund')->count();
            $party = fn (string $t) => "coalesce({$t}.commercial_odoo_id, {$t}.odoo_id)";
            $all = $a->documents($s)->where('i.move_type', 'out_refund')
                ->leftJoin('odoo_invoices as o', fn ($j) => $j->on('o.odoo_id', '=', 'i.reversed_odoo_id')->where('o.connection_id', $s->connection_id)->where('o.odoo_company_id', $s->id))
                ->leftJoin('odoo_partners as p', fn ($j) => $j->on('p.odoo_id', '=', 'i.partner_odoo_id')->where('p.connection_id', $s->connection_id))
                ->leftJoin('odoo_partners as q', fn ($j) => $j->on('q.odoo_id', '=', 'o.partner_odoo_id')->where('q.connection_id', $s->connection_id))
                ->where(fn ($q) => $q->whereNull('o.id')->orWhereNotNull('o.removed_at')->orWhereRaw($party('p') . ' <> ' . $party('q')))
                ->orderByDesc('i.odoo_id')->limit(AuditAnswer::MOST)->get(['i.*', 'o.id as original', 'o.name as original_name', 'o.invoice_day as original_day', 'o.removed_at as gone']);
            foreach ($all as $i) {
                if ($i->reversed_odoo_id !== null && $i->original === null) {
                    $before++;   // أقدمُ من أوّل مستوردٍ عندنا، أو لا يصل: لا يُعرف
                    continue;
                }
                $what = $i->reversed_odoo_id === null ? 'no_original' : ($i->gone !== null ? 'original_removed' : 'other_party');
                $rows[] = self::document($what, $s, $i, $i->amount_total, $what === 'no_original' ? [] : [AuditScope::fact('الفاتورةُ الأصل', $i->original_name), AuditScope::fact('تاريخُها', $i->original_day, 'day')]);
            }
            // ما رُدّ على فاتورةٍ يُجمع كلُّه مهما كان تاريخُه، ويُذكر عند آخر مرتجعٍ منه
            $given = DB::table('odoo_invoices as r')->where('r.odoo_company_id', $s->id)->where('r.state', 'posted')->whereNull('r.removed_at')->where('r.move_type', 'out_refund')->whereNotNull('r.reversed_odoo_id')
                ->groupBy('r.reversed_odoo_id', 'r.currency_code')->selectRaw('r.reversed_odoo_id as original, r.currency_code as currency, count(*) as n, max(r.odoo_id) as last, sum(' . Ledger::exactly('r.amount_total') . ') as total');
            foreach ($a->documents($s)->joinSub($given, 'g', 'g.last', '=', 'i.odoo_id')->join('odoo_invoices as o', fn ($j) => $j->on('o.odoo_id', '=', 'g.original')->on('o.currency_code', '=', 'g.currency')->where('o.odoo_company_id', $s->id)->whereNull('o.removed_at'))
                ->whereRaw('g.total - ' . Ledger::exactly('o.amount_total') . ' >= ' . Ledger::exactly(self::TOLERANCE))->orderByDesc('i.odoo_id')->limit(AuditAnswer::MOST)->get(['i.*', 'o.name as original_name', 'o.odoo_id as original', 'o.amount_total as original_total', 'g.total', 'g.n']) as $i) {
                $total = Ledger::decimal($i->total);
                $rows[] = self::document('beyond_original', $s, $i, $total->minus($i->original_total), [AuditScope::fact('الفاتورةُ الأصل', $i->original_name), AuditScope::money('إجماليُّها', $i->original_total, $i->currency_code),
                    AuditScope::money('ما رُدّ عليها', $total, $i->currency_code), AuditScope::fact('بعددٍ من المرتجعات', (int) $i->n)], ['identity' => 'over:' . $i->original]);
            }
        }

        return AuditAnswer::of($n, $rows, AuditAnswer::note($before, 'مرتجعاتٌ أصلُها ليس في المستورد، عددُها {n}: لا يُعرف أأُصيب بها أصلُها.'));
    }

    public static function exchangeRates(AuditScope $a): AuditAnswer
    {
        $n = 0;
        $rows = [];
        foreach ($a->b->sources as $s) {
            $own = strtoupper((string) $s->currency_code);
            $foreign = $a->documents($s)->where('i.currency_code', '<>', $own);
            $lines = $a->posted($s)->whereNotNull('l.document_currency')->whereColumn('l.document_currency', '<>', 'l.currency_code');
            $n += (clone $foreign)->count() + (clone $lines)->distinct()->count('l.move_odoo_id');
            $seen = [];
            foreach ($foreign->where(fn ($q) => $q->whereNull('i.rate_to_company')->orWhere('i.rate_to_company', '<=', 0))->where('i.amount_total', '<>', 0)->orderByDesc('i.odoo_id')->limit(AuditAnswer::MOST)->get(['i.*']) as $i) {
                $seen[(int) $i->odoo_id] = true;
                $rows[] = self::document('document_without_rate', $s, $i, $i->amount_total, [AuditScope::fact('عملةُ الدفاتر', CurrencyCode::label($own))]);
            }
            // قيدٌ كلُّه بلا قيمةٍ في الدفاتر وفيه مبلغٌ بعملته: السعرُ كان صفراً أو غاب
            foreach ($lines->groupBy('l.move_odoo_id', 'l.document_currency')->havingRaw('sum(l.debit + l.credit) = 0 and max(abs(l.document_amount)) > 0')->orderByDesc('move')->limit(AuditAnswer::MOST)
                ->selectRaw('l.move_odoo_id as move, max(l.move_name) as name, min(l.entry_day) as day, l.document_currency as currency, max(abs(l.document_amount)) as amount')->get() as $x) {
                if (isset($seen[(int) $x->move])) continue;
                $rows[] = AuditScope::row('line_without_value', $s, 'entry', (int) $x->move, $x->name, $x->day, (string) $x->amount, $x->currency, [AuditScope::fact('عملةُ الدفاتر', CurrencyCode::label($own))], ['identity' => $x->move . '|' . $x->currency]);
            }
        }

        return AuditAnswer::of($n, $rows);
    }

    public static function cutoff(AuditScope $a): AuditAnswer
    {
        $n = $lost = 0;
        $rows = [];
        foreach ($a->b->sources as $s) {
            $n += $a->documents($s)->count();
            $entries = DB::table('odoo_ledger_lines as l')->where('l.odoo_company_id', $s->id)->where('l.state', 'posted')->whereNull('l.removed_at')->whereIn('l.move_type', ['out_invoice', 'out_refund', 'out_receipt'])
                ->groupBy('l.move_odoo_id')->selectRaw('l.move_odoo_id as move, min(l.entry_day) as day');
            $month = fn (string $c) => "substr(cast({$c} as char(10)), 1, 7)";
            foreach ($a->documents($s)->leftJoinSub($entries, 'e', 'e.move', '=', 'i.odoo_id')->where(fn ($q) => $q->whereNull('e.day')->orWhereRaw($month('e.day') . ' <> ' . $month('i.invoice_day')))
                ->orderByDesc('i.odoo_id')->limit(AuditAnswer::MOST)->get(['i.*', 'e.day as entered']) as $i) {
                if ($i->entered === null) {
                    $lost += (int) ! BigDecimal::of($i->amount_total)->isZero();
                    continue;
                }
                $rows[] = self::document('two_months', $s, $i, $i->amount_untaxed, [AuditScope::fact('تاريخُ الفاتورة', $i->invoice_day, 'day'), AuditScope::fact('تاريخُ القيد', $i->entered, 'day')], ['state' => substr((string) $i->invoice_day, 0, 7) . '|' . substr((string) $i->entered, 0, 7)]);
            }
        }

        return AuditAnswer::of($n, $rows, AuditAnswer::note($lost, 'فواتيرُ مرحّلةٌ لم يصل قيدُها، عددُها {n}: تكشفها المطابقةُ مع أودو.'));
    }

    /** لكلِّ شهرٍ اكتمل: حساباتُ إيراد النشاط في مقابل رقم «مبيعات الشركة» نفسِه. وشهرٌ فيه عملةٌ أجنبيّةٌ لا يُحكم عليه: تحويلُ Hub وتحويلُ أودو بسعرين */
    public static function revenue(AuditScope $a): AuditAnswer
    {
        $n = $foreign = 0;
        $rows = $untold = [];
        $b = $a->b;
        for ($m = CarbonImmutable::parse($a->from, 'UTC')->startOfMonth(); ($end = $m->endOfMonth()->toDateString()) <= $a->to; $m = $m->addMonth()) {
            $from = $m->toDateString();
            $books = $elsewhere = BigDecimal::zero();
            foreach ($b->ledger->accounts($from, $end, true) as $x) if ($x->kind === 'income') $books = $books->minus($x->movement());
            $sales = SalesMetrics::compareForCompany($b->companyId, new SalesQuestion(MetricRegistry::INVOICED, $b->companyId, $from, $end));
            if ($sales->current === null || $sales->currency !== $b->currency) {
                $untold[$sales->current === null ? rtrim((string) $sales->reason, '. ') : 'عملةُ المبيعات غيرُ عملة الدفاتر'] = true;
                continue;
            }
            if (self::foreign($a, $from, $end)) {
                $foreign++;
                continue;
            }
            $n++;
            $off = $books->minus($sales->current);
            if ($off->abs()->isLessThan(self::unit($b->currency))) continue;
            foreach ($b->sources as $s) {
                $elsewhere = $elsewhere->plus(Ledger::decimal(Ledger::posted($s)->where('l.entry_day', '>=', $from)->where('l.entry_day', '<', Ledger::after($end))->whereIn('l.account_odoo_id', $b->ledger->idsOf($s, ['income']))->where('l.move_type', 'entry')
                    ->selectRaw('sum(' . Ledger::exactly('l.credit - l.debit') . ') as v')->value('v')));
            }
            /** @var OdooCompany $first */
            $first = $b->sources->first();
            $rows[] = AuditScope::row('month_differs', $first, 'month', substr($from, 0, 7), substr($from, 0, 7), $end, $off->abs(), $b->currency, [
                AuditScope::money('إيرادُ الدفاتر', $books, $b->currency), AuditScope::money('المفوترُ قبل الضريبة', $sales->current, $b->currency), AuditScope::money('منه بقيودٍ بلا فاتورة', $elsewhere, $b->currency)],
                ['open' => ['section' => 'kind:income', 'from' => $from, 'to' => $end]]);
        }

        return AuditAnswer::of($n, $rows, [...AuditAnswer::note($foreign, 'شهورٌ فيها فواتيرُ بعملةٍ أجنبيّة، عددُها {n}: يحوّلها Hub بسعره وأودو بسعره، فلا يُحكم بالفرق.'), ...array_map(fn (string $why) => "شهورٌ لم يُعرف المفوترُ فيها: {$why}.", array_keys($untold))]);
    }

    private static function foreign(AuditScope $a, string $from, string $end): bool
    {
        foreach ($a->b->sources as $s) {
            if (DB::table('odoo_invoices as i')->where('i.odoo_company_id', $s->id)->where('i.state', 'posted')->whereNull('i.removed_at')->where('i.invoice_day', '>=', $from)->where('i.invoice_day', '<', Ledger::after($end))->where('i.currency_code', '<>', strtoupper((string) $s->currency_code))->exists()) return true;
        }

        return false;
    }

    /** أصغرُ وحدةٍ في العملة: 0.001 للدينار */
    private static function unit(string $currency): BigDecimal
    {
        $iso = CurrencyCode::iso($currency);

        return BigDecimal::ofUnscaledValue(1, $iso === null ? 2 : CurrencyCode::decimals($iso));
    }

    /**
     * @param  list<array<string, mixed>>  $facts
     * @param  array<string, mixed>  $x
     * @return array<string, mixed>
     */
    private static function document(string $what, OdooCompany $s, object $i, BigDecimal|string $amount, array $facts, array $x = []): array
    {
        return AuditScope::row($what, $s, 'document', (int) $i->odoo_id, $i->name, $i->invoice_day, $amount, $i->currency_code, $facts, $x + ['partner' => $i->partner_odoo_id]);
    }
}
