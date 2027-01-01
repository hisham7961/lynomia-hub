<?php

namespace App\Support\Law\Tax;

use Brick\Math\BigDecimal;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Tax/{TaxLedger,OutstandingTax,TaxSettlements}.php
 *
 * **أين تقف ضريبةٌ في كلِّ فترة، ممّا كُتب عنها.** لا يحسب ضريبةً ولا يعرف نسبة. وما لم يُكتب مستحقُّه لا يُقال كم بقي منه:
 * مجهولٌ لا صفر، ولو دُفع منه.
 */
final class TaxStanding
{
    /**
     * @param  list<Claim>  $claims
     * @return list<array{from: string, to: string, due: ?BigDecimal, by: ?string, filed: ?Claim, provisioned: ?BigDecimal, paid: BigDecimal, left: ?BigDecimal, says: list<array{0: string, 1: string}>}> والأحدثُ أوّلاً
     */
    public static function of(array $claims, string $today): array
    {
        $periods = [];
        foreach ($claims as $c) $periods["{$c->from}|{$c->to}"][] = $c;
        krsort($periods);
        $out = [];
        foreach ($periods as $some) {
            $one = fn (string $kind) => array_values(array_filter($some, fn (Claim $c) => $c->kind === $kind));
            [$due, $filed, $provision] = [$one(Claim::DUE)[0] ?? null, $one(Claim::FILED)[0] ?? null, $one(Claim::PROVISIONED)[0] ?? null];
            $paid = self::sum($one(Claim::PAID))->minus(self::sum($one(Claim::REFUNDED)));   // ما رُدَّ لم يعد مدفوعاً
            $left = $due?->amount?->minus($paid);
            $says = [];
            if ($due === null) $says[] = ['note', 'لم يُكتب المستحقّ، فلا يُعرف كم بقي'];
            if ($left?->isPositive()) $says[] = $due->on < $today ? ['bad', "فات موعدُه في {$due->on}"] : ['note', "موعدُه {$due->on}"];
            if ($left?->isNegative()) $says[] = ['bad', 'دُفع أكثرُ من المستحقّ'];
            if ($left?->isZero()) $says[] = ['ok', 'سُدِّد'];
            if ($filed === null) $says[] = ['note', 'لا إقرارَ مكتوباً'];
            elseif ($filed->amount !== null && $due?->amount !== null && ! $filed->amount->isEqualTo($due->amount)) $says[] = ['bad', 'مبلغُ الإقرار غيرُ المستحقّ'];
            $out[] = ['from' => $some[0]->from, 'to' => $some[0]->to, 'due' => $due?->amount, 'by' => $due?->on, 'filed' => $filed, 'provisioned' => $provision?->amount, 'paid' => $paid, 'left' => $left, 'says' => $says];
        }

        return $out;
    }

    /**
     * ما ينبغي أن يقف في حسابات الضريبة آخرَ يوم، ممّا كُتب وحدَه: مستحقُّ كلِّ فترةٍ انتهت (أو مخصَّصُها ما لم يُكتب مستحقّ)
     * ناقصٌ ما دُفع حتى ذلك اليوم. وفترةٌ لا مستحقَّ لها ولا مخصَّصَ تجعله مجهولاً.
     *
     * @param  list<Claim>  $claims
     * @return array{amount: ?BigDecimal, missing: list<string>} الفتراتُ التي ينقصها
     */
    public static function expected(array $claims, string $day): array
    {
        $sum = BigDecimal::zero();
        $missing = $owed = [];
        foreach ($claims as $c) {
            if (in_array($c->kind, Claim::MANY, true)) {
                if ($c->on <= $day) $sum = $c->kind === Claim::PAID ? $sum->minus($c->amount ?? 0) : $sum->plus($c->amount ?? 0);
                if ($c->on > $day) continue;
            }
            if ($c->to > $day) continue;
            $owed["{$c->from} — {$c->to}"][$c->kind] = $c->amount;
        }
        ksort($owed);
        foreach ($owed as $period => $of) {
            $v = $of[Claim::DUE] ?? $of[Claim::PROVISIONED] ?? null;
            if ($v === null) $missing[] = $period;
            else $sum = $sum->plus($v);
        }

        return ['amount' => $missing === [] ? $sum : null, 'missing' => $missing];
    }

    /** @param list<Claim> $of */
    private static function sum(array $of): BigDecimal
    {
        return array_reduce($of, fn (BigDecimal $s, Claim $c) => $s->plus($c->amount ?? 0), BigDecimal::zero());
    }
}
