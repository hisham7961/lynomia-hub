<?php

namespace App\Support\Fabric\Reconcile;

use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\FactScope;
use Illuminate\Database\Query\Builder;

/** تحويلاتُ مزوّدي الدفع بأيّامها. كلُّ حالةٍ هنا لتحويلٍ أو حركةٍ بعينها، ولا حالةَ ليوم */
abstract class OfPayouts implements Compares
{
    use AsksWhatWasCleared;

    protected const PAGE = 500;

    /** كم يسبق التحويلُ أو دفعاتُه ما بعده */
    protected const BEFORE = 30;

    private const READS = ['id', 'connect_source_id', 'key', 'state', 'made_on', 'expected_on', 'arrived_on', 'amount', 'currency', 'gross', 'fees', 'refunds', 'held_back', 'released', 'other', 'reference', 'on_day'];

    protected function payouts(string $company): Builder
    {
        return FactScope::forCompany('payouts', $company)->select(array_map(static fn (string $one): string => "fabric_payouts.{$one}", self::READS));
    }

    protected function in(string $company, Span $days): Builder
    {
        return $this->payouts($company)->where('fabric_payouts.on_day', '>=', $days->from->toDateString())->where('fabric_payouts.on_day', '<=', $days->to->toDateString());
    }

    public function over(string $company, Span $days, array $cases): array
    {
        $said = $by = [];
        foreach ($cases as $case) $by[$case->about][$case->connect_source_id][$case->about_key][] = $case->id;
        foreach ($by as $set => $sources) foreach ($sources as $source => $keys) foreach (array_chunk(array_map('strval', array_keys($keys)), self::PAGE) as $some) {
            $on = FactScope::forCompany($set, $company)->where("fabric_{$set}.connect_source_id", $source)->whereIn("fabric_{$set}.key", $some)->pluck("fabric_{$set}.on_day", "fabric_{$set}.key");
            foreach ($some as $key) foreach ($keys[$key] as $id) {
                $day = $on->has($key) ? substr((string) $on[$key], 0, 10) : null;
                $isHere = $day !== null && $day >= $days->from->toDateString() && $day <= $days->to->toDateString();
                $said[$id] = match (true) {
                    $day === null => 'gone',
                    ! $isHere => $day,
                    // حركةٌ صار تحويلُها معروفاً
                    $set === 'movements' => 'agreed',
                    default => 'gone',
                };
            }
        }

        return $said;
    }

    public function waiting(string $company, string $source, string $day, string $currency): array
    {
        return [];
    }

    protected static function day(?string $day): ?string
    {
        return $day === null ? null : substr($day, 0, 10);
    }
}
