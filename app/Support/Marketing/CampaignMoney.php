<?php

namespace App\Support\Marketing;

use App\Models\FinDocument;
use App\Models\MarketingCampaign;
use App\Models\MarketingCost;
use App\Models\MarketingLink;
use App\Models\User;
use App\Support\Law\Terms\TermInvoices;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Marketing/{MonthOfMoney,Leftover}.php
 *
 * **كم كلّفت الحملةُ وكم جاء منها؟** الكلفةُ ما كُتب عليها وما رُبط بها من مشتريات، والمبيعاتُ فواتيرُ ربطها إنسان. كلُّه قبل الضريبة
 * وبعملة الحملة. وعائدٌ بلا كلفةٍ مسجّلة لا يُحسب، ولا عائدٌ فيه رقمٌ لا يُعرف. ويُحسب كلَّ مرّةٍ ولا يُحفظ.
 */
final class CampaignMoney
{
    public const KINDS = ['cost' => ['فاتورة مشتريات', 'مصروف'], 'sale' => ['فاتورة مبيعات']];

    public const OFFERED = 100;

    /**
     * @param  list<MarketingCampaign>  $all
     * @return array<string, array{cost: ?BigDecimal, sales: ?BigDecimal, return: ?string, left: ?BigDecimal, over: ?BigDecimal, notes: list<string>, costs: list<MarketingCost>, links: list<array{link: MarketingLink, doc: ?FinDocument, void: ?string}>}>
     */
    public static function of(User $u, array $all): array
    {
        $ids = array_map(fn (MarketingCampaign $c) => (string) $c->id, $all);
        $costs = $ids === [] ? [] : MarketingCost::live()->whereIn('campaign_id', $ids)->orderBy('spent_on')->orderBy('created_at')->orderBy('id')->get()->groupBy('campaign_id')->all();
        $links = $ids === [] ? collect() : MarketingLink::live()->whereIn('campaign_id', $ids)->orderBy('created_at')->orderBy('id')->get();
        $docs = $links->isEmpty() || ! TermInvoices::reads($u) ? [] : hub_scope(FinDocument::withTrashed()->whereIn('id', $links->pluck('fin_document_id')->all()), 'fin', $u)->orderBy('id')->get()->keyBy('id')->all();
        $its = $links->groupBy('campaign_id')->all();
        $out = [];
        foreach ($all as $c) $out[(string) $c->id] = self::one($c, array_values(collect($costs[(string) $c->id] ?? [])->all()), array_values(collect($its[(string) $c->id] ?? [])->all()), $docs);

        return $out;
    }

    /** لماذا لا تُحسب هذه الفاتورةُ على الحملة؟ */
    public static function unfit(FinDocument $d, MarketingCampaign $c, string $side): ?string
    {
        return match (true) {
            $d->trashed() => 'محذوفة',
            in_array((string) $d->state, (array) config('hub.fin.dead'), true) => '«' . $d->state . '»',
            ! in_array((string) $d->kind, self::KINDS[$side] ?? [], true) => 'لم تعد من هذا النوع',
            (string) $d->company_id !== (string) $c->company_id => 'لشركةٍ أخرى',
            default => null,
        };
    }

    /** ما يمكن ربطُه: أحدثُ مستندات الشركة القائمة التي لم تأخذها حملة، أو ما رقمُه هذا @return list<FinDocument> */
    public static function offered(User $u, MarketingCampaign $c, string $side, string $no = ''): array
    {
        if (! TermInvoices::reads($u)) return [];

        return array_values(hub_scope(FinDocument::query(), 'fin', $u)->where('company_id', $c->company_id)->whereIn('kind', self::KINDS[$side])
            ->where(fn ($w) => $w->whereNull('state')->orWhereNotIn('state', (array) config('hub.fin.dead')))
            ->whereNotIn('id', MarketingLink::query()->whereNotNull('live_key')->whereIn('campaign_id', MarketingCampaign::query()->where('company_id', $c->company_id)->select('id'))->select('live_key'))
            ->when($no !== '', fn ($q) => $q->where('doc_no', $no))->orderByDesc('date')->orderByDesc('created_at')->orderBy('id')->limit(self::OFFERED)->get()->all());
    }

    // ── داخلي ──

    /** بمنزلتين، وبأكثرَ حين تُظهران صفراً ما ليس صفراً */
    private static function ratio(BigDecimal $sales, BigDecimal $cost): string
    {
        for ($n = 2; $n < 6; $n++) if ($sales->isZero() || ! $sales->dividedBy($cost, $n, RoundingMode::HALF_UP)->isZero()) break;

        return (string) $sales->dividedBy($cost, $n, RoundingMode::HALF_UP);
    }

    /**
     * @param  list<MarketingCost>  $costs
     * @param  list<MarketingLink>  $links
     * @param  array<string, FinDocument>  $docs
     * @return array{cost: ?BigDecimal, sales: ?BigDecimal, return: ?string, left: ?BigDecimal, over: ?BigDecimal, notes: list<string>, costs: list<MarketingCost>, links: list<array{link: MarketingLink, doc: ?FinDocument, void: ?string}>}
     */
    private static function one(MarketingCampaign $c, array $costs, array $links, array $docs): array
    {
        $sum = ['cost' => BigDecimal::zero(), 'sale' => BigDecimal::zero()];
        $has = ['cost' => $costs !== [], 'sale' => false];
        $lacks = ['cost' => [], 'sale' => []];
        $last = ['cost' => null, 'sale' => null];
        $out = ['cost' => [], 'sale' => []];
        $early = false;
        foreach ($costs as $x) {
            $sum['cost'] = $sum['cost']->plus((string) $x->amount);
            $last['cost'] = max((string) $last['cost'], $x->spent_on->toDateString());
        }
        $rows = [];
        foreach ($links as $l) {
            $d = $docs[(string) $l->fin_document_id] ?? null;
            $void = $d === null ? null : self::unfit($d, $c, $l->side);
            $rows[] = ['link' => $l, 'doc' => $d, 'void' => $void];
            if ($void !== null) {
                $out[$l->side][] = ($d->doc_no ?: 'بلا رقم') . " {$void}";
                // مسودةُ كلفةٍ قد تُعتمد غداً: ما صُرف لا يُعرف بعد
                if ($l->side === 'cost' && ! $d->trashed() && $d->state === 'مسودة') $lacks['cost'][] = 'من كلفتها فاتورةٌ ما زالت مسودة، فلا تُعرف كلفتُها';
                continue;
            }
            if ($d === null) {
                $lacks[$l->side]['hidden'] = $l->side === 'cost' ? 'من كلفتها فاتورةٌ لا تظهر لحسابك' : 'من مبيعاتها فاتورةٌ لا تظهر لحسابك';
                continue;
            }
            [$n, $why] = TermInvoices::worth($d, 'out', (string) $c->currency);
            if ($n === null) {
                $lacks[$l->side][] = (string) $why;
                continue;
            }
            $has[$l->side] = true;
            $sum[$l->side] = $sum[$l->side]->plus($n);
            $early = $early || $l->side === 'sale' && $d->date !== null && $d->date->lessThan($c->starts_on);
            if ($d->date !== null) $last[$l->side] = max((string) $last[$l->side], $d->date->toDateString());
        }
        $cost = $lacks['cost'] === [] && $has['cost'] ? $sum['cost'] : null;
        $sales = $lacks['sale'] === [] && $has['sale'] ? $sum['sale'] : null;
        $notes = array_values(array_unique(array_merge($lacks['cost'], $lacks['sale'])));
        foreach (['cost' => 'مربوطٌ بكلفتها ولا يُحسب', 'sale' => 'مربوطٌ بمبيعاتها ولا يُحسب'] as $side => $say) if ($out[$side] !== []) $notes[] = $say . ': ' . implode('، ', $out[$side]);
        if ($early) $notes[] = 'من مبيعاتها بيعٌ قبل يومها الأوّل';
        if ($lacks['cost'] === [] && ! $has['cost']) $notes[] = 'لا كلفةَ مسجّلةً لها، فلا يُحسب عائدُها';
        elseif ($cost !== null && ! $cost->isPositive()) $notes[] = 'كلفتُها المسجّلة ليست أكبرَ من صفر، فلا يُحسب عائدُها';
        if ($lacks['sale'] === [] && ! $has['sale'] && $out['sale'] === []) $notes[] = 'لم تُربط بها مبيعات، ولا يعني ذلك أنّها لم تبِع';
        $known = $cost !== null && $cost->isPositive() && $sales !== null;
        // كلفةٌ لم تُكتب بعد تجعل العائدَ أكبرَ ممّا هو
        if ($known && $last['cost'] !== null && $last['sale'] !== null && $last['cost'] < $last['sale']) $notes[] = 'آخرُ كلفةٍ مسجّلةٍ في ' . $last['cost'] . ' وآخرُ بيعٍ في ' . $last['sale'] . '. إن صُرف بينهما فالعائدُ أقلّ';

        return ['cost' => $cost, 'sales' => $sales, 'return' => $known ? self::ratio($sales, $cost) : null, 'left' => $known ? $sales->minus($cost) : null,
            'over' => $cost !== null && $c->planned !== null && $cost->isGreaterThan((string) $c->planned) ? $cost->minus((string) $c->planned) : null,
            'notes' => $notes, 'costs' => $costs, 'links' => $rows];
    }
}
