<?php

namespace App\Support\Insights\Books\Audit;

use App\Models\Mirror\OdooCompany;
use App\Support\Metrics\Books\AccountKinds;
use App\Support\Metrics\Books\Ledger;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * فحوصُ الدفعات: ما لم يُطابَق بشيء، وما قد يكون كُتب مرّتين (ومعه الفواتير).
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Audit/Checks/{UnmatchedPayments,PossibleDuplicates}.php
 */
final class PaymentChecks
{
    public const WAIT_DAYS = 7;
    public const APART_DAYS = 3;

    /** مبلغٌ يتكرّر للطرف أكثرَ من هذا في السنة عادةٌ لا دليل */
    public const HABIT = 5;

    private const MADE = ['posted', 'in_process', 'paid'];

    /** دفعاتٌ تمّت في المدّة ولا يقول أودو إنها تحويلٌ بين حسابات الشركة */
    private static function made(AuditScope $a, OdooCompany $s): Builder
    {
        return DB::table('odoo_payments as p')->where('p.odoo_company_id', $s->id)->whereIn('p.state', self::MADE)->whereNull('p.removed_at')->where('p.paid_day', '>=', $a->from)->where('p.paid_day', '<', Ledger::after($a->to))
            ->where(fn ($q) => $q->whereNull('p.internal_transfer')->orWhere('p.internal_transfer', false));
    }

    public static function unmatched(AuditScope $a): AuditAnswer
    {
        $n = $bare = $unsure = 0;
        $rows = [];
        $until = min($a->to, CarbonImmutable::parse($a->today, 'UTC')->subDays(self::WAIT_DAYS + 1)->toDateString());
        foreach ($a->b->sources as $s) {
            $due = fn () => self::made($a, $s)->where('p.paid_day', '<', Ledger::after($until));
            $n += $due()->count();
            $sides = $a->b->ledger->idsOf($s, [AccountKinds::RECEIVABLE, AccountKinds::PAYABLE]);
            // سطرُ الذمّة من قيد الدفعة: ما سُوّي منه يُجمع من طرفَيه
            $matched = fn (string $end) => DB::table('odoo_reconciles')->where('odoo_company_id', $s->id)->whereNull('removed_at')->groupBy($end)->selectRaw("{$end} as line, count(*) as n");
            $lines = Ledger::posted($s)->whereIn('l.account_odoo_id', $sides)->leftJoinSub($matched('debit_line_odoo_id'), 'd', 'd.line', '=', 'l.odoo_id')->leftJoinSub($matched('credit_line_odoo_id'), 'c', 'c.line', '=', 'l.odoo_id')
                ->groupBy('l.move_odoo_id')->selectRaw('l.move_odoo_id as move, sum(coalesce(d.n, 0) + coalesce(c.n, 0)) as n');
            foreach ($due()->leftJoinSub($lines, 'm', 'm.move', '=', 'p.move_odoo_id')->where(fn ($q) => $q->whereNull('p.partner_odoo_id')->orWhereNull('m.n')->orWhere('m.n', 0))
                ->orderByDesc('p.odoo_id')->limit(AuditAnswer::MOST)->get(['p.*', 'm.n']) as $p) {
                if ($p->partner_odoo_id === null) {
                    // قاعدةٌ لا تقول أهي تحويلٌ داخليّ: غيابُ الطرف فيها طبيعيٌّ في التحويل
                    if ($p->internal_transfer === null) $unsure++;
                    else $rows[] = self::payment('no_party', $s, $p);
                } elseif ($p->n === null) {
                    $bare++;
                } else {
                    $rows[] = self::payment('unmatched', $s, $p);
                }
            }
        }

        return AuditAnswer::of($n, $rows, [...AuditAnswer::note($bare, 'دفعاتٌ لا سطرَ ذمّةٍ في قيدها عندنا، عددُها {n}: لا يُعرف أطُوبقت.'), ...AuditAnswer::note($unsure, 'دفعاتٌ بلا طرفٍ لا يقول هذا الإصدارُ من أودو أهي تحويلٌ بين حسابات الشركة، عددُها {n}.')]);
    }

    public static function duplicates(AuditScope $a): AuditAnswer
    {
        $n = $habit = 0;
        $rows = [];
        // المدّةُ تبدأ قبل أوّلها بأيّامٍ كي يُرى شبيهُ أوّل يومٍ فيها، ولا يُذكر إلا الأحدث
        $early = CarbonImmutable::parse($a->from, 'UTC')->subDays(self::APART_DAYS)->toDateString();
        foreach ($a->b->sources as $s) {
            $reversed = DB::table('odoo_invoices')->where('odoo_company_id', $s->id)->where('state', 'posted')->whereNull('removed_at')->whereNotNull('reversed_odoo_id')->distinct()->pluck('reversed_odoo_id')->map(fn ($v) => (int) $v)->flip()->all();
            $documents = $a->documents($s, $early)->whereNotNull('i.partner_odoo_id')->where('i.amount_total', '<>', 0)->selectRaw("i.odoo_id as id, i.name as name, i.invoice_day as day, i.partner_odoo_id as partner, i.amount_total as amount, i.currency_code as currency, i.move_type as kind");
            // فاتورةُ المورّد من سطر ذمّتها: لا يصل من أودو مستندُها
            $bills = Ledger::posted($s)->where('l.move_type', 'in_invoice')->whereIn('l.account_odoo_id', $a->b->ledger->idsOf($s, [AccountKinds::PAYABLE]))->whereNotNull('l.partner_odoo_id')->where('l.entry_day', '>=', $early)->where('l.entry_day', '<', Ledger::after($a->to))
                ->groupBy('l.move_odoo_id', 'l.partner_odoo_id', 'l.currency_code')->selectRaw('l.move_odoo_id as id, max(l.move_name) as name, min(l.entry_day) as day, l.partner_odoo_id as partner, sum(' . Ledger::exactly('l.credit - l.debit') . ") as amount, l.currency_code as currency, 'in_invoice' as kind");
            $paid = DB::table('odoo_payments as p')->where('p.odoo_company_id', $s->id)->whereIn('p.state', self::MADE)->whereNull('p.removed_at')->where('p.paid_day', '>=', $early)->where('p.paid_day', '<', Ledger::after($a->to))->whereNotNull('p.partner_odoo_id')
                ->where(fn ($q) => $q->whereNull('p.internal_transfer')->orWhere('p.internal_transfer', false))->where('p.amount', '<>', 0)->selectRaw('p.odoo_id as id, p.name as name, p.paid_day as day, p.partner_odoo_id as partner, p.amount as amount, p.currency_code as currency, p.direction as kind');

            foreach (['document' => [$documents, 'same_document', false], 'entry' => [$bills, 'same_bill', true], 'payment' => [$paid, 'same_payment', false]] as $kind => [$q, $what, $micro]) {
                $groups = [];
                foreach ($q->orderBy('id')->cursor() as $x) {
                    $amount = $micro ? Ledger::decimal($x->amount) : BigDecimal::of((string) $x->amount);
                    $day = substr((string) $x->day, 0, 10);
                    if ($day >= $a->from) $n++;
                    if ($kind !== 'payment' && isset($reversed[(int) $x->id])) continue;
                    $groups[$x->kind . '|' . $x->partner . '|' . strtoupper((string) $x->currency) . '|' . $amount->strippedOfTrailingZeros()][] = [$day, (int) $x->id, (string) $x->name];
                }
                foreach ($groups as $key => $same) {
                    if (count($same) < 2) continue;
                    if (count($same) > self::HABIT) {
                        $habit += count($same);
                        continue;
                    }
                    sort($same);
                    [, $partner, $currency, $amount] = explode('|', (string) $key);
                    foreach ($same as $i => [$day, $id, $name]) {
                        if ($i === 0 || $day < $a->from) continue;
                        [$was, $other, $title] = $same[$i - 1];
                        $apart = (int) CarbonImmutable::parse($was, 'UTC')->diffInDays(CarbonImmutable::parse($day, 'UTC'));
                        if ($apart > self::APART_DAYS) continue;
                        $rows[] = AuditScope::row($what, $s, $kind, $id, $name, $day, $amount, $currency, [AuditScope::fact('الأسبقُ منهما', $title ?: '—'), AuditScope::fact('تاريخُه', $was, 'day'), AuditScope::fact('بينهما', $apart === 0 ? 'في اليوم نفسِه' : \App\Support\Platform\Counted::of($apart, 'day'))],
                            ['identity' => "{$id}|{$other}", 'partner' => (int) $partner]);
                    }
                }
            }
        }

        return AuditAnswer::of($n, $rows, AuditAnswer::note($habit, 'سجلاتٌ بمبلغٍ تكرّر لطرفه أكثرَ من ' . self::HABIT . ' مرّاتٍ في السنة، عددُها {n}: تكرارُه عادةٌ لا دليل.'));
    }

    /** @return array<string, mixed> */
    private static function payment(string $what, OdooCompany $s, object $p): array
    {
        return AuditScope::row($what, $s, 'payment', (int) $p->odoo_id, $p->name, $p->paid_day, (string) $p->amount, $p->currency_code, [AuditScope::fact('الاتجاه', $p->direction === 'inbound' ? 'واردة' : 'صادرة')], ['partner' => $p->partner_odoo_id]);
    }
}
