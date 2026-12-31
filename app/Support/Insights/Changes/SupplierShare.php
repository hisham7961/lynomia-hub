<?php

namespace App\Support\Insights\Changes;

use App\Support\Metrics\Commerce\Coverage;
use App\Support\Metrics\Commerce\PurchaseBook;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\SalesFacts;
use App\Support\Metrics\Unavailable;
use App\Support\Money\Money;
use App\Support\Money\MoneySum;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * **أكثرُ ما نشتريه من مورّدٍ واحد** — نصيبُه من أوامر الشراء المؤكّدة في ثلاثة أشهرٍ كاملة، قبل الضريبة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Insights/Detectors/Concentration.php
 */
final class SupplierShare
{
    public static function least(): int
    {
        return max(5, min(100, (int) setting('changes.supplier_share_pct', '50')));
    }

    public static function rule(): string
    {
        return 'نصيبُ كلِّ مورّد (بفروعه) من أوامر الشراء المؤكّدة في آخر ثلاثة أشهرٍ كاملة، قبل الضريبة. يُلاحظ ما بلغ ' . self::least() . '% أو أكثر، ومعه نصيبُه في الثلاثة التي قبلها.';
    }

    /**
     * ما يلزم كلَّ كاشفِ مشتريات: كتابُها وتغطيتُها، أو الجوابُ حين لا تكفي.
     *
     * @return array{0: PurchaseBook, 1: Coverage}|ChangeAnswer
     */
    public static function open(ChangeScope $s, DateRange $now, DateRange $before): array|ChangeAnswer
    {
        $sources = $s->purchases();
        if ($sources->isEmpty()) return ChangeAnswer::unavailable(Unavailable::NO_SUPPLY, null, $now, $before);
        $book = new PurchaseBook($sources);
        if ($book->currency === null) return ChangeAnswer::unavailable(Unavailable::CURRENCY_UNKNOWN, null, $now, $before);
        $c = Coverage::of($sources, ['purchases'], Unavailable::NO_SUPPLY);
        if (! $c->isOk()) return ChangeAnswer::unknown((string) $c->reason, $now, $before);
        if ($c->asOf < $now->to()) return ChangeAnswer::unavailable(Unavailable::SOURCE_BEHIND, "آخرُ يومٍ مكتمل: {$c->asOf}", $now, $before);
        if ($c->since === null || $c->since > $now->to()) return ChangeAnswer::found([], $now, $before, ['لا أمرَ شراءٍ في هذه الأشهر.'], $c->isWhole() && $c->held === 0);

        return [$book, $c];
    }

    public static function read(ChangeScope $s): ChangeAnswer
    {
        [$now, $before] = ChangeScope::threeMonths();
        $o = self::open($s, $now, $before);
        if ($o instanceof ChangeAnswer) return $o;
        [$book, $c] = $o;
        $judged = $c->isWhole() && $c->held === 0;
        $notes = $c->notes;
        if ($c->since > $now->from()) $notes[] = "أوّلُ يومٍ مستورد {$c->since}، فالأشهرُ تُقرأ منه.";

        $of = $book->byVendor($now);
        [$all, $why] = self::total($book, $of);
        if ($why !== null) return ChangeAnswer::unavailable(Unavailable::MISSING_EXCHANGE_RATE, $why, $now, $before);
        if (! $all->isPositive()) return ChangeAnswer::found([], $now, $before, [...$notes, 'لا مشترياتٍ في هذه الأشهر تُقسم إلى أنصبة.'], $judged);
        $was = $c->since > $before->from() ? [] : $book->byVendor($before);
        [$allWas, $whyWas] = self::total($book, $was);
        $noThen = $c->since > $before->from() ? "المستوردُ يبدأ {$c->since}" : ($whyWas ?? ($allWas->isPositive() ? null : 'لا مشترياتٍ فيها'));

        $top = [];
        foreach ($of as $key => $sum) {
            $pct = self::pct($sum->total()->amount, $all);
            if ($pct->isLessThan(self::least())) continue;
            if ($key === SalesFacts::NONE) $notes[] = "{$pct}% من المشتريات بلا مورّدٍ مسمّىً في أودو.";
            else $top[$key] = [$pct, $sum->total()];
        }
        $names = $book->vendors(array_keys($top));
        $out = [];
        foreach ($top as $key => [$pct, $amount]) {
            $then = $noThen === null ? self::pct(isset($was[$key]) ? $was[$key]->total()->amount : BigDecimal::zero(), $allWas) : null;
            $money = fn (string $l, Money $m) => ['label' => $l, 'type' => 'money', 'value' => $m->toString(), 'currency' => $m->currency];
            $out[] = new Change('supplier_share', (string) $key, "المورّد «{$names[$key]}» وحدَه {$pct}% من مشتريات {$s->name()}",
                "أوامرُ الشراء المؤكّدة بين {$now->from()} و{$now->to()}، قبل الضريبة. " . ($then === null ? "ولا يُعرف نصيبُه في الأشهر الثلاثة التي قبلها: {$noThen}." : "وكان نصيبُه {$then}% في الأشهر الثلاثة التي قبلها."), 'medium', $amount->amount,
                [['label' => 'نصيبُه', 'type' => 'percent', 'value' => (string) $pct], ['label' => 'نصيبُه في الثلاثة التي قبلها', 'type' => 'percent', 'value' => $then === null ? null : (string) $then],
                    $money('ما اشتُري منه', $amount), $money('مشترياتُ الشركة', Money::of($all, $amount->currency))],
                'أوامر الشراء المؤكّدة في أودو', $now, $before);
        }

        return ChangeAnswer::found($out, $now, $before, $notes, $judged);
    }

    /** @param array<string, MoneySum> $of @return array{0: BigDecimal, 1: ?string} المجموعُ، وما ينقصه */
    private static function total(PurchaseBook $book, array $of): array
    {
        $all = BigDecimal::zero();
        foreach ($of as $sum) {
            if (! $sum->isComplete()) return [$all, $sum->missingInWords()];
            $all = $all->plus($sum->total()->amount);
        }

        return [$all, null];
    }

    private static function pct(BigDecimal $part, BigDecimal $all): BigDecimal
    {
        return $part->multipliedBy(100)->dividedBy($all, 1, RoundingMode::HalfUp);
    }
}
