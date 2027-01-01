<?php

namespace App\Support\Marketing;

use App\Models\MarketingCampaign;
use App\Models\MarketingExperiment;
use App\Models\User;
use App\Support\Law\Terms\TermCheck;
use App\Support\Law\Terms\TermInvoices;
use Brick\Math\BigDecimal;

/** ما تعرضه شاشاتُ التسويق، في الويب والجوال: قارئٌ واحد */
final class MarketScreen
{
    public const PER_PAGE = 25;

    /** @return array{campaigns: list<array<string, mixed>>, experiments: list<array<string, mixed>>, page: int, pages: int, may: bool} */
    public static function company(User $u, string $company, int $page = 1): array
    {
        $count = fn (string $class) => $class::query()->where('company_id', $company)->count();
        $pages = max(1, (int) ceil(max($count(MarketingCampaign::class), $count(MarketingExperiment::class)) / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $cut = fn ($q) => $q->where('company_id', $company)->orderByDesc('starts_on')->orderByDesc('created_at')->orderBy('id')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE);
        $all = array_values(MarketingCampaign::query()->tap($cut)->get()->all());
        $money = CampaignMoney::of($u, $all);

        return ['campaigns' => array_map(fn (MarketingCampaign $c) => self::head($c) + self::sums($c, $money[(string) $c->id]), $all),
            'experiments' => array_values(array_map(self::short(...), MarketingExperiment::query()->tap($cut)->get()->all())), 'page' => $page, 'pages' => $pages, 'may' => MarketScope::mayWrite($u, $company)];
    }

    /** @return array<string, mixed> */
    public static function campaign(User $u, MarketingCampaign $c, string $no = ''): array
    {
        $m = CampaignMoney::of($u, [$c])[(string) $c->id];
        $may = MarketScope::mayWrite($u, (string) $c->company_id);
        $reads = TermInvoices::reads($u);
        $offer = fn (string $side) => $may && $reads ? array_map(TermCheck::doc(...), CampaignMoney::offered($u, $c, $side, $no)) : [];
        $offered = ['cost' => $offer('cost'), 'sale' => $offer('sale')];

        return ['campaign' => self::head($c) + ['goal' => $c->goal, 'seen' => $c->lock_version] + self::sums($c, $m), 'may' => $may, 'reads_invoices' => $reads,
            'costs' => array_map(fn ($x) => ['id' => (string) $x->id, 'day' => $x->spent_on->toDateString(), 'amount' => (string) $x->amount, 'amount_text' => TermCheck::money((string) $x->amount, (string) $c->currency), 'note' => $x->note], $m['costs']),
            'links' => array_map(fn (array $l) => ['id' => (string) $l['link']->id, 'side' => $l['link']->side, 'doc' => $l['doc'] === null ? null : TermCheck::doc($l['doc']), 'void' => $l['void']], $m['links']),
            'offered' => $offered, 'offered_is_cut' => max(count($offered['cost']), count($offered['sale'])) >= CampaignMoney::OFFERED,
            'experiments' => array_values(array_map(self::short(...), MarketingExperiment::query()->tap(fn ($q) => $q->where('campaign_id', $c->id)->where('company_id', $c->company_id)->orderByDesc('starts_on')->orderBy('id'))->get()->all()))];
    }

    /** @return array<string, mixed> */
    public static function experiment(User $u, MarketingExperiment $e): array
    {
        $c = $e->campaign_id === null ? null : MarketScope::campaign($u, (string) $e->campaign_id);
        $names = User::withTrashed()->whereIn('id', array_values(array_filter([$e->written_by, $e->read_by])))->pluck('name', 'id')->all();

        return self::short($e) + ['question' => $e->question, 'changed' => $e->changed, 'control' => $e->control, 'control_label' => MarketDesk::CONTROLS[$e->control] ?? '', 'control_how' => $e->control_how, 'left_out_percent' => $e->left_out_percent,
            'planned_until' => $e->planned_until?->toDateString(), 'ended_early' => $e->planned_until !== null && $e->ends_on->lessThan($e->planned_until), 'ended_late' => $e->planned_until !== null && $e->ends_on->greaterThan($e->planned_until), 'counts' => ['shown_people' => $e->shown_people, 'shown_results' => $e->shown_results, 'out_people' => $e->out_people, 'out_results' => $e->out_results], 'conclusion' => $e->conclusion,
            'written_by' => $e->written_by === null ? null : ($names[$e->written_by] ?? 'حسابٌ حُذف'), 'read_by' => $e->read_by === null ? null : ($names[$e->read_by] ?? 'حسابٌ حُذف'),
            'campaign' => $c === null ? null : ['id' => (string) $c->id, 'name' => $c->name], 'seen' => $e->lock_version, 'may' => MarketScope::mayWrite($u, (string) $e->company_id)];
    }

    /** أحدثُ حملات الشركة لقائمة الاختيار، ومعها ما اختير من قبل @param ?array{id: string, name: string} $keep @return array<string, string> */
    public static function names(string $company, ?array $keep = null): array
    {
        return ($keep === null ? [] : [$keep['id'] => $keep['name']]) + MarketingCampaign::query()->where('company_id', $company)->orderByDesc('starts_on')->orderBy('id')->limit(100)->pluck('name', 'id')->map('strval')->all();
    }

    /** @return array<string, mixed> */
    private static function head(MarketingCampaign $c): array
    {
        return ['id' => (string) $c->id, 'company' => (string) $c->company_id, 'name' => $c->name, 'place' => $c->place, 'starts_on' => $c->starts_on->toDateString(), 'ends_on' => $c->ends_on?->toDateString(), 'currency' => $c->currency, 'planned' => $c->planned === null ? null : (string) $c->planned];
    }

    /** @param array<string, mixed> $m @return array<string, mixed> */
    private static function sums(MarketingCampaign $c, array $m): array
    {
        $n = fn (?BigDecimal $x) => $x === null ? null : (string) $x->toScale(3);
        $t = fn (?BigDecimal $x) => $x === null ? null : TermCheck::money($x, (string) $c->currency);

        return ['cost' => $n($m['cost']), 'cost_text' => $t($m['cost']), 'sales' => $n($m['sales']), 'sales_text' => $t($m['sales']), 'return' => $m['return'], 'left' => $n($m['left']), 'left_text' => $t($m['left']),
            'planned_text' => $t($c->planned === null ? null : BigDecimal::of((string) $c->planned)), 'over' => $n($m['over']), 'over_text' => $t($m['over']), 'notes' => $m['notes']];
    }

    /** @return array<string, mixed> */
    private static function short(MarketingExperiment $e): array
    {
        return ['id' => (string) $e->id, 'company' => (string) $e->company_id, 'title' => $e->title, 'state' => $e->state, 'state_label' => MarketDesk::STATES[$e->state] ?? '', 'starts_on' => $e->starts_on->toDateString(), 'ends_on' => $e->ends_on->toDateString(),
            'measure' => $e->measure, 'measure_label' => MarketDesk::MEASURES[$e->measure] ?? '', 'least_people' => $e->least_people, 'reading' => ExperimentReading::of($e)];
    }
}
