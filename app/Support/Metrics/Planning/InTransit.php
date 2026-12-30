<?php

namespace App\Support\Metrics\Planning;

use App\Models\Mirror\OdooCompany;
use App\Support\Metrics\Books\AccountKinds;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Ledger;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **ما سُجّل دفعُه أو قبضُه ولم يصل البنكَ بعد.**
 *
 * الدفعةُ في أودو تخرج من الذمّة يومَ تسجيلها، وتبقى في حسابٍ وسيطٍ حتى تُطابَق بكشف البنك. فالشيكُ الذي صدر ليس في الذمم ولم يخرج من نقد الدفاتر،
 * والتحويلُ الذي وصل من العميل ليس عليه ولم يدخل. فيُحسبان هنا في اتجاهيهما.
 *
 * وما بقي في الوسيط أكثرَ من شهرٍ فالأغلبُ أنه صُرف ولم يُطابَق: لا يُحسب ويُقال. وكذلك ما في كشف البنك بلا مقابلٍ في الدفاتر (حسابُ التعليق): قد يكون
 * سداداً لما هو قادمٌ هنا.
 */
final class InTransit
{
    public const DAYS = 30;

    /** حساباتُ الوسيط: أصلٌ متداولٌ يقبل المطابقة في إعداد أودو @return list<int> */
    public static function accounts(Books $b, OdooCompany $s): array
    {
        return $b->once('transit|' . $s->id, fn () => DB::table('odoo_accounts')->where('odoo_company_id', $s->id)->where('reconcile', true)->whereIn('odoo_id', $b->ledger->idsOf($s, ['asset_current']))->orderBy('odoo_id')->pluck('odoo_id')->map(fn ($v) => (int) $v)->all());
    }

    /**
     * @return array{lines: list<array{day: string, amount: BigDecimal}>, old: array{in: BigDecimal, out: BigDecimal}, unknown: array{in: BigDecimal, out: BigDecimal}} المبلغُ موجبٌ داخلاً وسالبٌ خارجاً
     */
    public static function of(Books $b, string $day): array
    {
        $none = ['in' => BigDecimal::zero(), 'out' => BigDecimal::zero()];
        $out = ['lines' => [], 'old' => $none, 'unknown' => $none];
        $fresh = CarbonImmutable::parse($day, 'UTC')->subDays(self::DAYS - 1)->toDateString();
        foreach ($b->ledger->sources as $s) {
            $party = $b->ledger->idsOf($s, [AccountKinds::PAYABLE, AccountKinds::RECEIVABLE]);
            if ($party !== [] && ($ids = self::accounts($b, $s)) !== []) {
                // الحسابُ الذي يقبل المطابقةَ قد يكون سلفةَ موظّفٍ أو بضاعةً في الطريق: فالدفعةُ قيدٌ له طرفُ ذمّة، ومن دفتر بنكٍ أو صندوق إن عُرف دفترُه
                $rows = Aging::open($s, $ids, $day)->join('odoo_ledger_lines as x', fn ($j) => $j->on('x.odoo_id', '=', 'r.line')->where('x.connection_id', $s->connection_id)->where('x.odoo_company_id', $s->id))
                    ->leftJoin('odoo_journals as j', fn ($j) => $j->on('j.odoo_id', '=', 'x.journal_odoo_id')->where('j.connection_id', $s->connection_id))
                    ->where(fn ($q) => $q->whereNull('x.move_type')->orWhere('x.move_type', 'entry'))->where(fn ($q) => $q->whereNull('j.type')->orWhereIn('j.type', ['bank', 'cash']))
                    ->whereExists(fn ($q) => $q->selectRaw('1')->from('odoo_ledger_lines as p')->where('p.connection_id', $s->connection_id)->where('p.odoo_company_id', $s->id)->whereColumn('p.move_odoo_id', 'x.move_odoo_id')->whereNull('p.removed_at')->whereIn('p.account_odoo_id', $party))
                    ->groupByRaw('r.entry, r.due, case when r.rest > 0 then 1 else 0 end')->orderBy('r.entry')->orderBy('r.due')->orderByRaw('case when r.rest > 0 then 1 else 0 end')
                    ->selectRaw('r.entry as entry, r.due as due, sum(r.rest) as rest')->get();
                foreach ($rows as $r) {
                    $v = Ledger::decimal($r->rest);
                    $side = $v->isPositive() ? 'in' : 'out';
                    if (substr((string) $r->entry, 0, 10) >= $fresh) $out['lines'][] = ['day' => substr((string) $r->due, 0, 10), 'amount' => $v];
                    else $out['old'][$side] = $out['old'][$side]->plus($v->abs());
                }
            }
            $held = DB::table('odoo_journals')->where('connection_id', $s->connection_id)->where('odoo_company_id', $s->id)->whereIn('type', ['bank', 'cash'])->whereNull('removed_at')->whereNotNull('suspense_account_odoo_id')->distinct()->pluck('suspense_account_odoo_id')->all();
            if ($held === []) continue;
            $r = Ledger::posted($s)->whereIn('l.account_odoo_id', $held)->where('l.entry_day', '<', Ledger::after($day))->selectRaw('sum(' . Ledger::exactly('l.credit') . ') as into_bank, sum(' . Ledger::exactly('l.debit') . ') as out_of_bank')->first();
            $out['unknown'] = ['in' => $out['unknown']['in']->plus(Ledger::decimal($r?->into_bank)), 'out' => $out['unknown']['out']->plus(Ledger::decimal($r?->out_of_bank))];
        }

        return $out;
    }
}
