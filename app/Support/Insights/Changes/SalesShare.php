<?php

namespace App\Support\Insights\Changes;

use App\Support\Metrics\Commerce\Coverage;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesFacts;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\Unavailable;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\Money;
use App\Support\Money\MoneySum;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * **نصيبٌ كبيرٌ من المبيعات عند عميلٍ واحدٍ أو في صنفٍ واحد** — من أرقام «مبيعات الشركة» نفسِها (`SalesFacts`)، في ثلاثة
 * أشهرٍ كاملة، ومعه نصيبُه في الثلاثة التي قبلها. المفوترُ إن كانت الشركةُ تفوتر من أودو، وإلا فالمؤكّد.
 *
 * والعميلُ بأصله التجاريّ: فروعُه عميلٌ واحد. ولا يُقال «خطر»: من بنى عقداً مع عميلٍ كبيرٍ يعرفه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Insights/Detectors/Concentration.php
 */
final class SalesShare
{
    public static function least(string $by): int
    {
        return max(5, min(100, (int) ($by === 'customer' ? setting('changes.customer_share_pct', '25') : setting('changes.product_share_pct', '50'))));
    }

    public static function rule(string $by): string
    {
        return ($by === 'customer' ? 'نصيبُ كلِّ عميل (بفروعه)' : 'نصيبُ كلِّ صنف') . ' من مبيعات آخر ثلاثة أشهرٍ كاملة، قبل الضريبة. يُلاحظ ما بلغ ' . self::least($by) . '% أو أكثر، ومعه نصيبُه في الثلاثة التي قبلها.';
    }

    public static function read(ChangeScope $s, string $by): ChangeAnswer
    {
        [$now, $before] = ChangeScope::threeMonths();
        $sources = $s->sales();
        if ($sources->isEmpty()) return ChangeAnswer::unavailable(Unavailable::NO_SOURCE, null, $now, $before);
        $currency = SalesMetrics::currencyOf($sources);
        if ($currency === null) return ChangeAnswer::unavailable(Unavailable::CURRENCY_UNKNOWN, null, $now, $before);
        $facts = fn (string $metric) => new SalesFacts(MetricRegistry::get($metric), $sources, $currency, new CurrencyConverter(new HubExchangeRates()));
        $f = $facts(MetricRegistry::INVOICED);
        $metric = $f->documents($now)->exists() ? MetricRegistry::INVOICED : MetricRegistry::CONFIRMED;
        if ($metric === MetricRegistry::CONFIRMED) $f = $facts($metric);
        $def = MetricRegistry::get($metric);

        $c = Coverage::of($sources, $def->entityGroups);
        if (! $c->isOk()) return ChangeAnswer::unknown((string) $c->reason, $now, $before);
        if ($c->asOf < $now->to()) return ChangeAnswer::unavailable(Unavailable::SOURCE_BEHIND, "آخرُ يومٍ مكتمل: {$c->asOf}", $now, $before);
        if ($c->since === null || $c->since > $now->to()) return ChangeAnswer::found([], $now, $before, ['لا مستندَ في هذه الأشهر.'], $c->isWhole() && $c->held === 0);
        $notes = $c->notes;
        if ($c->since > $now->from()) $notes[] = "أوّلُ يومٍ مستورد {$c->since}، فالأشهرُ تُقرأ منه.";

        $total = $f->total($now);
        if (! $total->isComplete()) return ChangeAnswer::unavailable(Unavailable::MISSING_EXCHANGE_RATE, $total->missingInWords(), $now, $before);
        $all = $total->total()->amount;
        if (! $all->isPositive()) return ChangeAnswer::found([], $now, $before, [...$notes, 'لا مبيعاتٍ في هذه الأشهر تُقسم إلى أنصبة.'], $c->isWhole() && $c->held === 0);
        $of = $f->groups($now, $by);
        $was = self::before($f, $before, $by, $c->since);
        $least = self::least($by);

        $top = [];
        foreach ($of as $key => $sum) {
            $pct = self::pct($sum->total()->amount, $all);
            if ($pct->isLessThan($least)) continue;
            if ($pct->isGreaterThan(100)) return ChangeAnswer::unknown('ما رُدّ في هذه الأشهر كبيرٌ فلا تُقسم المبيعاتُ إلى أنصبة', $now, $before, $notes);
            if ($key === SalesFacts::NONE) $notes[] = "{$pct}% من المبيعات بلا " . ($by === 'customer' ? 'عميلٍ' : 'صنفٍ') . ' مسمّىً في أودو.';
            else $top[$key] = [$pct, $sum->total()];
        }
        $names = $f->labels($by, array_keys($top));
        $out = [];
        foreach ($top as $key => [$pct, $amount]) $out[] = self::told($s, $by, $key, $names[$key], $def->label, $metric, $pct, $amount, $all, $was, $now, $before);

        return ChangeAnswer::found($out, $now, $before, $notes, $c->isWhole() && $c->held === 0);
    }

    /** أنصبةُ الفترة السابقة، أو سببُ ألّا تُعرف @return array{of: array<string, MoneySum>, all: ?BigDecimal, why: ?string} */
    private static function before(SalesFacts $f, DateRange $before, string $by, string $since): array
    {
        $no = fn (string $why) => ['of' => [], 'all' => null, 'why' => $why];
        if ($since > $before->from()) return $no("المستوردُ يبدأ {$since}");
        $total = $f->total($before);
        if (! $total->isComplete()) return $no((string) $total->missingInWords());

        return $total->total()->amount->isPositive() ? ['of' => $f->groups($before, $by), 'all' => $total->total()->amount, 'why' => null] : $no('لا مبيعاتٍ فيها');
    }

    /** @param array{of: array<string, MoneySum>, all: ?BigDecimal, why: ?string} $was */
    private static function told(ChangeScope $s, string $by, string $key, string $name, string $label, string $metric, BigDecimal $pct, Money $amount, BigDecimal $all, array $was, DateRange $now, DateRange $before): Change
    {
        $then = $was['all'] === null ? null : self::pct(isset($was['of'][$key]) ? $was['of'][$key]->total()->amount : BigDecimal::zero(), $was['all']);
        $money = fn (string $l, Money $m) => ['label' => $l, 'type' => 'money', 'value' => $m->toString(), 'currency' => $m->currency];

        return new Change($by . '_share', $key, ($by === 'customer' ? 'العميل' : 'الصنف') . " «{$name}» وحدَه {$pct}% من مبيعات {$s->name()}",
            "{$label} بين {$now->from()} و{$now->to()}، قبل الضريبة. " . ($then === null ? "ولا يُعرف نصيبُه في الأشهر الثلاثة التي قبلها: {$was['why']}." : "وكان نصيبُه {$then}% في الأشهر الثلاثة التي قبلها."),
            $by === 'customer' && $pct->isGreaterThanOrEqualTo(ChangeCatalogue::URGENT_SHARE) ? 'high' : 'medium', $amount->amount,
            [['label' => 'نصيبُه', 'type' => 'percent', 'value' => (string) $pct], ['label' => 'نصيبُه في الثلاثة التي قبلها', 'type' => 'percent', 'value' => $then === null ? null : (string) $then],
                $money('مبيعاتُه', $amount), $money('مبيعاتُ الشركة', Money::of($all, $amount->currency))],
            $label . ' من أودو', $now, $before,
            route('companysales.evidence', ['company' => $s->companyId, 'metric' => $metric, 'from' => $now->from(), 'to' => $now->to(), 'by' => $by, 'group' => $key], false), 'المستندات');
    }

    private static function pct(BigDecimal $part, BigDecimal $all): BigDecimal
    {
        return $part->multipliedBy(100)->dividedBy($all, 1, RoundingMode::HalfUp);
    }
}
