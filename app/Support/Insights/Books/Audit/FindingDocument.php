<?php

namespace App\Support\Insights\Books\Audit;

use App\Models\Mirror\OdooCompany;
use App\Support\Insights\Books\BooksScreen;
use App\Support\Metrics\Books\AccountKinds;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Tax\RecordedTax;
use Illuminate\Support\Facades\DB;

/** المستندُ خلف الملاحظة كما هو في المستورد: رأسُه وبنودُه وسطورُ قيده. وسطرُ النقد لا يصل من حُجب عنه رصيدُ البنوك */
final class FindingDocument
{
    private const LINES = 60;

    private const STATE = ['posted' => 'مرحَّل', 'draft' => 'مسوّدة', 'cancel' => 'ملغى', 'in_process' => 'قيد التنفيذ', 'paid' => 'مدفوعة'];

    /** @return array{name: ?string, head: list<array<string, mixed>>, items: list<array<string, mixed>>, entry: list<array<string, mixed>>, notes: list<string>, url: ?string, link: ?string, withheld: bool} withheld: في القيد سطرٌ حُجب عن هذا القارئ */
    public static function of(Books $b, object $f): array
    {
        $out = ['name' => null, 'head' => [], 'items' => [], 'entry' => [], 'notes' => [], 'url' => null, 'link' => null, 'withheld' => false];
        $s = $b->sources->firstWhere('id', $f->odoo_company_id);
        if ($s === null) return $out;
        $open = $f->open === null ? null : array_map('strval', (array) json_decode((string) $f->open, true));

        return match ($f->kind) {
            'entry' => self::entry($b, $s, (int) $f->record) + $out,
            'document' => self::invoice($b, $s, (int) $f->record) + $out,
            'payment' => self::payment($b, $s, (int) $f->record) + $out,
            'order' => self::order($b, $s, (int) $f->record) + $out,
            'company' => ['url' => route('companybooks.aging', ['company' => $b->companyId, 'side' => 'receivable'], false), 'link' => 'أعمارُ ما لنا'] + $out,
            default => ['url' => BooksScreen::linesUrl($b->companyId, $open), 'link' => $open === null ? null : 'سطورُ الدفتر خلف هذا الرقم'] + $out,
        };
    }

    /** @return array<string, mixed> */
    private static function entry(Books $b, OdooCompany $s, int $move): array
    {
        $rows = DB::table('odoo_ledger_lines')->where('odoo_company_id', $s->id)->where('move_odoo_id', $move)->whereNull('removed_at')->orderBy('odoo_id')->limit(self::LINES + 1)->get();
        if ($rows->isEmpty()) return ['notes' => ['لم يعد هذا القيدُ في المستورد: حُذف في أودو.']];
        $one = $rows->first();
        $kind = fn (object $r) => $b->ledger->account((string) $s->id, $r->account_odoo_id === null ? null : (int) $r->account_odoo_id)['kind'];
        $may = fn (object $r) => $b->people || in_array($kind($r), Aging::SIDES, true);
        $names = $b->names ? Aging::partners($b, $rows->filter($may)->map(fn ($r) => [(string) $s->id, $r->partner_odoo_id])->values()->all()) : [];
        $notes = $lines = [];
        $withheld = false;
        // الضريبةُ محجوبة: سطرٌ واحدٌ يُنقص من قيدٍ متوازنٍ يُستخرج بالطرح، فيُحجب القيدُ كلُّه. وما لم يُقرأ اسمُ ضريبته بعدُ لا يُعرف فيُحجب
        $taxed = ! $b->taxes && ($one->move_type !== 'entry' && ! RecordedTax::read($b)
            || hub_has_col('odoo_ledger_lines', 'tax_odoo_id') && DB::table('odoo_ledger_lines')->where('odoo_company_id', $s->id)->where('move_odoo_id', $move)->whereNull('removed_at')->whereNotNull('tax_odoo_id')->exists());
        if ($taxed) $notes[] = 'في القيد ضريبة، وهي محجوبةٌ عن حسابك، فلا تُعرض سطورُه.';
        foreach ($rows->take(self::LINES) as $r) {
            if (! $b->cash && $kind($r) === AccountKinds::CASH) {
                $withheld = true;
                continue;
            }
            if ($taxed) continue;
            $a = $b->ledger->account((string) $s->id, $r->account_odoo_id === null ? null : (int) $r->account_odoo_id);
            $lines[] = ['account' => trim(($a['code'] ?? '') . ' ' . $a['name']), 'party' => $may($r) ? $names["{$s->id}:{$r->partner_odoo_id}"] ?? null : null, 'debit' => AuditScope::plain($r->debit), 'credit' => AuditScope::plain($r->credit), 'currency' => (string) $r->currency_code];
        }
        if ($withheld) $notes[] = 'في القيد سطرٌ على حساب نقد، وهو محجوبٌ عن حسابك.';
        if ($rows->count() > self::LINES) $notes[] = 'المعروضُ أوّلُ ' . self::LINES . ' سطراً، وبقيّتُه في أودو.';
        $journal = AuditScope::journals($s)[(int) $one->journal_odoo_id] ?? null;

        return ['name' => (string) ($one->move_name ?: '—'), 'entry' => $lines, 'notes' => $notes, 'withheld' => $withheld, 'head' => [AuditScope::fact('صنفُه', EntryChecks::type($one->move_type)), AuditScope::fact('حالُه', self::STATE[$one->state] ?? $one->state),
            AuditScope::fact('تاريخُه', $one->entry_day, 'day'), ...($journal === null ? [] : [AuditScope::fact('دفترُ اليومية', $journal[1])])]];
    }

    /** @return array<string, mixed> */
    private static function invoice(Books $b, OdooCompany $s, int $move): array
    {
        $i = DB::table('odoo_invoices')->where('odoo_company_id', $s->id)->where('odoo_id', $move)->orderBy('id')->first();
        if ($i === null || $i->removed_at !== null) return ['notes' => ['لم تعد هذه الفاتورةُ في المستورد: حُذفت في أودو.']];
        $lines = DB::table('odoo_invoice_lines as x')->leftJoin('odoo_products as p', fn ($j) => $j->on('p.odoo_id', '=', 'x.product_odoo_id')->on('p.connection_id', '=', 'x.connection_id'))
            ->where('x.odoo_company_id', $s->id)->where('x.invoice_id', $i->id)->whereNull('x.removed_at')->orderBy('x.odoo_id')->limit(self::LINES)->get(['x.name', 'p.name as product', 'x.quantity', 'x.price_subtotal']);
        $money = fn (string $label, $v) => AuditScope::money($label, (string) $v, $i->currency_code);

        return ['name' => (string) ($i->name ?: '—'), 'head' => [AuditScope::fact('صنفُها', EntryChecks::type($i->move_type)), AuditScope::fact('تاريخُ الفاتورة', $i->invoice_day, 'day'), AuditScope::fact('تستحقّ', $i->due_day, 'day'),
            AuditScope::fact('حالُ السداد في أودو', DocumentChecks::PAYMENT[$i->payment_state] ?? $i->payment_state), $money('ما قبل الضريبة', $i->amount_untaxed), 
            // والإجماليُّ والمتبقّي يُطرح منهما ما قبلها فتُعرف
            ...($b->taxes ? [$money(DocumentChecks::TAX, $i->amount_tax), $money(DocumentChecks::TOTAL, $i->amount_total), $money(DocumentChecks::REST, $i->amount_residual)] : [])],
            'items' => $lines->map(fn ($l) => ['name' => (string) ($l->product ?: ($l->name ?: '—')), 'quantity' => AuditScope::plain($l->quantity), 'amount' => AuditScope::plain($l->price_subtotal), 'currency' => (string) $i->currency_code])->all(),
            'entry' => ($e = self::entry($b, $s, $move))['entry'] ?? [], 'notes' => $b->taxes ? [] : ($e['notes'] ?? []), 'withheld' => $e['withheld'] ?? false];
    }

    /** أمرُ البيع ببنوده وتكلفةِ وحدة كلٍّ منها يومَ البيع. ولا يصل إلا من يرى التكلفة (`BooksFindings::kept`) @return array<string, mixed> */
    private static function order(Books $b, OdooCompany $s, int $id): array
    {
        $o = DB::table('odoo_sales_orders')->where('odoo_company_id', $s->id)->where('odoo_id', $id)->orderBy('id')->first();
        if ($o === null || $o->removed_at !== null) return ['notes' => ['لم يعد هذا الأمرُ في المستورد: حُذف في أودو.']];
        if (! $b->costs) return ['notes' => ['التكلفةُ محجوبةٌ عن حسابك.'], 'withheld' => true];
        $lines = DB::table('odoo_sales_order_lines as x')->leftJoin('odoo_products as p', fn ($j) => $j->on('p.odoo_id', '=', 'x.product_odoo_id')->on('p.connection_id', '=', 'x.connection_id'))
            ->where('x.odoo_company_id', $s->id)->where('x.order_id', $o->id)->whereNull('x.removed_at')->where(fn ($w) => $w->whereNull('x.display_type')->orWhereIn('x.display_type', ['', 'product']))
            ->orderBy('x.odoo_id')->limit(self::LINES + 1)->get(['x.name', 'p.name as product', 'x.quantity', 'x.price_subtotal', 'x.unit_cost']);
        $cost = fn (object $l) => $l->unit_cost === null || AuditScope::plain($l->unit_cost) === '0' ? null : AuditScope::plain($l->unit_cost);

        return ['name' => (string) ($o->name ?: '—'), 'head' => [AuditScope::fact('صنفُه', 'أمرُ بيع'), AuditScope::fact('تاريخُه', $o->order_day, 'day')],
            'items' => $lines->take(self::LINES)->map(fn ($l) => ['name' => (string) ($l->product ?: ($l->name ?: '—')), 'quantity' => AuditScope::plain($l->quantity), 'amount' => AuditScope::plain($l->price_subtotal), 'currency' => (string) $o->currency_code, 'unit_cost' => $cost($l)])->all(),
            'notes' => $lines->count() > self::LINES ? ['المعروضُ أوّلُ ' . self::LINES . ' بنداً، وبقيّتُها في أودو.'] : []];
    }

    /** @return array<string, mixed> */
    private static function payment(Books $b, OdooCompany $s, int $id): array
    {
        $p = DB::table('odoo_payments')->where('odoo_company_id', $s->id)->where('odoo_id', $id)->orderBy('id')->first();
        if ($p === null || $p->removed_at !== null) return ['notes' => ['لم تعد هذه الدفعةُ في المستورد: حُذفت في أودو.']];
        $journal = AuditScope::journals($s)[(int) $p->journal_odoo_id] ?? null;
        $e = $p->move_odoo_id === null ? [] : self::entry($b, $s, (int) $p->move_odoo_id);

        return ['name' => (string) ($p->name ?: '—'), 'head' => [AuditScope::fact('الاتجاه', $p->direction === 'inbound' ? 'واردة' : 'صادرة'), AuditScope::fact('حالُها', self::STATE[$p->state] ?? $p->state), AuditScope::fact('يومُ الدفع', $p->paid_day, 'day'),
            ...($journal === null ? [] : [AuditScope::fact('دفترُ اليومية', $journal[1])]), AuditScope::money('المبلغ', (string) $p->amount, $p->currency_code)], 'entry' => $e['entry'] ?? [], 'notes' => $e['notes'] ?? [], 'withheld' => $e['withheld'] ?? false];
    }
}
