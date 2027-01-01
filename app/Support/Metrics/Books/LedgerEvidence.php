<?php

namespace App\Support\Metrics\Books;

use App\Models\Mirror\OdooCompany;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\Unavailable;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * سطورُ الدفتر خلف رقم، بالشروط نفسِها التي جمعته. مفتاحُ الفتح هو `open` في سطر القائمة:
 * `account` (شركةُ المصدر:رقمُ الحساب) أو `section` (قسمٌ أو `kind:<نوع>`)، و`from` (غيابُه = من أوّل قيد)، و`to`،
 * و`cash` = الأطرافُ الأخرى لقيود النقد وحدها.
 *
 * وما لم يكتمل استيرادُه لا يُجمع هنا كما لا يُجمع في القائمة: `state` وسببُه، بلا مبالغ ولا سطور.
 */
final class LedgerEvidence
{
    /**
     * @param  array{account?: ?string, section?: ?string, from?: ?string, to: string, cash?: mixed}  $open
     * @return array{state: string, reason: ?string, notes: list<string>, complete_through: ?string, rows: LengthAwarePaginator<int, array<string, mixed>>, label: string, debit: ?string, credit: ?string, total: ?string}|null null = لا مصدرَ ضمن ما يراه
     *
     * @throws \InvalidArgumentException لمفتاحٍ غيرِ صحيح، أو فترةٍ آخرُها قبل أوّلها
     */
    public static function page(Books $b, array $open, int $page = 1, int $per = Aging::PER_PAGE): ?array
    {
        if ($b->sources->isEmpty()) return null;
        [$account, $section] = [$open['account'] ?? null, $open['section'] ?? null];
        if (($account === null) === ($section === null)) throw new \InvalidArgumentException('حدّد حساباً أو قسماً');
        if ($account !== null && preg_match('/^([0-9a-f-]{36}):(\d{1,18})$/', $account, $m) !== 1) throw new \InvalidArgumentException('حسابٌ غيرُ معروف');
        // حسابٌ في شركةِ مصدرٍ ليست ضمن ما يراه أو لم تعد مربوطة: لا سطورَ له هنا، وليس صفراً
        if ($account !== null && ! $b->sources->contains('id', $m[1])) return null;
        $tax = $section !== null && str_starts_with($section, Tax\RecordedTax::OPEN);
        if ($tax) {
            Tax\RecordedTax::opened($b, (string) $section);
            if (($open['from'] ?? null) === null) throw new \InvalidArgumentException('الضريبةُ المسجَّلةُ لفترة');
        } elseif ($section !== null && str_starts_with($section, 'role:')) {
            if (! isset(Choices\AccountRoles::names()[substr($section, 5)]) || (string) ($open['cash'] ?? '') !== '1') throw new \InvalidArgumentException('قسمٌ غيرُ معروف');
        } elseif ($section !== null && $section !== AccountKinds::UNPLACED) {
            self::kinds($section);
        }

        // نافذةُ القائمة نفسُها: من يومٍ إلى يوم، أو الرصيدُ في نهاية يوم
        $w = ($open['from'] ?? null) === null ? $b->at('books', $open['to']) : $b->during('books', DateRange::of($open['from'], $open['to'], 'days'));
        if (! $tax && ! $b->cash && ! self::besideCash($b, $account, $section, $open)) $w = $b->withCash($w);
        // سطورٌ فيها ضريبةٌ محجوبة، أو من نوعٍ جُمع لأجلها
        if ($w->stop === null && ! $tax && ! str_starts_with((string) $section, 'role:') && Tax\HiddenTax::closes($b, $account, $section === null ? null : ($section === AccountKinds::UNPLACED ? [''] : self::kinds($section)))) $w = Tax\HiddenTax::stopped($w);
        if ($w->stop === null && ($gone = self::gone($b, $account, (string) $section, $open, $w->day())) !== null) $w = new Window($gone[0], $gone[1], $w->range, $w->before, null, [], $w->through, $w->whole, $w->held);
        $out = ['state' => $w->stop ?? 'ok', 'reason' => $w->stop === null ? null : Unavailable::text($w->stop, $w->detail), 'notes' => $w->notes, 'complete_through' => $w->through,
            'label' => self::label($b, $account, $section), 'debit' => null, 'credit' => null, 'total' => null, 'rows' => new LengthAwarePaginator([], 0, $per, $page)];
        if ($w->stop !== null) return $out;
        $open['to'] = $w->day();   // يومٌ لم يصله الاستيرادُ كاملاً خارجَ المجموع هنا كما هو خارجَه في القائمة

        if (str_starts_with((string) $section, 'role:') && Choices\AccountRoles::shown($b, substr((string) $section, 5))['some']) $out['notes'][] = 'ومنها حسابٌ لا يُفصل لك لأن في نوعه ضريبةً محجوبة، فالمجموعُ ينقصه.';
        $all = null;
        $n = $moved = 0;
        $debit = $credit = BigDecimal::zero();
        foreach ($b->sources as $s) {
            $q = Ledger::posted($s)->when($open['from'] ?? null, fn ($q, $d) => $q->where('l.entry_day', '>=', $d))->where('l.entry_day', '<', Ledger::after($open['to']));
            if ($account !== null) {
                if ($m[1] !== (string) $s->id) continue;
                (int) $m[2] === 0 ? $q->whereNull('l.account_odoo_id') : $q->where('l.account_odoo_id', (int) $m[2]);
            } elseif ($tax) {
                Tax\RecordedTax::narrow($b, $s, $q, (string) $section, (string) $open['from'], $open['to']);
            } else {
                self::section($b, $s, $q, (string) $section);
                // وما فُصل في حركة النقد بدوره لا يُعدّ مع نوعه
                if ((string) ($open['cash'] ?? '') === '1' && ! str_starts_with((string) $section, 'role:') && ($apart = array_values(array_intersect(self::withRole($b, $s), $b->ledger->idsOf($s, $section === AccountKinds::UNPLACED ? [] : self::kinds((string) $section))))) !== []) {
                    $moved += count($apart);
                    $q->where(fn ($w) => $w->whereNull('l.account_odoo_id')->orWhereNotIn('l.account_odoo_id', $apart));
                }
            }
            if ((string) ($open['cash'] ?? '') === '1') self::againstCash($b, $s, $q, $open['from'] ?? null, $open['to']);

            $t = (clone $q)->selectRaw('count(*) as n, sum(' . Ledger::exactly('l.debit') . ') as debit, sum(' . Ledger::exactly('l.credit') . ') as credit')->first();
            $n += (int) ($t->n ?? 0);
            $debit = $debit->plus(Ledger::decimal($t->debit ?? null));
            $credit = $credit->plus(Ledger::decimal($t->credit ?? null));
            $q->select(['l.odoo_company_id as source', 'l.odoo_id as line', 'l.move_name as move', 'l.move_type as type', 'l.entry_day as day', 'l.account_odoo_id as account', 'l.partner_odoo_id as partner', 'l.debit', 'l.credit']);
            $all = $all === null ? $q : $all->unionAll($q);
        }
        // رابطٌ من قبل الاعتماد: ما كان هنا صار كلُّه أو بعضُه في سطر دوره
        if ($moved > 0 && $n === 0) return ['state' => Unavailable::LINK_STALE, 'reason' => Unavailable::text(Unavailable::LINK_STALE, 'حساباتُ هذا النوع اعتُمد دورُها، فحركتُها في سطر دورها من «حركة النقد»')] + $out;
        if ($moved > 0) $out['notes'][] = 'حساباتٌ من هذا النوع اعتُمد دورُها ليست هنا: حركتُها في سطر دورها من «حركة النقد».';
        $rows = $all === null ? collect() : DB::query()->fromSub($all, 'u')->orderByDesc('day')->orderByDesc('line')->orderBy('source')->forPage($page, $per)->get();
        $kind = fn (object $r) => $b->ledger->account((string) $r->source, $r->account === null ? null : (int) $r->account)['kind'];
        // اسمُ الطرف على سطر راتبٍ اسمُ موظّف: فمن حُجبت عنه الرواتبُ يرى الاسمَ على سطور الذمم وحدها
        $may = fn (object $r) => $b->people || in_array($kind($r), Aging::SIDES, true);
        $names = $b->names ? Aging::partners($b, $rows->filter($may)->map(fn ($r) => [(string) $r->source, $r->partner])->values()->all()) : [];
        if ($b->names && ! $b->people && $rows->contains(fn ($r) => $r->partner !== null && ! $may($r))) $out['notes'][] = 'اسمُ الطرف يظهر على سطور الذمم وحدها: ما عداها قد يكون راتباً، والرواتبُ محجوبةٌ عن حسابك.';

        return ['debit' => $b->text($debit), 'credit' => $b->text($credit), 'total' => $b->text($debit->minus($credit)),
            'rows' => new LengthAwarePaginator($rows->map(function ($r) use ($b, $names, $may) {
                $a = $b->ledger->account((string) $r->source, $r->account === null ? null : (int) $r->account);

                return ['name' => (string) ($r->move ?: '—'), 'type' => (string) $r->type, 'day' => substr((string) $r->day, 0, 10), 'account' => trim(($a['code'] ?? '') . ' ' . $a['name']),
                    'debit' => $b->text(Ledger::decimal((string) $r->debit)), 'credit' => $b->text(Ledger::decimal((string) $r->credit)), 'party' => $may($r) ? $names["{$r->source}:{$r->partner}"] ?? null : null];
            })->all(), $n, $per, $page)] + $out;
    }

    /**
     * ما كان وراء الرابط ولم يعد يُعرف هكذا: دورٌ أو مجموعةُ ضريبةٍ أو حسابٌ ليس عندنا. فمجموعُه مجهولٌ لا صفر.
     *
     * @param  array<string, mixed>  $open
     * @return array{0: string, 1: ?string}|null
     */
    private static function gone(Books $b, ?string $account, string $section, array $open, string $to): ?array
    {
        if (str_starts_with($section, 'role:')) {
            $x = Choices\AccountRoles::shown($b, substr($section, 5));

            return $x['code'] === null ? null : [$x['code'], $x['why']];
        }
        if (str_starts_with($section, Tax\RecordedTax::OPEN)) return Tax\RecordedTax::gone($b, $section, (string) $open['from'], $to);
        if ($account === null || isset($b->ledger->everyAccount()[$account])) return null;
        [$source, $id] = explode(':', $account, 2);
        $s = $b->sources->firstWhere('id', $source);

        return (int) $id === 0 || ($s !== null && Ledger::posted($s)->where('l.account_odoo_id', (int) $id)->exists()) ? null : [Unavailable::LINK_STALE, 'هذا الحسابُ ليس في الدليل المستورد ولا سطرَ له'];
    }

    private static function section(Books $b, OdooCompany $s, Builder $q, string $section): void
    {
        if ($section === AccountKinds::UNPLACED) {
            $q->where(fn ($w) => $w->whereNull('l.account_odoo_id')->orWhereNotIn('l.account_odoo_id', $b->ledger->placedIds($s)));

            return;
        }
        $q->whereIn('l.account_odoo_id', str_starts_with($section, 'role:') ? self::withRole($b, $s, substr($section, 5)) : $b->ledger->idsOf($s, self::kinds($section)));
    }

    /** حساباتٌ اعتُمد لها هذا الدور، أو أيُّ دور @return list<int> */
    private static function withRole(Books $b, OdooCompany $s, ?string $role = null): array
    {
        $out = [];
        foreach (Choices\AccountRoles::of($b) as $key => $is) {
            [$source, $id] = explode(':', $key) + [1 => '0'];
            if ($source === (string) $s->id && ($role === null || $is === $role)) $out[] = (int) $id;
        }

        return $out;
    }

    /** @return non-empty-list<string> @throws \InvalidArgumentException */
    private static function kinds(string $section): array
    {
        $kinds = str_starts_with($section, 'kind:') ? [substr($section, 5)] : AccountKinds::in($section);
        if ($kinds === [] || ! AccountKinds::known($kinds[0])) throw new \InvalidArgumentException('قسمٌ غيرُ معروف');

        return $kinds;
    }

    /** أسطورُ هذا الرقم ممّا لا يكشف رصيدَ البنوك؟ @param array<string, mixed> $open */
    private static function besideCash(Books $b, ?string $account, ?string $section, array $open): bool
    {
        if ((string) ($open['cash'] ?? '') === '1' || $section === AccountKinds::UNPLACED) return false;
        if ($account === null) return array_diff(self::kinds((string) $section), AccountKinds::besideCash()) === [];
        [$source, $id] = explode(':', $account, 2);

        return ! $b->sources->contains('id', $source) || in_array($b->ledger->account($source, (int) $id ?: null)['kind'], AccountKinds::besideCash(), true);
    }

    /** أيفتح هذا الرابطُ حسابَ نقد؟ نصُّ ما كُتب عنه لا يقرؤه من حُجب عنه رصيدُ البنوك @param array<string, string> $open */
    public static function onCash(array $open): bool
    {
        if (($open['cash'] ?? '') === '1' || in_array($open['section'] ?? '', ['assets', 'kind:' . AccountKinds::CASH], true)) return true;
        [$source, $id] = explode(':', $open['account'] ?? '', 2) + [1 => '0'];

        return $source !== '' && DB::table('odoo_accounts')->where('odoo_company_id', $source)->where('odoo_id', (int) $id)->where('kind', AccountKinds::CASH)->exists();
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
            str_starts_with((string) $section, Tax\RecordedTax::OPEN) => Tax\RecordedTax::heading(Tax\RecordedTax::opened($b, (string) $section)[0]),
            str_starts_with((string) $section, 'role:') => Choices\AccountRoles::names()[substr((string) $section, 5)] ?? (string) $section,
            str_starts_with((string) $section, 'kind:') => AccountKinds::label(substr((string) $section, 5)),
            default => AccountKinds::RESULT[$section][0] ?? AccountKinds::BALANCE[$section] ?? (string) $section,
        };
    }
}
