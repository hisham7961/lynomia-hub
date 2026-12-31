<?php

namespace App\Support\Metrics\Commerce;

use App\Models\Company;
use App\Models\User;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\SalesFacts;
use App\Support\Money\Money;
use App\Support\Platform\Modules\FieldMask;
use App\Support\Sources\MirrorScope;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **من نشتري منه في أودو، وكم، ومن تأخّر** — سنةٌ من أوامر الشراء المؤكّدة، وما فات يومُ وصوله ولم يصل كلُّه. لا يُجمع إلى
 * مشتريات Hub: الأمرُ الواحدُ قد يُكتب في الاثنين.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Supply/ (المورّدون وحدَهم، وكُتب من جديد)
 */
final class VendorOrders
{
    public const DAYS = 365;

    public const TOP = 15;

    /** @return array<string, string> الشركاتُ التي تُقرأ مشترياتُها ومورّدوها ومبالغُها لهذا القارئ */
    public static function companies(User $u): array
    {
        $ids = MirrorScope::seesVendors($u) && ! FieldMask::hidden('purchases', ['amount', 'currency', 'status', 'due', 'receivedAt'], $u) ? MirrorScope::areaCompanies('purchases', $u) : [];

        return $ids === [] ? [] : Company::query()->whereIn('id', $ids)->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->map('strval')->all();
    }

    /** @return array{state: string, reason: ?string, notes: list<string>, period: ?array{from: string, to: string}, currency: ?string, total: ?string, late: int, vendors: int, rows: list<array{name: string, spend: ?string, share: ?string, late: int, oldest: ?string}>} */
    public static function read(User $u, string $companyId): array
    {
        $sources = MirrorScope::areaSources('purchases', $u, [$companyId]);
        $c = Coverage::of($sources, ['purchases']);
        $out = ['state' => $c->state, 'reason' => $c->reason, 'notes' => $c->notes, 'period' => null, 'currency' => null, 'total' => null, 'late' => 0, 'vendors' => 0, 'rows' => []];
        if (! $c->isOk() || ($range = $c->window(self::DAYS)) === null) return $out;
        $book = new PurchaseBook($sources);
        $out = ['period' => ['from' => $range->from(), 'to' => $range->to()], 'currency' => $book->currency] + $out;
        if ($book->currency === null) return ['state' => 'currency', 'reason' => 'عملةُ الشركة في المصدر غيرُ معلومة'] + $out;

        $spend = $book->byVendor($range);
        $late = self::late($sources->pluck('id')->all(), (string) $c->asOf);
        $total = Money::zero($book->currency);
        foreach ($spend as $s) $total = $total === null || ! $s->isComplete() ? null : $total->plus($s->total());
        if ($total === null) $out['notes'][] = 'لبعض الأوامر عملةٌ بلا سعر صرفٍ ليومها، فلا مجموعَ ولا حصص.';

        $rows = [];
        foreach (array_unique([...array_keys($spend), ...array_keys($late)]) as $key) {
            $s = $spend[$key] ?? null;
            $m = $s === null ? Money::zero($book->currency) : ($s->isComplete() ? $s->total() : null);
            $rows[] = ['key' => (string) $key, 'money' => $m, 'late' => $late[$key]['orders'] ?? 0, 'oldest' => $late[$key]['oldest'] ?? null];
        }
        // المتأخّرُ أوّلاً، ثم الأكبرُ مشترياتٍ، ثم المفتاح
        usort($rows, fn (array $a, array $b) => ($b['late'] <=> $a['late']) ?: ($b['money'] !== null && $a['money'] !== null ? $b['money']->amount->compareTo($a['money']->amount) : ($b['money'] !== null) <=> ($a['money'] !== null)) ?: strcmp($a['key'], $b['key']));
        $shown = array_slice($rows, 0, self::TOP);
        $names = $book->vendors(array_values(array_diff(array_column($shown, 'key'), [SalesFacts::NONE])));

        return ['total' => $total?->toString(), 'late' => array_sum(array_column($late, 'orders')), 'vendors' => count($rows), 'rows' => array_map(fn (array $r) => [
            'name' => $names[$r['key']] ?? 'بلا مورّد', 'spend' => $r['money']?->toString(), 'late' => $r['late'], 'oldest' => $r['oldest'],
            'share' => $r['money'] === null || $total === null || ! $total->amount->isPositive() ? null : (string) $r['money']->amount->multipliedBy(100)->dividedBy($total->amount, 1, RoundingMode::HalfUp)], $shown)] + $out;
    }

    /**
     * أوامرُ فيها بندٌ فات يومُ وصوله ولم يصل كلُّه. وبندٌ لم يقل المصدرُ ما وصل منه لا يُعدّ متأخّراً.
     *
     * @param  list<string>  $sources
     * @return array<string, array{orders: int, oldest: string}>
     */
    private static function late(array $sources, string $day): array
    {
        $since = CarbonImmutable::parse($day, 'UTC')->subDays(self::DAYS)->toDateString();
        $due = 'coalesce(l.planned_day, d.planned_day)';
        $out = [];
        foreach (DB::table('odoo_purchase_orders as d')->join('odoo_purchase_order_lines as l', 'l.purchase_id', '=', 'd.id')->leftJoin('odoo_partners as c', fn ($j) => $j->on('c.connection_id', '=', 'd.connection_id')->on('c.odoo_id', '=', 'd.partner_odoo_id'))
            ->whereIn('d.odoo_company_id', $sources)->whereNull('d.removed_at')->whereNull('l.removed_at')->whereIn('d.state', ['purchase', 'done'])->whereColumn('l.received', '<', 'l.quantity')
            ->whereRaw("{$due} < ?", [$day])->whereRaw("{$due} >= ?", [$since])
            ->groupBy('conn', 'vendor')->orderBy('conn')->orderBy('vendor')->selectRaw("d.connection_id as conn, coalesce(c.commercial_odoo_id, d.partner_odoo_id) as vendor, count(distinct d.id) as n, min({$due}) as oldest")->get() as $r) {
            $out[$r->vendor === null ? SalesFacts::NONE : $r->conn . ':' . (int) $r->vendor] = ['orders' => (int) $r->n, 'oldest' => substr((string) $r->oldest, 0, 10)];
        }

        return $out;
    }
}
