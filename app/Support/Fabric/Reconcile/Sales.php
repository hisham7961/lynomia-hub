<?php

namespace App\Support\Fabric\Reconcile;

use App\Support\Fabric\Authority\Facts;
use App\Support\Fabric\Authority\Places;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Figures\Ordered;
use App\Support\Fabric\Identity\Bound;
use App\Support\Fabric\Identity\Said;
use App\Support\Sources\MirrorScope;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * البيوعُ بأيّامها: كلُّ بيعٍ مرّةً، في يوم الطلب الذي يُقارَن عنه. حيث يذكره متجران فالمُقارَنُ ما لم يُلغَ، ثم ما يقوله
 * المعتمد، ثم المتجرُ قبل السوق الذي ينقل عنه.
 */
final class Sales
{
    private const PAGE = 1000;

    /** ما يُنتظر له أمرٌ في أودو */
    public const STANDS = ['confirmed', 'processing', 'shipped', 'delivered', 'completed'];

    private const READS = ['id', 'connect_source_id', 'key', 'number', 'state', 'payment_state', 'pay_way', 'currency', 'goods', 'reduction', 'shipping', 'other_charges', 'tax', 'total', 'on_day', 'refs'];

    public function __construct(private readonly Places $places) {}

    /** @return Generator<int, list<Sale>> صفحةً بعد صفحة، ولا بيعَ في صفحتين */
    public function on(string $company, Span $days, ?string $source = null): Generator
    {
        $rows = $this->orders($company)->where('fabric_orders.on_day', '>=', $days->from->toDateString())->where('fabric_orders.on_day', '<=', $days->to->toDateString())
            ->when($source !== null, static fn (Builder $q) => $q->where('fabric_orders.connect_source_id', $source))->lazyById(self::PAGE, 'fabric_orders.id', 'id');
        foreach ($rows->chunk(self::PAGE) as $some) {
            $these = $some->values()->all();
            $its = array_flip(array_map(Sale::refOf(...), $these));
            yield array_values(array_filter($this->put($company, $these), static fn (Sale $one): bool => isset($its[$one->ref()])));
        }
    }

    /**
     * البيعُ الذي منه كلُّ طلبٍ من هذه.
     *
     * @param  list<string>  $refs
     * @return list<Sale>
     */
    public function of(string $company, array $refs): array
    {
        return $this->put($company, $this->named($company, $refs));
    }

    /**
     * طلباتٌ من آخر أيّامِ مصدرٍ، موزَّعةً عليها، ليُعرف منها كم يأخذ طرفُها الآخر.
     *
     * @param  \Closure(Builder): mixed  $which
     * @return list<Sale>
     */
    public function sample(string $company, string $source, \Closure $which): array
    {
        $its = fn (): Builder => tap($this->orders($company)->where('fabric_orders.connect_source_id', $source)->where('fabric_orders.on_day', '>=', Usual::since())->where('fabric_orders.total', '>', 0), $which);
        $every = max(1, intdiv($its()->count(), Usual::SAMPLE));

        return $this->put($company, $its()->whereRaw('fabric_orders.id % ? = 0', [$every])->orderBy('fabric_orders.id')->limit(Usual::SAMPLE * 2)->get()->all());
    }

    /**
     * @param  list<stdClass>  $rows
     * @return list<Sale>
     */
    private function put(string $company, array $rows): array
    {
        $by = [];
        foreach ($rows as $row) $by[Sale::refOf($row)] = $row;
        [$of, $on] = Bound::to($company, 'order', array_keys($by));
        $beside = array_merge([], ...array_values($on));
        $isShop = static fn (string $ref): bool => Said::sourceOf($ref) !== null;
        foreach ($this->named($company, array_values(array_filter($beside, static fn (string $ref): bool => $isShop($ref) && ! isset($by[$ref])))) as $row) $by[Sale::refOf($row)] = $row;
        $books = $this->books($company, array_values(array_filter($beside, static fn (string $ref): bool => ! $isShop($ref))));

        $sales = $done = [];
        foreach ($rows as $row) {
            $ref = Sale::refOf($row);
            $thing = $of[$ref] ?? null;
            if ($thing === null) {
                $sales[] = new Sale(null, $row, [$row]);
            } elseif (! isset($done[$thing])) {
                $done[$thing] = true;
                $orders = array_values(array_intersect_key($by, array_flip($on[$thing])));
                $orders = $orders === [] ? [$row] : $orders;
                $sales[] = new Sale($thing, $this->first($company, $orders), $orders, array_values(array_intersect_key($books, array_flip($on[$thing]))));
            }
        }

        return $sales;
    }

    /** @param non-empty-list<stdClass> $orders */
    private function first(string $company, array $orders): stdClass
    {
        if (count($orders) === 1) return $orders[0];
        $at = fn (stdClass $one): array => [in_array($one->state, Ordered::NOT_SOLD, true) ? 1 : 0, $this->places->of($company, Facts::ORDERED, (string) $one->connect_source_id, substr((string) $one->on_day, 0, 10)), (int) $one->id];
        usort($orders, static fn (stdClass $a, stdClass $b): int => $at($a) <=> $at($b));

        return $orders[0];
    }

    /** @param list<string> $refs @return list<stdClass> ما يقوم منها */
    private function named(string $company, array $refs): array
    {
        $by = $rows = [];
        foreach (array_unique($refs) as $ref) {
            [$origin, $key] = Said::parts($ref);
            if (($source = Said::sourceOf($origin)) !== null) $by[$source][] = $key;
        }
        foreach ($by as $source => $keys) foreach (array_chunk($keys, 500) as $some) {
            array_push($rows, ...$this->orders($company)->where('fabric_orders.connect_source_id', $source)->whereIn('fabric_orders.key', $some)->orderBy('fabric_orders.id')->get()->all());
        }

        return $rows;
    }

    /** @param list<string> $refs @return array<string, stdClass> أوامرُ أودو بمفاتيحها، ممّا لم يُحذف منه */
    private function books(string $company, array $refs): array
    {
        $by = $rows = [];
        foreach (array_unique($refs) as $ref) {
            [$origin, $key] = Said::parts($ref);
            $by[substr($origin, 5)][] = (int) $key;
        }
        $companies = $by === [] ? [] : MirrorScope::forCompany($company)->pluck('id')->all();
        foreach ($companies === [] ? [] : $by as $connection => $ids) foreach (array_chunk($ids, 500) as $some) {
            $its = DB::table('odoo_sales_orders')->whereIn('odoo_company_id', $companies)->where('connection_id', $connection)->whereIn('odoo_id', $some)->whereNull('removed_at')->orderBy('odoo_id')
                ->get(['connection_id', 'odoo_id', 'name', 'state', 'amount_total', 'currency_code', 'order_day']);
            foreach ($its as $row) $rows["odoo:{$row->connection_id}|{$row->odoo_id}"] = $row;
        }

        return $rows;
    }

    private function orders(string $company): Builder
    {
        return FactScope::forCompany('orders', $company)->select(array_map(static fn (string $one): string => "fabric_orders.{$one}", self::READS));
    }
}
