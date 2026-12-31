<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\Fabric\ReconciliationCase;
use App\Support\Money\CurrencyCode;
use App\Support\Platform\BusinessDate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * ما معنى طرفين جنباً إلى جنب: يتّفقان، أو يُعرف ما يفسّر الفرق، أو لم يفت موعدُه، أو لا يتّفقان، أو لا يُحكم لأنّ أحدَهما
 * لم يُقرأ إلى هناك أو لا يقول ما يكفي. الأيّامُ التي احتاجها هذا المصدرُ من قبلُ وحدَها تقول «تأخّر»، وما قُرئ كاملاً
 * وحدَه يقول «لم يصل». ويُترك من الفرق أصغرُ قطعةٍ في العملة لا أكثر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/Judgement.php (بلا حدودٍ يعتمدها شخص)
 */
final class Judgement
{
    public function __construct(private readonly HowFar $howFar) {}

    /**
     * @param  ?string  $due  آخرُ يومٍ يُنتظر فيه
     * @return array{state: ?string, reason: string, difference: string, limits: list<string>} الحالةُ null = يتّفقان
     */
    public function of(string $company, Found $one, string $waitsFor, ?string $due): array
    {
        $difference = ($one->expected ?? BigDecimal::zero())->minus($one->observed ?? BigDecimal::zero());
        [$state, $reason, $limits] = $this->said($company, $one, $waitsFor, $due, $difference, BigDecimal::ofUnscaledValue(1, CurrencyCode::decimals($one->currency)));

        return ['state' => $state, 'reason' => $reason, 'difference' => (string) $difference->toScale(6, RoundingMode::HALF_UP), 'limits' => $limits];
    }

    /** @return array{0: ?string, 1: string, 2: list<string>} */
    private function said(string $company, Found $one, string $waitsFor, ?string $due, BigDecimal $difference, BigDecimal $coin): array
    {
        if ($one->blind !== null) return [ReconciliationCase::OPEN, 'not_enough_evidence', [$one->blind]];
        if ($difference->abs()->isLessThanOrEqualTo($coin)) return [null, 'agreed', []];
        if ($one->parts !== []) {
            $known = array_reduce($one->parts, static fn (BigDecimal $sum, array $part): BigDecimal => $sum->plus($part['amount']), BigDecimal::zero());
            if ($difference->minus($known)->abs()->isLessThanOrEqualTo($coin)) {
                $parts = $one->parts;
                usort($parts, static fn (array $a, array $b): int => $b['amount']->abs()->compareTo($a['amount']->abs()));

                return [ReconciliationCase::EXPLAINED, $parts[0]['code'], []];
            }
        }
        if (! $one->waits) return [ReconciliationCase::OPEN, 'discrepancy', []];
        if ($due === null) return [ReconciliationCase::OPEN, 'not_enough_evidence', ['usual_days_unknown']];
        if (BusinessDate::today() <= $due) return [ReconciliationCase::EXPLAINED, $one->observed === null ? 'timing' : 'split', []];
        $limit = $this->howFar->limit($company, $waitsFor, $one->day, $due);

        return $limit === null ? [ReconciliationCase::OPEN, 'discrepancy', []] : [ReconciliationCase::OPEN, 'not_enough_evidence', [$limit]];
    }
}
