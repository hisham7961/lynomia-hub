<?php

namespace App\Support\Fabric\Reconcile;

use App\Support\Fabric\FactScope;
use App\Support\Fabric\Identity\Transfers;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * ما يصل إلى الشركة من بيع: ما في التحويلات من دفعاته وما رُدّ منها، وقد ظهر في البنك كلُّه أو لم يظهر؛ وما لم يدخل تحويلاً
 * بعدُ يُتوقَّع بما يبقى منه بعد رسمه. وما رُدّ ولم يُخصم في تحويلٍ لا يزال عليه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/OneSale.php (`paidOut`)
 */
final class PaidOut
{
    public function __construct(private readonly PayoutAtBank $bank) {}

    /** @param array<string, string> $names أسماءُ المصادر */
    public function of(string $company, Paid $paid, array $names): Word
    {
        $charges = array_values(array_filter($paid->heard, static fn (stdClass $one): bool => $one->state !== 'authorised'));
        if ($charges === []) return new Word(Word::NONE);
        $lines = $this->lines($company, $charges, $paid->refunds);
        $whole = $this->named($company, array_values(array_filter($charges, static fn (stdClass $one): bool => ! isset($lines["charge|{$one->connect_source_id}|{$one->key}"]))));
        $owed = [];
        foreach (array_unique([...array_column($charges, 'currency'), ...array_column($paid->refunds, 'currency')]) as $currency) $owed[$currency] = $paid->givenBack((string) $currency);

        [$amounts, $payouts, $isAll] = [[], [], true];
        foreach ($charges as $one) {
            $its = $lines["charge|{$one->connect_source_id}|{$one->key}"] ?? [];
            $payout = $its === [] ? $whole["{$one->connect_source_id}|{$one->payout_key}"] ?? null : null;
            foreach ($its as $line) $payouts["source:{$line->connect_source_id}|" . Transfers::PAYOUT . $line->payout] = true;
            if ($payout !== null) $payouts["source:{$payout->connect_source_id}|" . Transfers::PAYOUT . $payout->key] = true;
            if ($its === []) {
                $isAll = $isAll && $payout !== null;
                $amounts[] = $payout !== null && $payout->currency !== $one->currency ? [null, null] : [$one->currency, self::net($one)];

                continue;
            }
            foreach ($its as $line) $amounts[] = [$line->currency, self::kept($line)];
            // سطرٌ خُصم منه ما رُدّ، لا سطرٌ وحدَه للمردود
            $captured = Paid::amountIn($one, (string) $one->currency);
            $inIts = array_filter($its, static fn (stdClass $line): bool => $line->currency === $one->currency);
            if ($captured !== null && count($inIts) === count($its)) {
                $taken = $captured->minus(array_reduce($its, static fn (BigDecimal $sum, stdClass $line): BigDecimal => $sum->plus((string) $line->amount), BigDecimal::zero()));
                if ($taken->isPositive()) $owed[$one->currency] = $owed[$one->currency]->minus($taken);
            }
        }
        foreach ($lines as $of => $its) if (! str_starts_with($of, 'charge|')) foreach ($its as $line) {
            $payouts["source:{$line->connect_source_id}|" . Transfers::PAYOUT . $line->payout] = true;
            $amounts[] = [$line->currency, self::kept($line)];
            if (str_starts_with($of, 'refund|') && isset($owed[$line->currency])) $owed[$line->currency] = $owed[$line->currency]->minus(BigDecimal::of((string) $line->amount)->abs());
        }
        foreach ($owed as $currency => $left) {
            if (! $left->isPositive()) continue;
            $isAll = false;
            // خُصم بعملةٍ غير التي يصل بها: لا يُعرف كم بقي
            $amounts[] = in_array($currency, array_column($amounts, 0), true) ? [(string) $currency, $left->negated()] : [null, null];
        }
        $isSeen = $isAll && $payouts !== [] && ! in_array(false, $this->bank->hasArrived($company, array_keys($payouts)), true);

        return Word::of($isSeen ? Word::SEEN : Word::EXPECTED, $amounts, array_values(array_unique(array_map(static fn (stdClass $one): string => $names[(string) $one->connect_source_id] ?? '', $charges))));
    }

    /**
     * ما ذكرته التحويلاتُ القائمةُ من هذه الدفعات وما رُدّ منها وما اعتُرض عليه.
     *
     * @param  non-empty-list<stdClass>  $charges
     * @param  list<stdClass>  $refunds
     * @return array<string, list<stdClass>> `النوع|المصدر|المفتاح`
     */
    private function lines(string $company, array $charges, array $refunds): array
    {
        $of = [];
        foreach ($charges as $one) $of['charge'][(string) $one->connect_source_id][] = (string) $one->key;
        foreach ($refunds as $one) $of['refund'][(string) $one->connect_source_id][] = (string) $one->key;
        foreach ($of['charge'] as $source => $keys) {
            $its = FactScope::forCompany('disputes', $company)->where('fabric_disputes.connect_source_id', $source)->whereIn('fabric_disputes.charge_key', $keys)->orderBy('fabric_disputes.id')->pluck('fabric_disputes.key')->map('strval')->all();
            if ($its !== []) $of['dispute'][$source] = $its;
        }
        $said = [];
        foreach ($of as $kind => $sources) foreach ($sources as $source => $keys) {
            $rows = DB::table('fabric_payout_items as i')->join('fabric_payouts as p', 'p.id', '=', 'i.parent_id')->where('i.company_id', $company)->where('p.company_id', $company)->where('i.connect_source_id', $source)->where('i.kind', $kind)->whereIn('i.for_key', $keys)
                ->whereNull('p.gone_at')->whereNotIn('p.state', ['failed', 'cancelled'])->orderBy('i.id')->get(['i.connect_source_id', 'i.for_key', 'i.amount', 'i.fee', 'i.currency', 'p.key as payout']);
            foreach ($rows as $row) $said["{$kind}|{$source}|{$row->for_key}"][] = $row;
        }

        return $said;
    }

    /** @param list<stdClass> $charges @return array<string, stdClass> التحويلاتُ التي تسمّيها دفعاتُها */
    private function named(string $company, array $charges): array
    {
        $by = $its = [];
        foreach ($charges as $one) if ($one->payout_key !== null) $by[(string) $one->connect_source_id][] = (string) $one->payout_key;
        foreach ($by as $source => $keys) {
            foreach (FactScope::forCompany('payouts', $company)->where('fabric_payouts.connect_source_id', $source)->whereIn('fabric_payouts.key', array_unique($keys))->whereNotIn('fabric_payouts.state', ['failed', 'cancelled'])
                ->get(['fabric_payouts.connect_source_id', 'fabric_payouts.key', 'fabric_payouts.currency']) as $row) $its["{$source}|{$row->key}"] = $row;
        }

        return $its;
    }

    /** ما يبقى من دفعةٍ بعد رسمها. null = رسمُها غيرُ معروف */
    private static function net(stdClass $one): ?BigDecimal
    {
        if ($one->net !== null) return BigDecimal::of((string) $one->net);
        $captured = Paid::amountIn($one, (string) $one->currency);

        return $captured === null || $one->fee === null ? null : $captured->minus((string) $one->fee)->minus((string) ($one->fee_tax ?? '0'));
    }

    private static function kept(stdClass $line): BigDecimal
    {
        return BigDecimal::of((string) $line->amount)->minus((string) ($line->fee ?? '0'));
    }
}
