<?php

namespace App\Support\Insights\Changes;

use App\Models\User;
use App\Support\Metrics\Commerce\PurchaseBook;
use App\Support\Metrics\DateRange;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\MissingExchangeRateException;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * **نشتري الصنفَ نفسَه من المورّد نفسِه بأغلى** — متوسّطُ ما دُفع للوحدة في ثلاثة أشهرٍ مقابل الثلاثة التي قبلها.
 *
 *  - المورّدُ والصنفُ معاً: متوسّطُ أسعار مورّدٍ يرتفع إن اشترينا أكثرَ من صنفه الغالي ولم يتغيّر سعر.
 *  - والوحدةُ واحدة، والعملةُ واحدة: ما لا تُحوَّل وحدتُه لا يُقارن.
 *  - والترتيبُ بما كلّفه الارتفاعُ لا بنسبته: ١١٪ على صنفٍ أساسيٍّ أثقلُ من ٤٠٪ على ما يُشترى مرّتين في السنة.
 *  - ويُقال «ما ندفعه ارتفع» لا «رفع المورّدُ سعرَه»: خصمٌ زال أو عبوةٌ تغيّرت يفعلان ذلك.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Insights/Detectors/SupplierPriceIncrease.php
 */
final class SupplierPrice
{
    private const MOST = 5;

    /** ارتفاعٌ عاجل (٪) */
    public const URGENT = 25;

    public static function least(): int
    {
        return max(1, min(100, (int) setting('changes.supplier_price_pct', '10')));
    }

    public static function rule(): string
    {
        return 'متوسّطُ ما دُفع لوحدة الصنف الواحد من المورّد الواحد، في آخر ثلاثة أشهرٍ كاملة مقابل الثلاثة التي قبلها. يُلاحظ ما ارتفع ' . self::least() . '% أو أكثر، والأكثرُ كلفةً أوّلاً.';
    }

    public static function read(ChangeScope $s): ChangeAnswer
    {
        [$now, $before] = ChangeScope::threeMonths();
        $o = SupplierShare::open($s, $now, $before);
        if ($o instanceof ChangeAnswer) return $o;
        [$book, $c] = $o;
        if ($c->since > $before->to()) return ChangeAnswer::unknown("المستوردُ يبدأ {$c->since}، فلا سعرَ قبله يُقارن به", $now, $before, $c->notes);
        $notes = $c->notes;
        [$is, $was] = [$book->prices($now), $book->prices($before)];
        $mixed = array_flip([...$is['mixed'], ...$was['mixed']]);
        if (($n = count(array_intersect_key($mixed, $is['pairs'] + array_flip($is['mixed'])))) > 0) $notes[] = "أصنافٌ اشتُريت بوحدتين لا معاملَ بينهما في أودو، فلم تُقارن أسعارُها. عددُها {$n}.";

        $up = [];
        foreach (array_diff_key(array_intersect_key($is['pairs'], $was['pairs']), $mixed) as $key => $x) {
            $old = $was['pairs'][$key]['price'];
            if (! $old->isPositive()) continue;
            $more = $x['price']->minus($old);
            $pct = $more->multipliedBy(100)->dividedBy($old, 1, RoundingMode::HalfUp);
            if ($pct->isLessThan(self::least())) continue;
            $up[$key] = ['pct' => $pct, 'old' => $old, 'extra' => Money::of($more->multipliedBy($x['quantity']), $x['currency'])] + $x;
        }
        $rates = new CurrencyConverter(new HubExchangeRates());
        $worth = [];
        foreach ($up as $key => $x) {
            try {
                $worth[$key] = $rates->convert($x['extra'], (string) $book->currency, $now->to())->amount;
            } catch (MissingExchangeRateException) {
                $worth[$key] = BigDecimal::zero();
                $notes[] = 'ارتفاعٌ بعملة ' . $x['currency'] . ' لا سعرَ صرفٍ لها، فوُضع آخرَ الترتيب.';
            }
        }
        uksort($up, fn ($a, $b) => $worth[$b]->compareTo($worth[$a]) ?: strcmp((string) $a, (string) $b));
        if (($rest = count($up) - self::MOST) > 0) $notes[] = "وأصنافٌ أخرى ارتفعت وكلّفت أقلّ. عددُها {$rest}.";
        $up = array_slice($up, 0, self::MOST, true);

        $ids = array_map(fn ($k) => explode(':', (string) $k), array_keys($up));
        $vendors = $book->vendors(array_map(fn (array $i) => "{$i[0]}:{$i[1]}", $ids));
        $products = $book->products(array_map(fn (array $i) => "{$i[0]}:{$i[2]}", $ids));
        $out = [];
        foreach ($up as $key => $x) {
            [$conn, $vendor, $product] = explode(':', (string) $key);
            $out[] = self::told($s, (string) $key, $vendors["{$conn}:{$vendor}"], $products["{$conn}:{$product}"], $x, $worth[$key], $now, $before);
        }

        return ChangeAnswer::found($out, $now, $before, $notes, $c->isWhole() && $c->held === 0);
    }

    /**
     * بنودُ الشراء خلف ملاحظةِ مورّد: لصنفه وحدَه إن كانت عن سعره، والفترتان معاً ليُرى أين تغيّر. وnull لما ليس عن مورّد.
     *
     * @param  array<string, mixed>  $change  من `ChangeScreen`
     * @return LengthAwarePaginator<int, array{order: string, day: string, item: string, quantity: string, unit: ?string, price: ?string, amount: string, currency: string}>|null
     */
    public static function behind(User $u, string $companyId, array $change, int $page): ?LengthAwarePaginator
    {
        if (ChangeCatalogue::group((string) $change['what']) !== 'purchases') return null;
        $id = explode(':', (string) $change['of']);
        $price = $change['what'] === 'supplier_price';
        $range = DateRange::of(($price ? $change['against'] : $change['period'])['from'], $change['period']['to'], 'days');

        return (new PurchaseBook(ChangeScope::for($u, $companyId)->purchases()))->lines($range, $id[0], (int) $id[1], $price ? (int) $id[2] : null, $page);
    }

    /** @param array{pct: BigDecimal, old: BigDecimal, extra: Money, price: BigDecimal, quantity: BigDecimal, currency: string, paid: BigDecimal} $x */
    private static function told(ChangeScope $s, string $key, string $vendor, string $product, array $x, BigDecimal $worth, DateRange $now, DateRange $before): Change
    {
        $money = fn (string $l, BigDecimal $v) => ['label' => $l, 'type' => 'money', 'value' => Money::of($v, $x['currency'])->toString(), 'currency' => $x['currency']];

        return new Change('supplier_price', $key, "ما تدفعه {$s->name()} لشراء «{$product}» من «{$vendor}» ارتفع {$x['pct']}%",
            "متوسّطُ سعر الوحدة في أوامر الشراء المؤكّدة بين {$now->from()} و{$now->to()} مقابل ما بين {$before->from()} و{$before->to()}، قبل الضريبة. لا يقول الأمرُ لماذا: قد يكون خصمَ كميّةٍ زال، أو عبوةً أخرى، أو سعراً رُفع.",
            $x['pct']->isGreaterThanOrEqualTo(self::URGENT) ? 'high' : 'medium', $worth,
            [$money('سعر الوحدة', $x['price']), $money('سعرها في الثلاثة التي قبلها', $x['old']), ['label' => 'الارتفاع', 'type' => 'percent', 'value' => (string) $x['pct']],
                ['label' => 'الكميّة بوحدة الصنف', 'type' => 'number', 'value' => PurchaseBook::plain($x['quantity'])], $money('ما كلّفه الارتفاع', $x['extra']->amount)],
            'أوامر الشراء المؤكّدة في أودو', $now, $before);
    }
}
