<?php

namespace App\Support\Fabric\Identity;

use App\Models\Fabric\FabricEntityLink;
use App\Support\Fabric\FactScope;
use App\Support\Metrics\SalesFacts;
use App\Support\Platform\BusinessDate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * كم مالٍ يقف على سؤال: به تُرتَّب الأسئلة، الأثقلُ أوّلاً داخل عملته. للطلب إجماليُّه، وللتحويل مبلغُه، وللصنف ما بيع منه في سنةٍ في متاجر
 * الطرفين. وبعملتين لا مبلغَ له.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Identity/Worth.php
 */
final class Worth
{
    public function __construct(private readonly Transfers $transfers) {}

    /** يُعاد حسابُه لكلِّ سؤالٍ مفتوح، ويُكتب ما تغيّر */
    public function again(string $company, string $kind): void
    {
        if ($kind === 'customer') return;
        $after = 0;
        do {
            $some = Hands::rows($company, static fn (Builder $q) => $q->where('kind', $kind)->where('state', FabricEntityLink::PROPOSED)->where('id', '>', $after)->limit(300));
            if ($some === []) return;
            $after = (int) $some[count($some) - 1]->id;
            $of = [];
            foreach ($some as $row) $of[(int) $row->fabric_entity_id][] = $row;
            $keys = [];   // السؤالُ ⇒ مفاتيحُ المصادر في طرفيه
            foreach ($some as $row) if ($row->connect_source_id !== null) $keys[(int) $row->id][] = Hands::ref($row);
            foreach (Hands::rows($company, static fn (Builder $q) => $q->whereIn('fabric_entity_id', array_keys($of))->where('state', FabricEntityLink::LINKED)->whereNotNull('connect_source_id')) as $linked) {
                foreach ($of[(int) $linked->fabric_entity_id] as $row) $keys[(int) $row->id][] = Hands::ref($linked);
            }
            $refs = array_values(array_unique(array_merge([], ...array_values($keys))));
            $amounts = match ($kind) {
                'order' => $this->orders($company, $refs),
                'transfer' => $this->transfers($company, $refs),
                default => $this->products($company, $refs),
            };
            foreach ($some as $row) $this->write($company, $row, self::one(array_intersect_key($amounts, array_flip($keys[(int) $row->id] ?? [])), $kind));
        } while (count($some) === 300);
    }

    /**
     * @param  array<string, array<string, string>>  $amounts  بالمفتاح ثم بالعملة
     * @return array{0: ?string, 1: ?string}
     */
    private static function one(array $amounts, string $kind): array
    {
        $by = [];
        // طلبان يُسأل أهما واحدٌ لا يُجمعان، ولا تحويلٌ وحركتُه: أكبرُهما ما يقف عليه السؤال
        foreach ($amounts as $its) foreach ($its as $currency => $amount) {
            $one = BigDecimal::of($amount);
            $by[$currency] = ! isset($by[$currency]) ? $one : ($kind === 'product' ? $by[$currency]->plus($one) : BigDecimal::max($by[$currency], $one));
        }

        return count($by) === 1 ? [(string) reset($by)->toScale(6, RoundingMode::HALF_UP), (string) key($by)] : [null, null];
    }

    /** @param array{0: ?string, 1: ?string} $worth */
    private function write(string $company, stdClass $row, array $worth): void
    {
        $isSame = $worth[1] === $row->currency && ($worth[0] === null ? $row->worth === null : $row->worth !== null && BigDecimal::of((string) $row->worth)->isEqualTo($worth[0]));
        if (! $isSame) DB::table('fabric_entity_links')->where('company_id', $company)->where('id', $row->id)->update(['worth' => $worth[0], 'currency' => $worth[1]]);
    }

    /** @param list<string> $refs @return array<string, array<string, string>> */
    private function orders(string $company, array $refs): array
    {
        $amounts = [];
        foreach (self::bySource($refs) as $source => $keys) foreach (array_chunk($keys, 500) as $some) {
            foreach (FactScope::forCompany('orders', $company)->where('fabric_orders.connect_source_id', $source)->whereIn('fabric_orders.key', $some)->get(['fabric_orders.key as its_key', 'fabric_orders.total', 'fabric_orders.currency']) as $row) {
                $amounts["source:{$source}|{$row->its_key}"][(string) $row->currency] = (string) $row->total;
            }
        }

        return $amounts;
    }

    /** @param list<string> $refs @return array<string, array<string, string>> */
    private function transfers(string $company, array $refs): array
    {
        $amounts = [];
        foreach ($this->transfers->of($company, $refs) as $ref => $one) $amounts[$ref][(string) $one->currency] = (string) BigDecimal::of((string) $one->amount)->abs();

        return $amounts;
    }

    /** @param list<string> $refs @return array<string, array<string, string>> */
    private function products(string $company, array $refs): array
    {
        $amounts = [];
        $from = CarbonImmutable::parse(BusinessDate::today())->subYear()->toDateString();
        foreach (self::bySource($refs) as $source => $keys) foreach (array_chunk($keys, 300) as $some) {
            // رقمُ الصنف الجامع يجده الفهرس، وشكلُه يُقابَل بعده
            $articles = DB::table('fabric_listings')->where('company_id', $company)->where('connect_source_id', $source)->where(static function (Builder $w) use ($some): void {
                $names = array_map(static fn (string $key): string => substr($key, 2), $some);
                $w->whereIn('product_key', $names)->orWhereIn('variant_key', $names);
            })->distinct()->pluck('product_key')->map('strval')->all();
            $rows = FactScope::forCompany('orders', $company)->join('fabric_order_lines as l', 'l.parent_id', '=', 'fabric_orders.id')->where('l.company_id', $company)->where('l.connect_source_id', $source)
                ->whereIn('l.product_key', $articles)->where('fabric_orders.on_day', '>=', $from)->whereNotIn('fabric_orders.state', ['cancelled', 'failed'])
                ->groupBy('l.product_key', 'l.variant_key', 'fabric_orders.currency')->selectRaw('l.product_key, l.variant_key, fabric_orders.currency as currency, sum(' . SalesFacts::summable('l.total') . ') as total')->get();
            foreach ($rows as $row) {
                $ref = "source:{$source}|" . Told::article((string) $row->product_key, $row->variant_key);
                if ($row->total !== null) $amounts[$ref][(string) $row->currency] = (string) SalesFacts::exact($row->total);
            }
        }

        return $amounts;
    }

    /** @param list<string> $refs @return array<string, list<string>> */
    private static function bySource(array $refs): array
    {
        $by = [];
        foreach ($refs as $ref) {
            [$origin, $key] = Said::parts($ref);
            if (($source = Said::sourceOf($origin)) !== null) $by[$source][] = $key;
        }

        return $by;
    }
}
