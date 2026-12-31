<?php

namespace App\Support\Fabric\Identity;

use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Models\Fabric\FabricEntity;
use App\Models\User;
use App\Support\Fabric\BankWords;
use App\Support\Fabric\Datasets\Words;
use App\Support\Fabric\FactScope;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Sources\MirrorScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * ما يقوله كلُّ أصلٍ عن الشيء، لقارئٍ بعينه: كلٌّ بكلامه، ولا يوضع كلامُ أحدٍ مكان الآخر. وما لا يراه القارئُ يُذكر أنه
 * هناك ولا يُقال عنه شيء.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Things/{Sides,Saying}.php
 */
final class Sides
{
    private const ODOO_STATES = ['draft' => 'عرض سعر', 'sent' => 'عرض سعر مُرسل', 'sale' => 'أمر بيع', 'done' => 'مقفل', 'cancel' => 'ملغى'];

    /** بمَ عُرف العميلُ في المتجر: أوّلُ حرفٍ من بصمته */
    private const KNOWN_BY = ['e' => 'معروف ببريد إلكتروني', 't' => 'معروف برقم هاتف', 'a' => 'معروف برقم حساب', 'x' => 'حُذفت بياناته بطلبه'];

    /**
     * @param  list<string>  $refs
     * @return array<string, array{ref: string, hidden: ?string, where: string, name: ?string, values: list<array{label: string, value: string}>, there: bool, source: ?string, dataset: ?string, key: ?string}>
     */
    public function of(string $company, string $kind, array $refs, User $reader): array
    {
        $refs = array_values(array_unique($refs));
        $by = [];
        foreach ($refs as $ref) {
            [$origin, $key] = Said::parts($ref);
            $by[$origin][] = $key;
        }
        $names = DB::table('connect_sources')->where('company_id', $company)->whereIn('id', array_filter(array_map(Said::sourceOf(...), array_keys($by))))->pluck('name', 'id');
        $servers = OdooConnection::query()->whereIn('id', array_map(static fn (string $origin): string => substr($origin, 5), array_filter(array_keys($by), static fn (string $origin): bool => Said::sourceOf($origin) === null)))->pluck('name', 'id');
        $isReader = array_filter(FabricEntity::AREAS[$kind], static fn (string $area): bool => FactScope::companies($area, $reader, [$company]) === []) === [];
        $said = [];
        foreach ($by as $origin => $keys) {
            $source = Said::sourceOf($origin);
            $books = $source === null ? self::booksFor($reader, $company, $origin) : null;
            $no = $source !== null ? ($isReader ? null : 'لا يظهر لك') : self::hidden($reader, $kind, $books);
            $where = $source === null ? 'أودو · ' . ($servers[substr($origin, 5)] ?? 'خادم محذوف') : (string) ($names[$source] ?? 'مصدر محذوف');
            $told = match (true) {
                $no !== null => [],
                $source === null => $this->booked($kind, substr($origin, 5), $books, $keys),
                $kind === 'transfer' => $this->transfers($company, $source, $keys, $reader),
                default => $this->told($company, $kind, $source, $keys),
            };
            foreach ($keys as $key) {
                $its = $told[$key] ?? null;
                $said["{$origin}|{$key}"] = [
                    'ref' => "{$origin}|{$key}", 'hidden' => $no, 'where' => $where, 'name' => $its['name'] ?? null, 'values' => $its['values'] ?? [], 'there' => $no !== null || ($its['there'] ?? false),
                    'source' => $source, 'dataset' => $its['dataset'] ?? null, 'key' => $its['key'] ?? null,
                ];
            }
        }

        return $said;
    }

    /** لماذا لا يرى هذا القارئُ ما في أودو عن هذا النوع؟ @param Collection<int, OdooCompany> $books */
    private static function hidden(User $reader, string $kind, Collection $books): ?string
    {
        if ($books->isEmpty()) return 'لا تظهر لك مرآة أودو في هذه الشركة';

        return $kind === 'customer' && ! MirrorScope::seesCustomers($reader) ? 'أسماء عملاء أودو لا تظهر لدورك' : null;
    }

    /** @return Collection<int, OdooCompany> شركاتُ هذا الاتصال التي يقرؤها لهذه الشركة */
    private static function booksFor(User $reader, string $company, string $origin): Collection
    {
        return MirrorScope::sources($reader, [$company])->where('connection_id', substr($origin, 5))->values();
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, array{name: ?string, values: list<array{label: string, value: string}>, there: bool, dataset?: string, key?: string}>
     */
    private function told(string $company, string $kind, string $source, array $keys): array
    {
        if ($kind === 'customer') return $this->customers($company, $source, $keys);
        $of = fn (string $table): Builder => DB::table($table)->where('company_id', $company)->where('connect_source_id', $source);
        $said = [];
        if ($kind === 'order') {
            foreach (array_chunk($keys, 500) as $some) foreach ($of('fabric_orders')->whereIn('key', $some)->get(['key', 'number', 'state', 'total', 'currency', 'on_day', 'gone_at', 'is_test']) as $row) {
                $said[$row->key] = ['name' => 'طلب ' . ($row->number ?? $row->key), 'there' => $row->gone_at === null, 'dataset' => 'orders', 'key' => (string) $row->key, 'values' => self::values([
                    'اليوم' => self::day($row->on_day), 'المبلغ' => self::money($row->total, $row->currency), 'الحالة' => Words::word('orders', 'state', $row->state), 'تجربة' => $row->is_test ? 'نعم' : null,
                ])];
            }

            return $said;
        }
        foreach (array_chunk($keys, 300) as $some) {
            $names = array_map(static fn (string $key): string => substr($key, 2), $some);
            $rows = $of('fabric_listings')->where(static fn (Builder $w) => $w->whereIn('product_key', $names)->orWhereIn('variant_key', $names))->orderBy('id')
                ->get(['key', 'product_key', 'variant_key', 'name', 'sku', 'barcode', 'price', 'currency', 'gone_at']);
            foreach ($rows as $row) {
                $key = Told::article((string) $row->product_key, $row->variant_key);
                // القائمُ أولى ممّا ذهب، والأخيرُ أولى ممّا قبله
                if (isset($said[$key]) && $said[$key]['there'] && $row->gone_at !== null) continue;
                $said[$key] = ['name' => $row->name, 'there' => $row->gone_at === null, 'dataset' => 'listings', 'key' => (string) $row->key, 'values' => self::values(['رمز الصنف' => $row->sku, 'الباركود' => $row->barcode, 'السعر' => self::money($row->price, $row->currency)])];
            }
        }

        return array_intersect_key($said, array_flip($keys));
    }

    /**
     * التحويلُ كما يقوله من يدفعه، وحركتُه كما قيّدها البنك. ونصُّ البنك لمن يرى رقمَ الحساب وحدَه.
     *
     * @param  list<string>  $keys
     * @return array<string, array{name: ?string, values: list<array{label: string, value: string}>, there: bool, dataset: string, key: string}>
     */
    private function transfers(string $company, string $source, array $keys, User $reader): array
    {
        $by = $said = [];
        foreach ($keys as $key) {
            [$set, $its] = Transfers::factOf($key);
            $by[$set][] = $its;
        }
        foreach ($by as $set => $its) foreach (array_chunk($its, 500) as $some) {
            $rows = DB::table("fabric_{$set}")->where('company_id', $company)->where('connect_source_id', $source)->whereIn('key', $some)
                ->get(['id', 'key', 'state', 'amount', 'currency', 'reference', 'on_day', 'gone_at', ...($set === 'payouts' ? ['expected_on', 'arrived_on'] : ['kind', 'about'])]);
            $words = $set === 'movements' ? BankWords::of('movements', $rows->whereNotNull('about')->pluck('id')->map(intval(...))->all(), $reader) : [];
            foreach ($rows as $row) {
                $values = $set === 'payouts'
                    ? ['يصل' => self::day($row->arrived_on ?? $row->expected_on)]
                    : ['النوع' => Words::word('movements', 'kind', $row->kind), 'نص البنك' => $row->about === null ? null : ($words[(int) $row->id] ?? (FactScope::seesBankWords($reader) ? 'غير مقروء' : 'لا يظهر لدورك'))];
                $said[($set === 'payouts' ? Transfers::PAYOUT : Transfers::MOVEMENT) . $row->key] = [
                    'name' => ($set === 'payouts' ? 'تحويل ' : 'حركة ') . ($row->reference ?? $row->key), 'there' => $row->gone_at === null, 'dataset' => $set, 'key' => (string) $row->key,
                    'values' => self::values(['اليوم' => self::day($row->on_day), 'المبلغ' => self::money($row->amount, $row->currency), 'الحالة' => Words::word($set, 'state', $row->state), ...$values]),
                ];
            }
        }

        return $said;
    }

    /** البصمةُ لا تنفع قارئاً: يُقال بمَ عُرف وكم طلب @param list<string> $keys @return array<string, array{name: ?string, values: list<array{label: string, value: string}>, there: bool}> */
    private function customers(string $company, string $source, array $keys): array
    {
        $said = [];
        foreach (array_chunk($keys, 500) as $some) {
            $orders = FactScope::forCompany('orders', $company)->where('fabric_orders.connect_source_id', $source)->whereIn('fabric_orders.customer', $some)->groupBy('fabric_orders.customer')->selectRaw('fabric_orders.customer as its, count(*) as orders')->pluck('orders', 'its');
            foreach ($some as $key) $said[$key] = ['name' => self::KNOWN_BY[$key[0] ?? ''] ?? 'معروف برقمه في المتجر', 'there' => isset($orders[$key]), 'values' => self::values(['طلباته' => (string) ($orders[$key] ?? 0)])];
        }

        return $said;
    }

    /**
     * @param  Collection<int, OdooCompany>  $books
     * @param  list<string>  $keys
     * @return array<string, array{name: ?string, values: list<array{label: string, value: string}>, there: bool}>
     */
    private function booked(string $kind, string $connection, Collection $books, array $keys): array
    {
        $said = [];
        foreach (array_chunk(array_map(intval(...), $keys), 500) as $some) {
            if ($kind === 'order') {
                foreach (DB::table('odoo_sales_orders')->whereIn('odoo_company_id', $books->pluck('id'))->where('connection_id', $connection)->whereIn('odoo_id', $some)->get(['odoo_id', 'name', 'state', 'order_day', 'amount_total', 'currency_code', 'removed_at']) as $row) {
                    $said[(string) $row->odoo_id] = ['name' => 'أمر ' . $row->name, 'there' => $row->removed_at === null, 'values' => self::values([
                        'اليوم' => self::day($row->order_day), 'المبلغ' => self::money($row->amount_total, $row->currency_code), 'الحالة' => self::ODOO_STATES[$row->state] ?? $row->state,
                    ])];
                }
            } elseif ($kind === 'product') {
                foreach (DB::table('odoo_products')->where('connection_id', $connection)->whereIn('odoo_id', $some)->get(['odoo_id', 'name', 'default_code', 'barcode', 'removed_at']) as $row) {
                    $said[(string) $row->odoo_id] = ['name' => $row->name, 'there' => $row->removed_at === null, 'values' => self::values(['رمز الصنف' => $row->default_code, 'الباركود' => $row->barcode])];
                }
            } else {
                foreach (DB::table('odoo_partners')->where('connection_id', $connection)->whereIn('odoo_id', $some)->get(['odoo_id', 'name']) as $row) $said[(string) $row->odoo_id] = ['name' => $row->name, 'there' => true, 'values' => []];
            }
        }

        return $said;
    }

    /** المبلغُ وعملتُه كما يُقرآن. وقبل السالب علامةُ يسارٍ (LRM) فلا تقفز إشارتُه إلى آخره في سطرٍ عربيّ */
    public static function money(mixed $amount, ?string $currency): ?string
    {
        if ($amount === null) return null;
        $iso = $currency === null ? null : CurrencyCode::iso($currency);
        if ($iso === null) return (string) $amount;
        $its = Money::of((string) $amount, $iso)->forHumans();

        return (str_starts_with($its, '−') ? "\u{200E}" : '') . $its . ' ' . CurrencyCode::label($iso);
    }

    private static function day(?string $day): ?string
    {
        return $day === null ? null : substr($day, 0, 10);
    }

    /** @param array<string, ?string> $its @return list<array{label: string, value: string}> ما قاله وحدَه */
    private static function values(array $its): array
    {
        $said = [];
        foreach ($its as $label => $value) if ($value !== null && $value !== '') $said[] = ['label' => $label, 'value' => (string) $value];

        return $said;
    }
}
