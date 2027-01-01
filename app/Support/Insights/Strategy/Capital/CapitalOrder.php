<?php

namespace App\Support\Insights\Strategy\Capital;

use App\Models\Strategy\CapitalOption;
use App\Support\Group\GroupRates;
use App\Support\Money\CurrencyCode;
use App\Support\Money\MissingExchangeRateException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Group/{CapitalScore,CapitalBeside}.php
 *
 * **ترتيبُ خياراتٍ من شركاتٍ عدّة**: بكم سنةً يعود ما وُضع، من رقمين كتبهما صاحبُ الخيار. نسبةٌ لا تتبع العملة، فلا يلزم
 * الترتيبَ سعرُ صرف. وما لا يُعرف عائدُه لا رتبةَ له، ولا يُحسب صفراً. ولا وزنَ يختاره النظام.
 *
 * يُعطى ما يراه القارئُ وحدَه: ما لا يراه لا يمسّ رتبةً ولا مجموعاً ولا يُذكر.
 */
final class CapitalOrder
{
    /**
     * @param  Collection<int, object>  $options خياراتُ رأس المال
     * @return array{rows: list<array{option: CapitalOption, rank: ?int, years: ?string, need: ?string, why: ?string, fits: ?bool}>, total: ?string, missing: list<string>, left: ?string}
     */
    public static function of(Collection $options, string $currency, ?BigDecimal $available, string $day, ?GroupRates $rates = null): array
    {
        $rates ??= new GroupRates();
        $decimals = CurrencyCode::decimals($currency);
        $rows = $missing = [];
        foreach ($options as $o) {
            if (! $o instanceof CapitalOption) continue;
            $years = null;
            $why = null;
            if ($o->yearly_return === null) $why = 'لم يُكتب كم يعود في السنة';
            elseif (BigDecimal::of($o->need)->isZero()) $years = BigDecimal::zero();
            elseif (BigDecimal::of($o->yearly_return)->isZero()) $why = 'لا يعود منه شيء، كما كُتب';
            else $years = BigDecimal::of($o->need)->dividedBy($o->yearly_return, 6, RoundingMode::HalfUp);
            try {
                $need = BigDecimal::of($o->need)->multipliedBy($rates->on($o->currency, $currency, $day))->toScale($decimals, RoundingMode::HalfUp);
            } catch (MissingExchangeRateException) {
                $need = null;
                $missing[$o->currency] = "لا سعرَ مسجَّلاً من {$o->currency} إلى {$currency} ليوم {$day}";
            }
            $rows[] = ['option' => $o, 'years' => $years, 'need' => $need, 'why' => $why];
        }
        usort($rows, fn (array $a, array $b) => [$a['years'] === null, 0] <=> [$b['years'] === null, 0] ?: ($a['years'] !== null && $b['years'] !== null ? $a['years']->compareTo($b['years']) : 0) ?: strcmp($a['option']->title, $b['option']->title) ?: strcmp((string) $a['option']->id, (string) $b['option']->id));
        $total = BigDecimal::zero();
        $left = $available;
        $out = [];
        $rank = $n = 0;
        $last = null;
        foreach ($rows as $r) {
            $n++;
            if ($r['years'] !== null && ($last === null || ! $r['years']->isEqualTo($last))) $rank = $n;   // المتساويان رتبةٌ واحدة
            $last = $r['years'];
            $fits = null;
            // ما لا رتبةَ له لا يأخذ من المتاح قبل غيره، وما لا يُعرف مبلغُه لا يُقال أيتّسع له
            if ($left !== null && $r['years'] !== null && $r['need'] !== null && ($fits = $r['need']->isLessThanOrEqualTo($left))) $left = $left->minus($r['need']);
            if ($r['need'] !== null) $total = $total->plus($r['need']);
            $out[] = ['option' => $r['option'], 'rank' => $r['years'] === null ? null : $rank, 'years' => $r['years'] === null ? null : (string) $r['years']->toScale(1, RoundingMode::HalfUp), 'need' => $r['need'] === null ? null : (string) $r['need'], 'why' => $r['why'], 'fits' => $fits];
        }

        return ['rows' => $out, 'total' => $missing === [] ? (string) $total->toScale($decimals) : null, 'missing' => array_values($missing), 'left' => $left === null ? null : (string) $left->toScale($decimals)];
    }
}
