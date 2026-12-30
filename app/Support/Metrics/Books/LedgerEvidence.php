<?php

namespace App\Support\Metrics\Books;

use App\Models\Mirror\OdooCompany;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * سطورُ الدفتر خلف رقم، بالشروط نفسِها التي جمعته. مفتاحُ الفتح هو `open` في سطر القائمة:
 * `account` (شركةُ المصدر:رقمُ الحساب) أو `section` (قسمٌ أو `kind:<نوع>`)، و`from` (غيابُه = من أوّل قيد)، و`to`،
 * و`cash` = الأطرافُ الأخرى لقيود النقد وحدها.
 */
final class LedgerEvidence
{
    /**
     * @param  array{account?: ?string, section?: ?string, from?: ?string, to: string, cash?: mixed}  $open
     * @return array{rows: LengthAwarePaginator<int, array<string, mixed>>, label: string, debit: string, credit: string, total: string}|null null = لا مصدرَ ضمن ما يراه
     *
     * @throws \InvalidArgumentException لمفتاحٍ غيرِ صحيح
     */
    public static function page(Books $b, array $open, int $page = 1, int $per = Aging::PER_PAGE): ?array
    {
        if ($b->stop !== null) return null;
        [$account, $section] = [$open['account'] ?? null, $open['section'] ?? null];
        if (($account === null) === ($section === null)) throw new \InvalidArgumentException('حدّد حساباً أو قسماً');
        if ($account !== null && preg_match('/^([0-9a-f-]{36}):(\d{1,18})$/', $account, $m) !== 1) throw new \InvalidArgumentException('حسابٌ غيرُ معروف');

        $all = null;
        $n = 0;
        $debit = $credit = BigDecimal::zero();
        foreach ($b->sources as $s) {
            $q = Ledger::posted($s)->when($open['from'] ?? null, fn ($q, $d) => $q->where('l.entry_day', '>=', $d))->where('l.entry_day', '<', Ledger::after($open['to']));
            if ($account !== null) {
                if ($m[1] !== (string) $s->id) continue;
                (int) $m[2] === 0 ? $q->whereNull('l.account_odoo_id') : $q->where('l.account_odoo_id', (int) $m[2]);
            } else {
                self::section($b, $s, $q, (string) $section);
            }
            if ((string) ($open['cash'] ?? '') === '1') self::againstCash($b, $s, $q, $open['from'] ?? null, $open['to']);

            $t = (clone $q)->selectRaw('count(*) as n, sum(' . Ledger::exactly('l.debit') . ') as debit, sum(' . Ledger::exactly('l.credit') . ') as credit')->first();
            $n += (int) ($t->n ?? 0);
            $debit = $debit->plus(Ledger::decimal($t->debit ?? null));
            $credit = $credit->plus(Ledger::decimal($t->credit ?? null));
            $q->select(['l.odoo_company_id as source', 'l.odoo_id as line', 'l.move_name as move', 'l.move_type as type', 'l.entry_day as day', 'l.account_odoo_id as account', 'l.partner_odoo_id as partner', 'l.debit', 'l.credit']);
            $all = $all === null ? $q : $all->unionAll($q);
        }
        $rows = $all === null ? collect() : DB::query()->fromSub($all, 'u')->orderByDesc('day')->orderByDesc('line')->orderBy('source')->forPage($page, $per)->get();
        $names = $b->names ? Aging::partners($b, $rows->map(fn ($r) => [(string) $r->source, $r->partner])->all()) : [];

        return ['label' => self::label($b, $account, $section), 'debit' => $b->text($debit), 'credit' => $b->text($credit), 'total' => $b->text($debit->minus($credit)),
            'rows' => new LengthAwarePaginator($rows->map(function ($r) use ($b, $names) {
                $a = $b->ledger->account((string) $r->source, $r->account === null ? null : (int) $r->account);

                return ['name' => (string) ($r->move ?: '—'), 'type' => (string) $r->type, 'day' => substr((string) $r->day, 0, 10), 'account' => trim(($a['code'] ?? '') . ' ' . $a['name']),
                    'debit' => $b->text(Ledger::decimal((string) $r->debit)), 'credit' => $b->text(Ledger::decimal((string) $r->credit)), 'party' => $names["{$r->source}:{$r->partner}"] ?? null];
            })->all(), $n, $per, $page)];
    }

    private static function section(Books $b, OdooCompany $s, Builder $q, string $section): void
    {
        if ($section === AccountKinds::UNPLACED) {
            $q->where(fn ($w) => $w->whereNull('l.account_odoo_id')->orWhereNotIn('l.account_odoo_id', $b->ledger->placedIds($s)));

            return;
        }
        $kinds = str_starts_with($section, 'kind:') ? [substr($section, 5)] : AccountKinds::in($section);
        if ($kinds === [] || ! AccountKinds::known($kinds[0])) throw new \InvalidArgumentException('قسمٌ غيرُ معروف');
        $q->whereIn('l.account_odoo_id', $b->ledger->idsOf($s, $kinds));
    }

    private static function againstCash(Books $b, OdooCompany $s, Builder $q, ?string $from, string $to): void
    {
        $cash = $b->ledger->idsOf($s, [AccountKinds::CASH]);
        $q->joinSub(Statements::touching($s, $cash, $from, $to), 't', 't.move', '=', 'l.move_odoo_id')
            ->where(fn ($w) => $w->whereNull('l.account_odoo_id')->orWhereNotIn('l.account_odoo_id', $cash));
    }

    private static function label(Books $b, ?string $account, ?string $section): string
    {
        if ($account !== null) {
            [$source, $id] = explode(':', $account, 2);
            $a = $b->ledger->account($source, (int) $id ?: null);

            return trim(($a['code'] ?? '') . ' ' . $a['name']);
        }

        return match (true) {
            $section === AccountKinds::UNPLACED => 'حساباتٌ بلا موضع',
            str_starts_with((string) $section, 'kind:') => AccountKinds::label(substr((string) $section, 5)),
            default => AccountKinds::RESULT[$section][0] ?? AccountKinds::BALANCE[$section] ?? (string) $section,
        };
    }
}
