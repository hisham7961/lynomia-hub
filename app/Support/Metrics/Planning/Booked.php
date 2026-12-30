<?php

namespace App\Support\Metrics\Planning;

use App\Models\Mirror\OdooCompany;
use App\Support\Metrics\Books\AccountKinds;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Ledger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **أيُّ التزامات Hub وصل إلى الدفاتر؟** — ما وصل يُحسب منها وحدَها، وما لم يصل لم يخرج بعدُ من نقدها.
 *
 * أثرُ الالتزام قيدٌ بمبلغه قربَ موعده، وهو واحدٌ من ثلاثة:
 *
 *  - ذمّةُ مورّد، قائمةً أو مسدَّدةً أو سُدّد بعضُها. والمبلغُ مبلغُ القيد كلِّه لا سطرِه: للرواتب سطرٌ لكلِّ موظّف، وللفاتورة سطرٌ لكلِّ دفعة.
 *  - خروجٌ من البنك بلا ذمّة.
 *  - دفعةٌ لمورّدٍ لم تصل فاتورتُها.
 *
 * والمبلغُ بعينه إن اتّحدت العملة، وبفارق 5% إن اختلفت: سعرُ يوم القيد غيرُ سعر اليوم. وقد يُكتب الالتزامُ بلا ضريبته وتصل فاتورتُه بها: فيُقارَن بالقيد كلِّه
 * أوّلاً، ثم بما فيه غيرَ الضريبة.
 *
 * والقربُ من يوم القيد أو استحقاقه، بشرط أن يكون القيدُ أقربَ إلى هذا الموعد من بقيّة مواعيد الالتزام نفسِه: فاتورةُ الشهر الماضي بأجل 30 يوماً تُستحقّ مع
 * تجديد هذا الشهر وليست له. وفاتورةُ مورّدٍ ليست راتباً. وكلُّ قيدٍ أثرٌ لالتزامٍ واحد، والأقربُ أوّلاً. ولا اسمَ في المقارنة: اسمُ الخدمة في Hub غيرُ اسم المورّد في الدفاتر، فيُعرض القيدُ ليتحقّق منه من يقرأ.
 */
final class Booked
{
    public const WITHIN_DAYS = 10;

    private const DRIFT = '0.05';

    /** أعلى ضريبةٍ على فاتورة، لحصر ما يُقرأ وحدَه */
    private const TAX = '1.25';

    /** فاتورةُ التزامٍ سنويّ قد تصدر قبل موعده بنصف سنة */
    private const LOOK_BACK_DAYS = 190;

    /**
     * @param  list<array<string, mixed>>  $items  كما تخرج من `Commitments`
     * @param  array<string, list<int>>  $unmatched  شركةُ المصدر ⇒ سطورُ دفعاتٍ للمورّدين لا فاتورةَ مقابلها
     * @return array<int, array{name: string, day: string}> رقمُ الالتزام في القائمة ⇒ القيدُ الذي هو أثرُه
     */
    public static function traces(Books $b, string $day, array $items, array $unmatched): array
    {
        if ($items === []) return [];
        $at = fn (string $d) => intdiv((int) strtotime($d . ' UTC'), 86400);
        $docs = self::documents($b, $day, $items, $unmatched);
        $pairs = [];
        foreach ($items as $i => $x) {
            $on = $at($x['on']);
            foreach ($docs as $k => $d) {
                if (($by = self::fits($x, $d)) === null) continue;
                $issued = abs($at($d['entry']) - $on);
                if (2 * $issued > 31 * $x['every'] && $x['every'] > 0) continue;
                $apart = min($issued, abs($at($d['due']) - $on));
                if ($apart <= self::WITHIN_DAYS) $pairs[] = [$by, $apart, $x['on'], $k, $i];
            }
        }
        sort($pairs);
        $out = $used = [];
        foreach ($pairs as [, , , $k, $i]) {
            if (isset($used[$k]) || isset($out[$i])) continue;
            $used[$k] = true;
            $out[$i] = ['name' => $docs[$k]['name'], 'day' => $docs[$k]['entry']];
        }

        return $out;
    }

    /** أيُّ مبلغَي القيد ساواه: 0 كلُّه، و1 بلا ضريبته @param array<string, mixed> $x @param array<string, mixed> $d */
    private static function fits(array $x, array $d): ?int
    {
        if ($x['kind'] === 'payroll' && $d['billed']) return null;
        foreach ($d['sums'] as $n => [$amount, $written]) {
            if ($d['currency'] === $x['currency'] ? $written->isEqualTo($x['written']) : $amount->minus($x['amount'])->abs()->isLessThanOrEqualTo($x['amount']->multipliedBy(self::DRIFT))) return $n;
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, list<int>>  $unmatched
     * @return array<string, array{name: string, entry: string, due: string, currency: string, sums: list<array{BigDecimal, BigDecimal}>, billed: bool}> `sums` مبلغُ القيد كلِّه ثم بلا ضريبته، وكلٌّ بعملة الدفاتر ثم بعملة القيد
     */
    private static function documents(Books $b, string $day, array $items, array $unmatched): array
    {
        $from = CarbonImmutable::parse(min(array_column($items, 'on')), 'UTC');
        $near = self::near($items, $b->currency);
        $out = [];
        foreach ($b->ledger->sources as $s) {
            $put = function (array $rows) use (&$out, $s, $b): void {
                $net = self::untaxed($b, $s, $rows);
                foreach ($rows as $r) {
                    $entry = substr((string) $r->entry, 0, 10);
                    $currency = $r->currency === null || $r->written === null ? $b->currency : (string) $r->currency;
                    $sums = [];
                    foreach (array_filter([$r, $net[(int) $r->move] ?? null]) as $v) $sums[] = [$amount = Ledger::decimal($v->amount), $currency === $b->currency ? $amount : Ledger::decimal($v->written)];
                    $out[$s->id . ':' . $r->move] ??= ['name' => (string) ($r->name ?: '—'), 'entry' => $entry, 'due' => $r->due === null ? $entry : substr((string) $r->due, 0, 10), 'currency' => $currency, 'sums' => $sums,
                        'billed' => ! in_array($r->type, [null, 'entry'], true)];
                }
            };
            $moves = fn (array $accounts, int $back, string $up, string $down) => Ledger::posted($s)->whereIn('l.account_odoo_id', $accounts)->where('l.entry_day', '>=', $from->subDays($back)->toDateString())->where('l.entry_day', '<', Ledger::after($day))
                ->groupBy('l.move_odoo_id')->havingRaw($near)->orderBy('l.move_odoo_id')->selectRaw('l.move_odoo_id as move, max(l.move_name) as name, max(l.move_type) as type, min(l.entry_day) as entry, min(coalesce(l.due_day, l.entry_day)) as due, max(l.document_currency) as currency, ' . self::sums($up, $down));
            $owed = $b->ledger->idsOf($s, [AccountKinds::PAYABLE]);
            if ($owed !== []) $put($moves($owed, self::LOOK_BACK_DAYS, 'credit', 'debit')->where('l.credit', '>', 0)->get()->all());
            $cash = $b->ledger->idsOf($s, [AccountKinds::CASH]);
            if ($cash !== []) $put(self::direct($b, $s, $moves($cash, self::WITHIN_DAYS, 'credit', 'debit')->get()->all()));
            $paid = $unmatched[(string) $s->id] ?? [];
            if ($paid !== []) $put($moves($owed, self::WITHIN_DAYS, 'debit', 'credit')->whereIn('l.odoo_id', $paid)->where(fn ($q) => $q->whereNull('l.move_type')->orWhere('l.move_type', 'entry'))->get()->all());
        }

        return $out;
    }

    /** مجموعُ سطور القيد بعملته ثم بعملة الدفاتر */
    private static function sums(string $up, string $down): string
    {
        return 'sum(' . Ledger::exactly("case when l.{$up} > 0 then abs(l.document_amount) else -abs(l.document_amount) end") . ') as written, sum(' . Ledger::exactly("l.{$up} - l.{$down}") . ') as amount';
    }

    /**
     * ما في القيد غيرَ ضريبته: ما قُيّد منه مصروفاً أو تكلفةً أو مقدَّماً أو أصلاً. والضريبةُ في أودو على حسابٍ متداول.
     *
     * @param  list<object>  $rows
     * @return array<int, object>
     */
    private static function untaxed(Books $b, OdooCompany $s, array $rows): array
    {
        $accounts = $b->ledger->idsOf($s, [...AccountKinds::in('cost_of_sales'), ...AccountKinds::in('operating_expenses'), 'asset_prepayments', 'asset_fixed', 'asset_non_current']);
        $out = [];
        if ($accounts !== []) foreach (array_chunk(array_map(fn (object $r) => (int) $r->move, $rows), 500) as $moves) {
            $out += Ledger::posted($s)->where('l.connection_id', $s->connection_id)->whereIn('l.move_odoo_id', $moves)->whereIn('l.account_odoo_id', $accounts)->groupBy('l.move_odoo_id')->orderBy('l.move_odoo_id')
                ->selectRaw('l.move_odoo_id as move, ' . self::sums('debit', 'credit'))->get()->keyBy(fn (object $r) => (int) $r->move)->all();
        }

        return $out;
    }

    /**
     * ما خرج من البنك مباشرةً: بلا سطرِ ذمّة (فذاك سدادُ فاتورتها)، ولا في الحساب الوسيط (فذاك صرفُ دفعةٍ سُجّلت من قبل).
     *
     * @param  list<object>  $rows
     * @return list<object>
     */
    private static function direct(Books $b, OdooCompany $s, array $rows): array
    {
        $not = [...$b->ledger->idsOf($s, [AccountKinds::PAYABLE, AccountKinds::RECEIVABLE]), ...InTransit::accounts($b, $s)];
        if ($rows === [] || $not === []) return $rows;
        $bills = array_fill_keys(DB::table('odoo_ledger_lines')->where('connection_id', $s->connection_id)->where('odoo_company_id', $s->id)->whereNull('removed_at')->whereIn('move_odoo_id', array_map(fn (object $r) => (int) $r->move, $rows))
            ->whereIn('account_odoo_id', $not)->distinct()->pluck('move_odoo_id')->map(fn ($v) => (int) $v)->all(), true);

        return array_values(array_filter($rows, fn (object $r) => ! isset($bills[(int) $r->move])));
    }

    /**
     * شرطٌ يُبقي القيودَ القريبةَ من مبلغٍ مطلوب، فلا تُقرأ ذممُ نصف سنة. والحكمُ بعده في `fits`.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private static function near(array $items, string $currency): string
    {
        $exact = DB::connection()->getDriverName() === 'sqlite' ? fn (BigDecimal $v) => (string) $v->multipliedBy(1000000)->toScale(0, RoundingMode::HalfUp) : fn (BigDecimal $v) => (string) $v->toScale(6, RoundingMode::HalfUp);
        $spans = [];
        foreach ($items as $x) {
            $by = $x['currency'] === $currency ? '0.06' : '0.25';   // بعملةٍ أجنبيّةٍ يُقارَن الأصلُ بالأصل، وسعرُ يوم القيد قد يبعد
            $spans[(string) $x['amount'] . $by] = [$x['amount']->multipliedBy(BigDecimal::one()->minus($by)), $x['amount']->multipliedBy(BigDecimal::one()->plus($by))->multipliedBy(self::TAX)];
        }
        usort($spans, fn (array $a, array $b) => $a[0]->compareTo($b[0]));
        $one = [];
        foreach ($spans as [$low, $high]) {
            $n = count($one) - 1;
            if ($n >= 0 && $low->isLessThanOrEqualTo($one[$n][1])) $one[$n][1] = BigDecimal::max($one[$n][1], $high);
            else $one[] = [$low, $high];
        }

        return '(' . implode(' or ', array_map(fn (array $r) => 'amount between ' . $exact($r[0]) . ' and ' . $exact($r[1]), $one)) . ')';
    }
}
