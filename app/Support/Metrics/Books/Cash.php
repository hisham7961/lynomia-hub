<?php

namespace App\Support\Metrics\Books;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/** النقدُ في الدفتر: أرصدةُ حسابات `asset_cash` في يومٍ، وعبر الأسابيع التي قبله. ليس رصيدَ البنك. */
final class Cash
{
    public const WEEKS = 12;

    /** @return array<string, mixed> */
    public static function at(Books $b, string $day, int $weeks = self::WEEKS): array
    {
        $w = $b->withCash($b->at('books', $day));
        $out = $b->frame('cash', $w) + ['as_of' => $w->day(), 'total' => null, 'accounts' => [], 'weeks' => [], 'held' => null, 'available' => null, 'holds' => []];
        if ($w->stop !== null) return $out;

        // آخرُ نقطةٍ هي اليومُ المسؤولُ عنه، وما قبلها كلَّ سبعة أيام
        $last = CarbonImmutable::parse($w->day(), 'UTC');
        $ends = array_map(fn (int $i) => $last->subWeeks($i)->toDateString(), range($weeks, 0));
        $first = Ledger::after($ends[0]);
        $moves = $accounts = [];
        $total = $running = BigDecimal::zero();
        $known = 0;
        foreach ($b->ledger->sources as $s) {
            $ids = $b->ledger->idsOf($s, [AccountKinds::CASH]);
            $known += count($ids);
            if ($ids === []) continue;
            $one = Ledger::exactly('l.debit - l.credit');
            $q = Ledger::posted($s)->whereIn('l.account_odoo_id', $ids)->where('l.entry_day', '<', Ledger::after($w->day()));
            foreach ((clone $q)->groupBy('l.account_odoo_id')->orderBy('l.account_odoo_id')->selectRaw("l.account_odoo_id as account, sum({$one}) as v, sum(case when l.entry_day < ? then {$one} end) as opening", [$first])->get() as $r) {
                $v = Ledger::decimal($r->v);
                $total = $total->plus($v);
                $running = $running->plus(Ledger::decimal($r->opening));
                if ($v->isZero()) continue;
                $a = $b->ledger->account((string) $s->id, (int) $r->account);
                $accounts[] = ['key' => $s->id . ':' . $r->account, 'code' => $a['code'], 'name' => $a['name'], 'amount' => $b->text($v), 'open' => ['account' => $s->id . ':' . $r->account, 'to' => $w->day()]];
            }
            foreach ((clone $q)->where('l.entry_day', '>=', $first)->groupBy('l.entry_day')->orderBy('l.entry_day')->selectRaw("l.entry_day as day, sum({$one}) as v")->get() as $r) {
                $d = substr((string) $r->day, 0, 10);
                $moves[$d] = ($moves[$d] ?? BigDecimal::zero())->plus(Ledger::decimal($r->v));
            }
        }
        if ($known === 0) return ['state' => 'no_cash_accounts', 'reason' => 'لا حسابَ في دليل أودو نوعُه «بنك ونقد»'] + $out;

        ksort($moves);
        $weekly = [];
        $since = $b->since('books');
        foreach ($ends as $end) {
            foreach ($moves as $d => $v) {
                if ($d > $end) break;
                $running = $running->plus($v);
                unset($moves[$d]);
            }
            if ($since !== null && $end < $since) continue;   // قبل أوّل قيدٍ لا رصيدَ يُرسم
            $weekly[] = ['day' => $end, 'amount' => $b->text($running)];
        }

        return ['total' => $b->text($total), 'accounts' => $accounts, 'weeks' => $weekly] + HeldCash::at($b, $w->day(), $total) + $out;
    }
}
