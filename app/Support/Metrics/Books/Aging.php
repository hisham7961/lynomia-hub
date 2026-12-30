<?php

namespace App\Support\Metrics\Books;

use App\Models\Mirror\OdooCompany;
use App\Support\Metrics\DateRange;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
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
     * المجموعُ وشرائحُه. و`overdue` ما تأخّر من الموجب وحدَه: دفعةُ طرفٍ لم تُطابَق لا تُنقص تأخّرَ غيره. و`unapplied` ما لم
     * يُطابَق من دفعاتٍ وإشعارات (سالبٌ، وداخلٌ في الشرائح والمجموع).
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
        $unapplied = $overdue = $account = BigDecimal::zero();
        $grid = self::grid($b, $side, $w->day());
        foreach ($grid as $p) {
            $unapplied = $unapplied->plus($p['unapplied']);
            $overdue = $overdue->plus($p['late']);
            foreach ($p['buckets'] as $k => [$rest, $count]) {
                $n[$k] += $count;
                $sum[$k] = $sum[$k]->plus($rest);
            }
        }
        foreach ($b->ledger->sources as $s) {
            $account = $account->plus(Ledger::decimal(Ledger::posted($s)->whereIn('l.account_odoo_id', $b->ledger->idsOf($s, [self::SIDES[$side]]))
                ->where('l.entry_day', '<', Ledger::after($w->day()))->selectRaw('sum(' . Ledger::exactly(self::signed($side)) . ') as v')->value('v')));
        }
        $total = array_reduce($sum, fn (BigDecimal $c, BigDecimal $v) => $c->plus($v), BigDecimal::zero());
        $diff = $account->minus($total);
        $gaps = $diff->isZero() ? [] : [['code' => 'aging_difference', 'amount' => $b->text($diff), 'open' => null,
            'text' => 'رصيدُ الحسابات في الدفتر ' . $b->said($account) . '، والفرقُ عن مجموع الأعمار ' . $b->said($diff) . ': تسويةٌ وصل أحدُ طرفيها دون الآخر.']];
        $undated = self::undated($b);
        if ($undated > 0) $gaps[] = ['code' => 'undated_reconciles', 'amount' => null, 'open' => null, 'text' => "تسوياتٌ بلا تاريخٍ لم تُحسب، عددُها {$undated}."];

        return ['total' => $b->text($total), 'overdue' => $b->text($overdue), 'unapplied' => $b->text($unapplied), 'documents' => array_sum($n), 'parties' => count($grid), 'gaps' => $gaps,
            'buckets' => array_map(fn (string $k) => ['key' => $k, 'label' => self::BUCKETS[$k][0], 'amount' => $b->text($sum[$k]), 'documents' => $n[$k]], array_keys(self::BUCKETS))] + $out;
    }

    /**
     * ما على الأطراف (أو لهم) بعد المقاصّة داخل كلِّ طرفٍ وحدَه، وما تأخّر منه أكثرَ من ٦٠ يوماً. رصيدُ طرفٍ لا يُسقط دَينَ
     * غيره، ودفعاتُه غيرُ المطابَقة تُحسب من أقدم ما عليه.
     *
     * @return array{owed: BigDecimal, late60: BigDecimal}
     */
    public static function owed(Books $b, string $side, string $day): array
    {
        $owed = $late = BigDecimal::zero();
        foreach (self::grid($b, $side, $day) as $p) {
            if ($p['total']->isPositive()) $owed = $owed->plus($p['total']);
            $rest = $p['late60']->plus($p['unapplied']);
            if ($rest->isPositive()) $late = $late->plus($rest);
        }

        return ['owed' => $owed, 'late60' => $late];
    }

    /** حالُ الطرف بكلمة: من له رصيدٌ لا يُقال عنه «لم يستحقّ بعد» */
    private static function standing(string $side, BigDecimal $total, int $late): string
    {
        return match (true) {
            $total->isNegative() => $side === 'receivable' ? 'له رصيدٌ لم يُطابَق' : 'لنا عنده رصيدٌ لم يُطابَق',
            $late > 0 => 'متأخّرٌ منذ ' . DateRange::daysInWords($late),
            default => 'لم يستحقّ بعد',
        };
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

        $grid = self::grid($b, $side, $w->day());
        uasort($grid, fn ($x, $y) => $y['total']->compareTo($x['total']) ?: $x['key'] <=> $y['key']);
        $got = array_values(array_slice($grid, ($page - 1) * $per, $per));
        $names = self::partners($b, array_map(fn ($p) => [$p['source'], $p['partner']], $got));

        return self::paginate(array_map(fn ($p) => ['key' => $p['key'], 'name' => $names[$p['key']] ?? ($p['partner'] === null ? 'بلا طرف' : "طرفٌ غيرُ مستورد ({$p['partner']})"),
            'documents' => array_sum(array_column($p['buckets'], 1)), 'total' => $b->text($p['total']), 'oldest_due' => $p['oldest'], 'days_late' => $late = self::late($p['oldest'], $w->day()),
            'standing' => self::standing($side, $p['total'], $late), 'buckets' => array_map(fn ($k) => $b->text($p['buckets'][$k][0]), array_combine(array_keys(self::BUCKETS), array_keys(self::BUCKETS)))], $got), count($grid), $page, $per);
    }

    /**
     * سطورُ الذمم بمتبقّيها، الأقدمُ استحقاقاً أوّلاً. واسمُ الطرف null لمن لا يراه.
     *
     * @param  ?string  $party  مفتاحٌ من `parties` — لا يُقبل ممّن لا يرى الأسماء
     * @return LengthAwarePaginator<int, array<string, mixed>>|null
     */
    public static function documents(Books $b, string $side, string $day, ?string $party = null, ?string $bucket = null, int $page = 1, int $per = self::PER_PAGE): ?LengthAwarePaginator
    {
        $total = self::count($b, $side, $day, $party, $bucket);
        if ($total === null) return null;
        $lines = $total === 0 ? null : self::lines($b, $side, $day, $party, $bucket);

        return self::paginate($lines === null ? [] : self::told($b, $day, $lines->forPage($page, $per)->get()), $total, $page, $per);
    }

    /** كم سطراً؟ من الجمع نفسِه: عدُّ الصفوف ثانيةً يعيد حسابَ كلِّ المتبقّيات. null = لا تُقرأ */
    public static function count(Books $b, string $side, string $day, ?string $party = null, ?string $bucket = null): ?int
    {
        $w = $b->at('aging', $day);
        if ($w->stop !== null || ($party !== null && ! $b->names)) return null;
        if ($bucket !== null && ! isset(self::BUCKETS[$bucket])) throw new \InvalidArgumentException('شريحةٌ غيرُ معروفة');
        [$of, $partner] = self::who($party);
        $total = 0;
        foreach (self::grid($b, $side, $w->day()) as $p) {
            if ($of !== null && ($p['source'] !== $of || (int) $p['partner'] !== $partner)) continue;
            $total += $bucket === null ? array_sum(array_column($p['buckets'], 1)) : $p['buckets'][$bucket][1];
        }

        return $total;
    }

    /** السطورُ مرتّبةً بأرقامها وبلا اسمٍ لصاحبها: يقرؤها من يقلّب صفحةً، ومن يقرؤها كلَّها مرّة. null = لا تُقرأ */
    public static function lines(Books $b, string $side, string $day, ?string $party = null, ?string $bucket = null): ?Builder
    {
        $w = $b->at('aging', $day);
        if ($w->stop !== null || ($party !== null && ! $b->names)) return null;
        [$of, $partner] = self::who($party);
        $all = null;
        foreach ($b->ledger->sources as $s) {
            if ($of !== null && $of !== (string) $s->id) continue;
            $r = self::query($b, $s, $side, $w->day())->selectRaw('? as source, r.line, r.partner, r.entry, r.due, r.rest, r.amount', [$s->id]);
            if ($of !== null) $partner === 0 ? $r->whereNull('r.partner') : $r->where('r.partner', $partner);
            if ($bucket !== null) $r->whereRaw(self::bucket($w->day()) . ' = ?', [$bucket]);
            $all = $all === null ? $r : $all->unionAll($r);
        }

        return $all === null ? null : DB::query()->fromSub($all, 'u')->orderBy('due')->orderBy('source')->orderBy('line');
    }

    /**
     * سطورٌ من `lines` بأسمائها وأيّامِ تأخّرها. الأسماءُ لهذه الصفوف وحدَها: حملُها في الجمع يُخرجه من الفهرس.
     *
     * @param  Collection<int, \stdClass>  $got
     * @return list<array<string, mixed>>
     */
    public static function told(Books $b, string $day, Collection $got): array
    {
        $on = $b->at('aging', $day)->day();
        $names = $b->names ? self::partners($b, $got->map(fn ($r) => [$r->source, $r->partner])->all()) : [];
        $moves = [];
        foreach ($b->sources as $s) {
            $ids = $got->where('source', (string) $s->id)->pluck('line')->all();
            if ($ids === []) continue;
            foreach (DB::table('odoo_ledger_lines')->where('connection_id', $s->connection_id)->where('odoo_company_id', $s->id)->whereIn('odoo_id', $ids)->pluck('move_name', 'odoo_id') as $id => $n) $moves["{$s->id}:{$id}"] = $n;
        }

        return array_values($got->map(function ($r) use ($b, $names, $moves, $on) {
            $late = self::late(self::date($r->due), $on);

            return ['name' => (string) (($moves["{$r->source}:{$r->line}"] ?? null) ?: '—'), 'party' => $names["{$r->source}:{$r->partner}"] ?? null, 'entry_day' => self::date($r->entry), 'due_day' => self::date($r->due), 'days_late' => $late,
                'amount' => $b->text(Ledger::decimal($r->amount)), 'residual' => $b->text(Ledger::decimal($r->rest)), 'source' => (string) ($b->sources->firstWhere('id', $r->source)->name ?? '')];
        })->all());
    }

    /** @return array{0: ?string, 1: int} شركةُ المصدر ورقمُ الطرف من مفتاح `parties` */
    private static function who(?string $party): array
    {
        if ($party === null) return [null, 0];
        [$of, $partner] = explode(':', $party, 2) + [1 => '0'];

        return [$of, (int) $partner];
    }

    private static function query(Books $b, OdooCompany $s, string $side, string $day): Builder
    {
        return self::open($s, $b->ledger->idsOf($s, [self::SIDES[$side]]), $day, $side === 'receivable');
    }

    /**
     * السطورُ المفتوحةُ في هذه الحسابات نهايةَ اليوم: r(line, account, partner, entry, due, amount, rest).
     *
     * @param  list<int>  $accounts
     * @param  bool  $debitUp  المدينُ موجب
     */
    public static function open(OdooCompany $s, array $accounts, string $day, bool $debitUp = true): Builder
    {
        $after = Ledger::after($day);
        $matched = fn (string $end) => DB::table('odoo_reconciles')->where('connection_id', $s->connection_id)->where('odoo_company_id', $s->id)->whereNull('removed_at')->where('day', '<', $after)
            ->groupBy($end)->selectRaw("{$end} as line, sum(" . Ledger::exactly('amount') . ') as amount');
        [$amount, $d, $c] = $debitUp ? ['l.debit - l.credit', '-', '+'] : ['l.credit - l.debit', '+', '-'];
        $lines = Ledger::posted($s)->whereIn('l.account_odoo_id', $accounts)->where('l.entry_day', '<', $after)
            ->leftJoinSub($matched('debit_line_odoo_id'), 'd', 'd.line', '=', 'l.odoo_id')->leftJoinSub($matched('credit_line_odoo_id'), 'c', 'c.line', '=', 'l.odoo_id')
            ->selectRaw('l.odoo_id as line, l.account_odoo_id as account, l.partner_odoo_id as partner, l.entry_day as entry, coalesce(l.due_day, l.entry_day) as due, '
                . Ledger::exactly($amount) . ' as amount, ' . Ledger::exactly($amount) . " {$d} coalesce(d.amount, 0) {$c} coalesce(c.amount, 0) as rest");

        return DB::query()->fromSub($lines, 'r')->where('r.rest', '<>', 0);
    }

    /**
     * كلُّ طرفٍ وشرائحُه — استعلامٌ واحدٌ يُبنى منه المجموعُ والأطرافُ وعددُ السطور.
     *
     * @return array<string, array{key: string, source: string, partner: ?int, total: BigDecimal, unapplied: BigDecimal, late: BigDecimal, late60: BigDecimal, oldest: ?string, buckets: array<string, array{0: BigDecimal, 1: int}>}>
     */
    private static function grid(Books $b, string $side, string $day): array
    {
        return $b->once("aging|{$side}|{$day}", function () use ($b, $side, $day) {
            $out = [];
            foreach ($b->ledger->sources as $s) {
                foreach (self::query($b, $s, $side, $day)->groupBy('r.partner', 'bucket')
                    ->selectRaw('r.partner as partner, ' . self::bucket($day) . ' as bucket, count(*) as n, sum(r.rest) as rest, sum(case when r.rest < 0 then r.rest end) as minus, sum(case when r.rest > 0 then r.rest end) as plus, min(case when r.rest > 0 then r.due end) as oldest')->get() as $x) {
                    $key = $s->id . ':' . (int) $x->partner;
                    $p = $out[$key] ?? ['key' => $key, 'source' => (string) $s->id, 'partner' => $x->partner === null ? null : (int) $x->partner, 'total' => BigDecimal::zero(), 'unapplied' => BigDecimal::zero(), 'late' => BigDecimal::zero(), 'late60' => BigDecimal::zero(),
                        'oldest' => null, 'buckets' => array_fill_keys(array_keys(self::BUCKETS), [BigDecimal::zero(), 0])];
                    $rest = Ledger::decimal($x->rest);
                    $p['total'] = $p['total']->plus($rest);
                    $p['unapplied'] = $p['unapplied']->plus(Ledger::decimal($x->minus));
                    $p['buckets'][$x->bucket] = [$rest, (int) $x->n];
                    if ($x->bucket !== 'current') $p['late'] = $p['late']->plus(Ledger::decimal($x->plus));
                    if (in_array($x->bucket, ['d90', 'older'], true)) $p['late60'] = $p['late60']->plus(Ledger::decimal($x->plus));
                    $oldest = self::date($x->oldest);
                    if ($oldest !== null && ($p['oldest'] === null || $oldest < $p['oldest'])) $p['oldest'] = $oldest;
                    $out[$key] = $p;
                }
            }

            return $out;
        });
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

    /** اسمُ طرفٍ من مفتاحه في `parties`، ولمن يرى الأسماءَ وحدَه */
    public static function partnerName(Books $b, string $key): string
    {
        [$source, $id] = explode(':', $key, 2) + [1 => '0'];

        return self::partners($b, [[$source, (int) $id]])[$key] ?? ((int) $id === 0 ? 'بلا طرف' : "طرفٌ غيرُ مستورد ({$id})");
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
