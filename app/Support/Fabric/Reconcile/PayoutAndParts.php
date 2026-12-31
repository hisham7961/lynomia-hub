<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\Fabric\ReconciliationCase;
use App\Support\Fabric\Contracts\Span;
use App\Support\Metrics\SalesFacts;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * ما تقوله دفعاتُ التحويل عن نفسها بعد ما خُصم منها، بجانب ما حُوّل. والطريقُ بينهما يُقال: رسومٌ، وما رُدّ، وما احتُجز،
 * وما لا تُعرف دفعتُه هنا.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/WhatDiffers.php (`paymentsInAPayout`)
 */
final class PayoutAndParts extends OfPayouts
{
    /** ما يُذكر في الطريق من أنواع المكوّنات */
    private const WAY = ['fee' => 'fee', 'commission' => 'fee', 'refund' => 'given_back', 'dispute' => 'given_back', 'reserve' => 'reserve', 'release' => 'reserve', 'charge' => 'not_here', 'cod' => 'not_here'];

    public function kind(): string
    {
        return ReconciliationCase::PAYOUT_PARTS;
    }

    public function applies(string $company): bool
    {
        return HowFar::telling($company, 'payouts') !== [];
    }

    public function waitsFor(): string
    {
        return HowFar::PAYMENTS;
    }

    public function found(string $company, Span $days): array
    {
        $this->cleared = $found = [];
        $rows = $this->in($company, $days)->whereNotIn('fabric_payouts.state', ['failed', 'cancelled', 'planned'])->lazyById(self::PAGE, 'fabric_payouts.id', 'id');
        foreach ($rows->chunk(self::PAGE) as $some) {
            $these = $some->values()->all();
            $ids = array_map(static fn (stdClass $one): int => (int) $one->id, $these);
            $lines = $this->lines($company, $ids);
            $named = $this->charges($company, array_values(array_diff($ids, array_keys($lines))));
            $had = Cases::had($company, $this->kind(), 'payouts', array_map(static fn (stdClass $one): array => [(string) $one->connect_source_id, (string) $one->key], $these));
            foreach ($these as $payout) {
                $id = (int) $payout->id;
                $one = isset($lines[$id]) ? self::byLines($payout, $lines[$id]) : (isset($named[$id]) ? self::byCharges($payout, $named[$id]) : null);
                $was = $had["{$payout->connect_source_id}|{$payout->key}"] ?? null;
                if ($one !== null && ($was !== null || ! $one->isEven()) && ($was === true || ! $this->isCleared($company, ['charges', 'refunds', 'disputes'], $one->day, self::BEFORE))) $found[] = $one;
            }
        }

        return $found;
    }

    /** المكوّناتُ كما ذكرها التحويل، وما يُعرف منها هنا فبقوله هو عن نفسه @param list<stdClass> $lines */
    private static function byLines(stdClass $payout, array $lines): Found
    {
        $zero = BigDecimal::zero();
        [$gross, $expected, $way] = [$zero, $zero, []];
        $many = $facts = $notHere = 0;
        $limit = null;
        foreach ($lines as $line) {
            $many += (int) $line->many;
            if ($line->currency !== $payout->currency) {
                $limit = 'two_currencies';

                continue;
            }
            $amount = SalesFacts::exact($line->is_here ? $line->own : $line->amount);
            if ((int) $line->blind > 0) $limit = 'two_currencies';
            $fee = SalesFacts::exact($line->fee);
            $expected = $expected->plus($amount)->minus($fee);
            if ($line->is_here) $facts += (int) $line->many;
            $code = self::WAY[$line->kind] ?? 'other';
            if ($line->is_here && $line->kind === 'charge') $gross = $gross->plus($amount);
            else $way[$code] = ($way[$code] ?? $zero)->plus($amount);
            if (! $line->is_here && in_array($line->kind, ['charge', 'cod'], true)) $notHere += (int) $line->many;
            $way['fee'] = ($way['fee'] ?? $zero)->minus($fee);
        }

        return self::one($payout, $gross, $expected, $way, $facts, $limit ?? ($notHere > 0 ? 'payments_not_here' : null), ['lines' => $many, 'not_here' => $notHere]);
    }

    /** بلا مكوّنات: الدفعاتُ التي تسمّي التحويل، وما يقوله التحويلُ عمّا خُصم */
    private static function byCharges(stdClass $payout, stdClass $its): Found
    {
        $of = static fn (?string $said): BigDecimal => BigDecimal::of($said ?? 0);
        $gross = SalesFacts::exact($its->gross);
        $way = [
            'fee' => ($payout->fees !== null ? $of($payout->fees)->abs() : SalesFacts::exact($its->fee))->negated(), 'given_back' => $of($payout->refunds)->abs()->negated(),
            'reserve' => $of($payout->released)->abs()->minus($of($payout->held_back)->abs()), 'other' => $of($payout->other),
        ];
        $limit = (int) $its->blind > 0 ? 'two_currencies' : ($payout->fees === null && (int) $its->fee_unknown > 0 ? 'fee_unknown' : null);

        return self::one($payout, $gross, BigDecimal::sum($gross, ...array_values($way)), $way, (int) $its->many, $limit, []);
    }

    /**
     * @param  array<string, BigDecimal>  $way  بإشارته: ما نقص سالب
     * @param  ?string  $limit  لماذا لا يُحكم لو لم يتّفقا
     * @param  array<string, int>  $evidence
     */
    private static function one(stdClass $payout, BigDecimal $gross, BigDecimal $expected, array $way, int $facts, ?string $limit, array $evidence): Found
    {
        $amount = BigDecimal::of((string) $payout->amount);
        $told = [];
        foreach ($way as $code => $part) if (! $part->isZero()) $told[] = ['code' => $code, 'amount' => (string) $part->toScale(6)];

        return new Found('payouts', (string) $payout->connect_source_id, (string) $payout->key, (string) $payout->currency, (string) self::day($payout->on_day), $expected, $amount,
            evidence: array_filter(['said' => $payout->state, 'gross' => (string) $gross->toScale(6), 'way' => $told, ...$evidence]), counted: max(1, $facts), blind: $expected->isEqualTo($amount) ? null : $limit);
    }

    /**
     * مكوّناتُ كلِّ تحويلٍ مجموعةً بنوعها، ما عُرفت حقيقتُه هنا وما لم تُعرف. الدفعةُ التي ذُكرت في سطرين مرّة.
     *
     * @param  list<int>  $ids
     * @return array<int, list<stdClass>>
     */
    private function lines(string $company, array $ids): array
    {
        $lines = DB::table('fabric_payout_items as i')->where('i.company_id', $company)->whereIn('i.parent_id', $ids)->groupBy('i.parent_id', 'i.connect_source_id', 'i.kind', 'i.for_key', 'i.currency')
            ->selectRaw('i.parent_id, i.connect_source_id, i.kind, i.for_key, i.currency, count(*) as many, sum(' . SalesFacts::summable('i.amount') . ') as amount, sum(' . SalesFacts::summable('coalesce(i.fee, 0)') . ') as fee');
        // قولُ الشيء عن نفسه بإشارة سطره: ردٌّ أُلغي يعود موجباً
        $signed = static fn (string $of): string => "when {$of}.id is not null then case when {$of}.currency = l.currency then case when l.amount < 0 then -{$of}.amount else {$of}.amount end end";
        $own = 'case when c.id is not null then case when c.currency = l.currency then coalesce(nullif(c.captured, 0), c.amount) end ' . $signed('r') . ' ' . $signed('d') . ' end';
        $isHere = 'case when c.id is not null or r.id is not null or d.id is not null then 1 else 0 end';
        $is = static fn (string $as, string $kind): \Closure => static function (JoinClause $on) use ($as, $kind, $company): void {
            $on->on("{$as}.connect_source_id", '=', 'l.connect_source_id')->on("{$as}.key", '=', 'l.for_key')->where("{$as}.company_id", $company)->whereNull("{$as}.gone_at")->where('l.kind', $kind);
            if ($as === 'c') $on->where(static fn ($w) => $w->whereNull('c.is_test')->orWhere('c.is_test', false));
        };
        $each = DB::query()->fromSub($lines, 'l')->leftJoin('fabric_charges as c', $is('c', 'charge'))->leftJoin('fabric_refunds as r', $is('r', 'refund'))->leftJoin('fabric_disputes as d', $is('d', 'dispute'))
            ->selectRaw("l.parent_id, l.kind, l.currency, l.many, l.amount, l.fee, {$isHere} as is_here, {$own} as own");
        $rows = DB::query()->fromSub($each, 'e')->groupBy('e.parent_id', 'e.kind', 'e.currency', 'e.is_here')->orderBy('e.parent_id')->orderBy('e.kind')->orderBy('e.currency')->orderBy('e.is_here')
            ->selectRaw('e.parent_id, e.kind, e.currency, e.is_here, sum(e.many) as many, sum(e.amount) as amount, sum(e.fee) as fee, sum(' . SalesFacts::summable('e.own') . ') as own, sum(case when e.is_here = 1 and e.own is null then 1 else 0 end) as blind')->get();
        $its = [];
        foreach ($rows as $row) $its[(int) $row->parent_id][] = $row;

        return $its;
    }

    /** @param list<int> $ids @return array<int, stdClass> الدفعاتُ التي تسمّي تحويلاً لم يذكر مكوّناته */
    private function charges(string $company, array $ids): array
    {
        if ($ids === []) return [];
        $gross = 'case when c.currency = p.currency then coalesce(nullif(c.captured, 0), c.amount) end';

        return DB::table('fabric_payouts as p')->join('fabric_charges as c', static fn (JoinClause $on) => $on->on('c.connect_source_id', '=', 'p.connect_source_id')->on('c.payout_key', '=', 'p.key')->on('c.company_id', '=', 'p.company_id'))
            ->where('p.company_id', $company)->whereIn('p.id', $ids)->whereNull('c.gone_at')->where(static fn (Builder $w) => $w->whereNull('c.is_test')->orWhere('c.is_test', false))->groupBy('p.id')
            ->selectRaw('p.id, count(*) as many, sum(' . SalesFacts::summable($gross) . ') as gross, sum(' . SalesFacts::summable('coalesce(c.fee, 0) + coalesce(c.fee_tax, 0)') . ") as fee, sum(case when ({$gross}) is null then 1 else 0 end) as blind, sum(case when c.fee is null then 1 else 0 end) as fee_unknown")
            ->get()->mapWithKeys(static fn (stdClass $row): array => [(int) $row->id => $row])->all();
    }
}
