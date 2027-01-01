<?php

namespace App\Support\Metrics;

use App\Models\User;
use App\Support\Money\CurrencyCode;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\Money;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * الدليل: المستنداتُ التي صنعت رقماً، صفحةً صفحة، بالشروط نفسِها التي جمعته.
 * الأسماءُ لمن يجتاز `MirrorScope::seesCustomers` وحدَه، وغيرُه لا يُستعلم له عنها أصلاً.
 */
final class SalesEvidence
{
    public const PER_PAGE = 50;

    /**
     * @return array{rows: LengthAwarePaginator, label: ?string, within: ?string, total: ?string, currency: string, customers: bool, through: ?string}|null null = لا مصدرَ ضمن ما يراه
     *
     * @throws \InvalidArgumentException لمفتاحِ مجموعةٍ غيرِ صحيح
     */
    public static function page(?User $u, string $metric, string $companyId, DateRange $range, ?string $by = null, ?string $group = null, int $page = 1, ?string $within = null): ?array
    {
        $def = MetricRegistry::get($metric);
        if ($group !== null && ($by === null || ! in_array($by, $def->dimensions, true))) throw new \InvalidArgumentException('تفصيلٌ غيرُ متاح');
        if ($within !== null && (preg_match(SalesQuestion::CHANNEL, $within) !== 1 || ! in_array('channel', $def->dimensions, true))) throw new \InvalidArgumentException('قناةٌ غيرُ معروفة');
        $sources = MirrorScope::sources($u, [$companyId]);
        if ($sources->isEmpty() || ! hub_can($u, $def->permission, 'v')) return null;
        $customers = MirrorScope::seesCustomers($u);
        if ($group !== null && $by === 'customer' && ! $customers) return null;   // المفتاحُ وحدَه يقول مَن اشترى

        if (($currency = SalesMetrics::currencyOf($sources)) === null) return null;
        $facts = new SalesFacts($def, $sources, $currency, new CurrencyConverter(new HubExchangeRates()), $within);
        $invoiced = $metric === MetricRegistry::INVOICED;
        $byLines = $facts->fromLines($group === null ? null : $by);
        $day = $invoiced ? 'd.invoice_day' : 'd.order_day';

        $lines = fn ($q) => $group === null || $by === 'customer' ? $facts->joinLines($q) : $facts->narrow($facts->joinLines($q), (string) $by, $group);
        $docs = $facts->documents($range);
        if ($group !== null && $by === 'customer') $facts->narrow($facts->joinCustomer($docs), $by, $group);
        if ($byLines) $docs->whereIn('d.id', $lines($facts->documents($range))->select('d.id'));

        $count = (clone $docs)->count();
        $rows = $docs->orderByDesc($day)->orderByDesc('d.odoo_id')->orderBy('d.id')->forPage($page, self::PER_PAGE)
            ->get(['d.id', 'd.connection_id', 'd.odoo_id', 'd.odoo_company_id', 'd.name', 'd.currency_code', 'd.partner_odoo_id', DB::raw("{$day} as day"),
                ...($invoiced ? ['d.move_type', 'd.amount_untaxed'] : ['d.website_name', 'd.team_name', 'd.website_odoo_id'])]);

        $sums = [];
        if ($byLines && $rows->isNotEmpty()) {
            $sums = $lines($facts->documents($range))->whereIn('d.id', $rows->pluck('id')->all())->groupBy('d.id')
                ->selectRaw('d.id as doc, ' . $facts->signedSum('l.price_subtotal') . ' as amount')->pluck('amount', 'doc')->all();
        }
        $names = [];
        if ($customers && $rows->isNotEmpty()) {
            foreach (DB::table('odoo_partners')->whereIn('connection_id', $rows->pluck('connection_id')->unique()->all())
                ->whereIn('odoo_id', $rows->pluck('partner_odoo_id')->filter()->unique()->all())->get(['connection_id', 'odoo_id', 'name']) as $p) {
                $names[$p->connection_id . ':' . $p->odoo_id] = $p->name;
            }
        }
        $companies = $sources->pluck('name', 'id');

        $items = $rows->map(function ($r) use ($byLines, $sums, $customers, $names, $companies, $invoiced) {
            $amount = Money::of($byLines ? SalesFacts::exact($sums[$r->id] ?? null) : (string) $r->amount_untaxed, $r->currency_code);
            $refund = $invoiced && $r->move_type === 'out_refund';

            return ['name' => $r->name ?: '—', 'day' => substr((string) $r->day, 0, 10), 'refund' => $refund,
                'amount' => (! $byLines && $refund ? $amount->negated() : $amount)->forHumans(), 'currency' => CurrencyCode::label($amount->currency),
                'source' => (string) ($companies[$r->odoo_company_id] ?? ''),
                'channel' => $invoiced ? null : ($r->website_odoo_id !== null ? $r->website_name : $r->team_name),
                'customer' => $customers ? ($names[$r->connection_id . ':' . $r->partner_odoo_id] ?? null) : null];
        });

        $sum = $group === null ? $facts->total($range) : ($facts->groups($range, (string) $by, $group)[$group] ?? null);

        return [
            'rows' => new LengthAwarePaginator($items, $count, self::PER_PAGE, $page),
            'label' => $group === null ? null : ($by === 'customer' && $count === 0 ? 'عميل' : $facts->labels((string) $by, [$group])[$group]),
            'total' => $sum === null ? Money::zero($currency)->forHumans() : ($sum->isComplete() ? $sum->total()->forHumans() : null),
            'within' => $within === null ? null : $facts->labels('channel', [$within])[$within],
            'currency' => CurrencyCode::label($currency),
            'customers' => $customers,
            'through' => self::through($sources, $def),
        ];
    }

    /** إلى متى قُرئت هذه المستنداتُ من أودو: الأسبقُ بين ما تحتاجه، و`null` إن لم تكتمل قراءةُ أحدها @param \Illuminate\Support\Collection<int, \App\Models\Mirror\OdooCompany> $sources */
    private static function through($sources, MetricDefinition $def): ?string
    {
        $at = array_map(fn (string $group) => app(SourceFreshness::class)->for($sources, $group)['complete_through'] ?? null, $def->entityGroups);
        if ($at === [] || in_array(null, $at, true)) return null;

        return min(array_map(fn ($t) => CarbonImmutable::parse($t, 'UTC')->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i'), $at));
    }
}
