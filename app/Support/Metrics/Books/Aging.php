<?php

namespace App\Support\Metrics\Books;

use App\Models\Mirror\OdooCompany;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * **كم لنا (أو علينا)، وعلى من، ومنذ متى — في نهاية أيِّ يوم.**
 *
 * المتبقّي من كلِّ سطرِ ذمّة = مبلغُه ناقصَ التسويات المؤرّخة حتى ذلك اليوم: فالفاتورةُ التي سُدّدت بعده ما زالت عليه يومَها.
 * والدفعةُ غيرُ المطابَقة سالبةٌ بسطرها. ومجموعُ الأعمار يُقابَل برصيد الحسابات كلَّ مرّة، والفرقُ يُقال.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Metrics/FinanceMetrics.php (receivablesAgeing)
 */
final class Aging
{
    public const SIDES = ['receivable' => AccountKinds::RECEIVABLE, 'payable' => AccountKinds::PAYABLE];

    /** الشريحةُ ⇒ [اسمُها، أقصى أيّام التأخّر فيها]. وما استحقّ في اليوم نفسه لم يتأخّر بعد */
    public const BUCKETS = ['current' => ['غير مستحقّ', 0], 'd30' => ['1 إلى 30 يوماً', 30], 'd60' => ['31 إلى 60 يوماً', 60], 'd90' => ['61 إلى 90 يوماً', 90], 'older' => ['أكثر من 90 يوماً', null]];

    public const PER_PAGE = 50;

    /**
     * المجموعُ وشرائحُه. و`overdue` ما تأخّر صافياً، و`unapplied` ما لم يُطابَق من دفعاتٍ وإشعارات (سالبٌ، وداخلٌ في شرائحه).
     *
     * @return array<string, mixed>
     */
    public static function summary(Books $b, string $side, string $day): array
    {
        $w = $b->at('aging', $day);
        $out = $b->frame($side, $w) + ['side' => $side, 'as_of' => $w->day(), 'total' => null, 'overdue' => null, 'unapplied' => null, 'documents' => null, 'parties' => null, 'buckets' => [], 'gaps' => []];
        if ($w->stop !== null) return $out;

        $n = array_fill_keys(array_keys(self::BUCKETS), 0);
        $sum = array_fill_keys(array_keys(self::BUCKETS), BigDecimal::zero());
        $unapplied = $account = BigDecimal::zero();
        $parties = 0;
        foreach ($b->ledger->sources as $s) {
            $r = self::query($b, $s, $side, $w->day());
            foreach ((clone $r)->groupBy('bucket')->selectRaw(self::bucket($w->day()) . ' as bucket, count(*) as n, sum(r.rest) as rest, sum(case when r.rest < 0 then r.rest end) as minus')->get() as $x) {
                $n[$x->bucket] += (int) $x->n;
                $sum[$x->bucket] = $sum[$x->bucket]->plus(Ledger::decimal($x->rest));
                $unapplied = $unapplied->plus(Ledger::decimal($x->minus));
            }
            $parties += (int) (clone $r)->selectRaw('count(distinct coalesce(r.partner, 0)) as n')->value('n');
            $account = $account->plus(Ledger::decimal(Ledger::posted($s)->whereIn('l.account_odoo_id', $b->ledger->idsOf($s, [self::SIDES[$side]]))
                ->where('l.entry_day', '<', Ledger::after($w->day()))->selectRaw('sum(' . Ledger::exactly(self::signed($side)) . ') as v')->value('v')));
        }
        $total = array_reduce($sum, fn (BigDecimal $c, BigDecimal $v) => $c->plus($v), BigDecimal::zero());
        $diff = $account->minus($total);
        $gaps = $diff->isZero() ? [] : [['code' => 'aging_difference', 'amount' => $b->text($diff), 'open' => null,
            'text' => 'رصيدُ الحسابات في الدفتر ' . $b->said($account) . '، والفرقُ عن مجموع الأعمار ' . $b->said($diff) . ': تسويةٌ وصل أحدُ طرفيها دون الآخر.']];
        $undated = self::undated($b);
        if ($undated > 0) $gaps[] = ['code' => 'undated_reconciles', 'amount' => null, 'open' => null, 'text' => "تسوياتٌ بلا تاريخٍ لم تُحسب، عددُها {$undated}."];

        return ['total' => $b->text($total), 'overdue' => $b->text($total->minus($sum['current'])), 'unapplied' => $b->text($unapplied), 'documents' => array_sum($n), 'parties' => $parties, 'gaps' => $gaps,
            'buckets' => array_map(fn (string $k) => ['key' => $k, 'label' => self::BUCKETS[$k][0], 'amount' => $b->text($sum[$k]), 'documents' => $n[$k]], array_keys(self::BUCKETS))] + $out;
    }

    /**
     * الأطرافُ، الأكبرُ أوّلاً. لا تُقرأ لمن لا يرى الأسماء: صفٌّ لكلِّ طرفٍ بلا اسمه يبقى معلومةً عنه.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>|null
     */
    public static function parties(Books $b, string $side, string $day, int $page = 1, int $per = self::PER_PAGE): ?LengthAwarePaginator
    {
        $w = $b->at('aging', $day);
        if ($w->stop !== null || ! $b->names) return null;

        $rows = self::union($b, $side, $w->day(), fn (Builder $r, OdooCompany $s) => $r->groupBy('r.partner')
            ->selectRaw('? as source, r.partner as partner, count(*) as n, sum(r.rest) as rest, min(case when r.rest > 0 then r.due end) as oldest, '
                . implode(', ', array_map(fn ($k) => 'sum(case when ' . self::bucket($w->day()) . " = '{$k}' then r.rest else 0 end) as {$k}", array_keys(self::BUCKETS))), [$s->id]));
        if ($rows === null) return self::paginate([], 0, $page, $per);
        $total = DB::query()->fromSub(clone $rows, 'x')->count();
        $got = $rows->orderByDesc('rest')->orderBy('source')->orderBy('partner')->forPage($page, $per)->get();
        $names = self::partners($b, $got->map(fn ($r) => [$r->source, $r->partner])->all());

        return self::paginate($got->map(fn ($r) => ['key' => $r->source . ':' . (int) $r->partner, 'name' => $names["{$r->source}:{$r->partner}"] ?? ($r->partner === null ? 'بلا طرف' : "طرفٌ غيرُ مستورد ({$r->partner})"),
            'documents' => (int) $r->n, 'total' => $b->text(Ledger::decimal($r->rest)), 'oldest_due' => self::date($r->oldest), 'days_late' => self::late(self::date($r->oldest), $w->day()),
            'buckets' => array_combine(array_keys(self::BUCKETS), array_map(fn ($k) => $b->text(Ledger::decimal($r->{$k})), array_keys(self::BUCKETS)))])->all(), $total, $page, $per);
    }

    /**
     * سطورُ الذمم بمتبقّيها، الأقدمُ استحقاقاً أوّلاً. واسمُ الطرف null لمن لا يراه.
     *
     * @param  ?string  $party  مفتاحٌ من `parties` — لا يُقبل ممّن لا يرى الأسماء
     * @return LengthAwarePaginator<int, array<string, mixed>>|null
     */
    public static function documents(Books $b, string $side, string $day, ?string $party = null, ?string $bucket = null, int $page = 1, int $per = self::PER_PAGE): ?LengthAwarePaginator
    {
        $w = $b->at('aging', $day);
        if ($w->stop !== null || ($party !== null && ! $b->names)) return null;
        if ($bucket !== null && ! isset(self::BUCKETS[$bucket])) throw new \InvalidArgumentException('شريحةٌ غيرُ معروفة');
        [$of, $partner] = $party === null ? [null, null] : (explode(':', $party, 2) + [1 => '0']);

        $rows = self::union($b, $side, $w->day(), function (Builder $r, OdooCompany $s) use ($of, $partner, $bucket, $w) {
            if ($of !== null && $of !== (string) $s->id) return null;
            if ($of !== null) (int) $partner === 0 ? $r->whereNull('r.partner') : $r->where('r.partner', (int) $partner);
            if ($bucket !== null) $r->whereRaw(self::bucket($w->day()) . ' = ?', [$bucket]);

            return $r->selectRaw('? as source, r.line, r.move, r.partner, r.entry, r.due, r.rest, r.amount', [$s->id]);
        });
        if ($rows === null) return self::paginate([], 0, $page, $per);
        $total = DB::query()->fromSub(clone $rows, 'x')->count();
        $got = $rows->orderBy('due')->orderBy('source')->orderBy('line')->forPage($page, $per)->get();
        $names = $b->names ? self::partners($b, $got->map(fn ($r) => [$r->source, $r->partner])->all()) : [];

        return self::paginate($got->map(function ($r) use ($b, $names, $w) {
            $late = self::late(self::date($r->due), $w->day());

            return ['name' => (string) ($r->move ?: '—'), 'party' => $names["{$r->source}:{$r->partner}"] ?? null, 'entry_day' => self::date($r->entry), 'due_day' => self::date($r->due), 'days_late' => $late,
                'amount' => $b->text(Ledger::decimal($r->amount)), 'residual' => $b->text(Ledger::decimal($r->rest)), 'source' => (string) ($b->sources->firstWhere('id', $r->source)->name ?? '')];
        })->all(), $total, $page, $per);
    }

    /** سطورُ الذمم المفتوحةُ في نهاية اليوم: r(line, move, partner, entry, due, amount, rest) */
    private static function query(Books $b, OdooCompany $s, string $side, string $day): Builder
    {
        $after = Ledger::after($day);
        $matched = fn (string $end) => DB::table('odoo_reconciles')->where('connection_id', $s->connection_id)->where('odoo_company_id', $s->id)->whereNull('removed_at')->where('day', '<', $after)
            ->whereNotNull($end)->groupBy($end)->selectRaw("{$end} as line, sum(" . Ledger::exactly('amount') . ') as amount');
        $sign = $side === 'receivable' ? ['-', '+'] : ['+', '-'];
        $rest = Ledger::exactly(self::signed($side)) . " {$sign[0]} coalesce(d.amount, 0) {$sign[1]} coalesce(c.amount, 0)";
        $lines = Ledger::posted($s)->whereIn('l.account_odoo_id', $b->ledger->idsOf($s, [self::SIDES[$side]]))->where('l.entry_day', '<', $after)
            ->leftJoinSub($matched('debit_line_odoo_id'), 'd', 'd.line', '=', 'l.odoo_id')->leftJoinSub($matched('credit_line_odoo_id'), 'c', 'c.line', '=', 'l.odoo_id')
            ->selectRaw('l.odoo_id as line, l.move_name as move, l.partner_odoo_id as partner, l.entry_day as entry, coalesce(l.due_day, l.entry_day) as due, '
                . Ledger::exactly(self::signed($side)) . " as amount, {$rest} as rest");

        return DB::query()->fromSub($lines, 'r')->where('r.rest', '<>', 0);
    }

    /** @param callable(Builder, OdooCompany): ?Builder $shape */
    private static function union(Books $b, string $side, string $day, callable $shape): ?Builder
    {
        $all = null;
        foreach ($b->ledger->sources as $s) {
            $q = $shape(self::query($b, $s, $side, $day), $s);
            if ($q !== null) $all = $all === null ? $q : $all->unionAll($q);
        }

        return $all === null ? null : DB::query()->fromSub($all, 'u');
    }

    private static function signed(string $side): string
    {
        return $side === 'receivable' ? 'l.debit - l.credit' : 'l.credit - l.debit';
    }

    /** تعبيرُ الشريحة. اليومُ من `DateRange` فصيغتُه مضمونة */
    private static function bucket(string $day): string
    {
        $d = CarbonImmutable::parse($day, 'UTC');
        $sql = 'case';
        foreach (self::BUCKETS as $k => [, $max]) $sql .= $max === null ? " else '{$k}' end" : " when r.due >= '{$d->subDays($max)->toDateString()}' then '{$k}'";

        return $sql;
    }

    private static function undated(Books $b): int
    {
        return DB::table('odoo_reconciles')->whereIn('odoo_company_id', $b->sources->pluck('id')->all())->whereNull('removed_at')->whereNull('day')->count();
    }

    /**
     * @param  list<array{0: string, 1: ?int}>  $keys
     * @return array<string, string> «شركةُ المصدر:رقمُ الطرف» ⇒ اسمُه
     */
    public static function partners(Books $b, array $keys): array
    {
        $out = [];
        foreach ($b->sources as $s) {
            $ids = array_values(array_unique(array_filter(array_map(fn ($k) => $k[0] === (string) $s->id ? (int) $k[1] : 0, $keys))));
            if ($ids === [] || ! $b->names) continue;
            foreach (DB::table('odoo_partners')->where('connection_id', $s->connection_id)->whereIn('odoo_id', $ids)->pluck('name', 'odoo_id') as $id => $name) $out["{$s->id}:{$id}"] = (string) $name;
        }

        return $out;
    }

    private static function date(mixed $v): ?string
    {
        return $v === null ? null : substr((string) $v, 0, 10);
    }

    private static function late(?string $due, string $day): int
    {
        return $due === null ? 0 : max(0, (int) CarbonImmutable::parse($due, 'UTC')->diffInDays(CarbonImmutable::parse($day, 'UTC')));
    }

    /** @param list<array<string, mixed>> $rows @return LengthAwarePaginator<int, array<string, mixed>> */
    private static function paginate(array $rows, int $total, int $page, int $per): LengthAwarePaginator
    {
        return new LengthAwarePaginator($rows, $total, $per, $page);
    }
}
