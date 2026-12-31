<?php

namespace App\Support\Fabric\Identity;

use App\Models\Mirror\OdooCompany;
use App\Support\Fabric\FactScope;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * يجمع ما تقوله المفاتيحُ عن نفسها الآن: من حقائق مصادر الشركة، ومن مرآة أودو لشركاتها فيه. لا يحكم ولا يكتب.
 *
 * والمرآةُ يُشار إلى صفّها برقمه ولا يُنسخ منها إلا ما يُقارَن. بلا مرآةٍ مفعَّلةٍ لا يُقرأ منها شيء.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Identity/Told.php
 */
final class Told
{
    private const AT_ONCE = 250;

    private const PAGE = 2000;

    /** @var array<string, Collection<int, OdooCompany>> */
    private array $books = [];

    /** ما تغيّر الربطُ أو القدرةُ بين تشغيلٍ وآخر: يُسأل عنه من جديد */
    public function afresh(): void
    {
        $this->books = [];
    }

    /** أتُقرأ مرآةُ أودو لهذه الشركة الآن؟ */
    public function hasBooks(string $company): bool
    {
        return $this->books($company)->isNotEmpty();
    }

    // ── الطلبات ──

    /**
     * أرقامُ الطلبات التي يسمّيها أودو، دفعةً بعد دفعة: ما ليس فيها لا يُقارَن بشيء.
     *
     * @return Generator<int, list<string>>
     */
    public function numbersInBooks(string $company): Generator
    {
        for ($after = ''; $this->hasBooks($company);) {
            $some = $this->bookedOrders($company)->where('client_ref', '>', $after)->distinct()->orderBy('client_ref')->limit(500)->pluck('client_ref')->map('strval')->all();
            if ($some === []) return;
            $after = $some[count($some) - 1];
            yield $some;
            if (count($some) < 500) return;
        }
    }

    /**
     * وما جدّ منها وحده: طلبٌ دخل أو أمرٌ استُورد منذ تلك اللحظة.
     *
     * @return Generator<int, list<string>>
     */
    public function numbersSince(string $company, string $since): Generator
    {
        if (! $this->hasBooks($company)) return;
        $numbers = [];
        // أوقاتُ المرآة بتوقيت المنشأة، وأوقاتُ الحقائق عالميّة
        $local = CarbonImmutable::parse($since, 'UTC')->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
        foreach ($this->bookedOrders($company)->whereNotNull('client_ref')->where('updated_at', '>=', $local)->distinct()->pluck('client_ref') as $one) $numbers[(string) $one] = true;
        foreach (FactScope::forCompany('orders', $company)->where('fabric_orders.taken_at', '>=', $since)->whereNotNull('fabric_orders.number')->select(['fabric_orders.id', 'fabric_orders.number'])->lazyById(self::PAGE, 'fabric_orders.id', 'id') as $one) {
            if (($number = Plain::number($one->number)) !== null) $numbers[$number] = true;
        }
        foreach (array_chunk(array_map('strval', array_keys($numbers)), 500) as $some) yield $some;
    }

    /**
     * الطلباتُ بهذه الأرقام: في المتاجر، وفي أوامر أودو.
     *
     * @param  list<string>  $numbers
     * @return array<string, Said>
     */
    public function ordersNumbered(string $company, array $numbers, bool $inBooks = true): array
    {
        $said = [];
        foreach (array_chunk($numbers, self::AT_ONCE) as $some) {
            $these = array_flip($some);
            $spelled = array_merge([], ...array_map(Plain::spellings(...), $some));
            foreach ($this->orders($company)->whereIn('fabric_orders.number', $spelled)->get() as $row) {
                $one = self::order($row);
                if (isset($these[$one->code])) $said[$one->ref] = $one;
            }
            if (! $inBooks || ! $this->hasBooks($company)) continue;
            foreach ($this->bookedOrders($company)->whereIn('client_ref', $some)->orderBy('id')->get(self::BOOKED) as $row) {
                $one = self::booked($row);
                $said[$one->ref] = $one;
            }
        }

        return $said;
    }

    /**
     * الطلباتُ التي تسمّي طلباً عند سوقٍ آخر، بالرقم الذي تسمّيه.
     *
     * @return array<array-key, list<Said>>
     */
    public function ordersNaming(string $company): array
    {
        $by = [];
        $rows = $this->orders($company)->whereNotNull('fabric_orders.refs->marketplace')->lazyById(self::PAGE, 'fabric_orders.id', 'id');
        foreach ($rows as $row) if (($one = self::order($row))->other !== null) $by[$one->other][] = $one;

        return $by;
    }

    /**
     * @param  list<string>  $keys  مطبَّعةً
     * @return array<string, Said> طلباتُ المتاجر التي هذا رقمُها أو مفتاحُها
     */
    public function ordersCalled(string $company, array $keys): array
    {
        $said = $this->ordersNumbered($company, $keys, inBooks: false);
        $these = array_flip($keys);
        foreach (array_chunk($keys, self::AT_ONCE) as $some) {
            $loud = array_values(array_unique([...$some, ...array_map(mb_strtoupper(...), $some)]));
            foreach ($this->orders($company)->whereIn('fabric_orders.key', $loud)->get() as $row) {
                $one = self::order($row);
                if (isset($these[mb_strtolower($one->key)])) $said[$one->ref] = $one;
            }
        }

        return $said;
    }

    /**
     * @param  list<string>  $refs
     * @return array<string, Said> ما يُقال منها الآن
     */
    public function ordersOf(string $company, array $refs): array
    {
        $said = [];
        foreach (self::byOrigin($refs) as $origin => $keys) {
            foreach (array_chunk($keys, 500) as $some) {
                $source = Said::sourceOf($origin);
                if ($source !== null) {
                    foreach ($this->orders($company)->where('fabric_orders.connect_source_id', $source)->whereIn('fabric_orders.key', $some)->get() as $row) $said[$origin . '|' . $row->key] = self::order($row);
                } elseif ($this->hasBooks($company)) {
                    foreach ($this->bookedOrders($company)->where('connection_id', substr($origin, 5))->whereIn('odoo_id', array_map('intval', $some))->get(self::BOOKED) as $row) $said[$origin . '|' . $row->odoo_id] = self::booked($row);
                }
            }
        }

        return $said;
    }

    // ── الأصناف ──

    /**
     * كلُّ صنفٍ معروضٍ في متجر، وكلُّ صنفٍ في أودو تتعامل به هذه الشركة.
     *
     * @return array<string, Said>
     */
    public function products(string $company): array
    {
        $told = [];
        $rows = FactScope::forCompany('listings', $company)->select(array_map(static fn (string $one): string => "fabric_listings.{$one}", ['id', 'connect_source_id', 'product_key', 'variant_key', 'sku', 'barcode', 'name', 'price', 'currency']))
            ->lazyById(self::PAGE, 'fabric_listings.id', 'id');
        // الصنفُ قد يُعرض في أكثرَ من مكان: ما قيل أخيراً يقوم، وما سكت عنه الأخيرُ يبقى
        foreach ($rows as $row) {
            $ref = "source:{$row->connect_source_id}|" . self::article($row->product_key, $row->variant_key);
            $told[$ref] = array_filter((array) $row, static fn (mixed $it): bool => $it !== null && $it !== '') + ($told[$ref] ?? []);
        }
        $said = [];
        foreach ($told as $ref => $row) {
            [$origin, $key] = Said::parts($ref);
            $said[$ref] = new Said($origin, $key, $row['name'] ?? null, Plain::name($row['name'] ?? null), Plain::code($row['sku'] ?? null), Plain::gtin($row['barcode'] ?? null), (string) $row['product_key'],
                isset($row['price']) ? (string) $row['price'] : null, $row['currency'] ?? null);
        }
        foreach ($this->bookedProducts($company) as $row) {
            $one = new Said("odoo:{$row->connection_id}", (string) $row->odoo_id, $row->name, Plain::name($row->name), Plain::code($row->default_code), Plain::gtin($row->barcode));
            $said[$one->ref] = $one;
        }

        return $said;
    }

    /** مفتاحُ الصنف: شكلُه إن كان له، وإلا رقمُه */
    public static function article(string $product, ?string $variant): string
    {
        return $variant === null || $variant === '' ? "p:{$product}" : "v:{$variant}";
    }

    // ── العملاء ──

    /**
     * من طلب ومن هو في أودو، لكلِّ طلبٍ رُبط بأمره. البصمةُ وحدها، ولا اسمَ يُقرأ.
     *
     * @return Generator<int, array{source: string, customer: string, connection: string, partner: int}>
     */
    public function customersOfLinkedOrders(string $company): Generator
    {
        for ($after = 0; $this->hasBooks($company);) {
            $things = DB::table('fabric_entity_links')->where('company_id', $company)->where('kind', 'order')->whereNotNull('live_key')->where('fabric_entity_id', '>', $after)
                ->distinct()->orderBy('fabric_entity_id')->limit(500)->pluck('fabric_entity_id')->all();
            if ($things === []) return;
            $after = (int) $things[count($things) - 1];
            $its = [];
            foreach (DB::table('fabric_entity_links')->where('company_id', $company)->whereIn('fabric_entity_id', $things)->whereNotNull('live_key')->orderBy('id')->get(['fabric_entity_id', 'origin', 'key']) as $row) {
                $its[(int) $row->fabric_entity_id][Said::sourceOf($row->origin) === null ? 'books' : 'shops'][] = "{$row->origin}|{$row->key}";
            }
            $its = array_filter($its, static fn (array $one): bool => count($one) === 2);
            $customers = $this->valueOf($company, array_merge([], ...array_column($its, 'shops')), 'customer');
            $partners = $this->partnersOf($company, array_merge([], ...array_column($its, 'books')));
            foreach ($its as $one) {
                foreach ($one['shops'] as $shop) foreach ($one['books'] as $book) {
                    if (! isset($customers[$shop], $partners[$book])) continue;
                    yield ['source' => (string) Said::sourceOf(Said::parts($shop)[0]), 'customer' => $customers[$shop], 'connection' => substr(Said::parts($book)[0], 5), 'partner' => $partners[$book]];
                }
            }
        }
    }

    // ── ما يُبحث عنه ──

    /**
     * مفاتيحُ ما يحمل هذا الرقمَ أو الرمزَ أو يبدأ به اسمُه، بأصلها.
     *
     * @return array<string, list<string>>
     */
    public function named(string $company, string $kind, string $search): array
    {
        $by = [];
        $most = 200;
        if ($kind === 'order') {
            $number = (string) Plain::number($search);
            foreach ($this->ordersCalled($company, [$number]) as $one) $by[$one->origin][] = $one->key;
            if ($this->hasBooks($company)) foreach ($this->bookedOrders($company)->where(static fn (Builder $w) => $w->where('client_ref', $number)->orWhere('name', $search))->orderBy('id')->limit($most)->get(['connection_id', 'odoo_id']) as $row) $by["odoo:{$row->connection_id}"][] = (string) $row->odoo_id;
        } elseif ($kind === 'product') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $rows = FactScope::forCompany('listings', $company)->where(static fn (Builder $w) => $w->where('fabric_listings.sku', $search)->orWhere('fabric_listings.barcode', $search)->orWhere('fabric_listings.name', 'like', $like))
                ->orderBy('fabric_listings.id')->limit($most)->get(['fabric_listings.connect_source_id', 'fabric_listings.product_key', 'fabric_listings.variant_key']);
            foreach ($rows as $row) $by["source:{$row->connect_source_id}"][] = self::article((string) $row->product_key, $row->variant_key);
        }

        return array_map(static fn (array $keys): array => array_values(array_unique($keys)), $by);
    }

    // ── ما ذهب ──

    /**
     * أيُّها نعرف أنه ذهب؟ ما لا أثرَ له هنا (انتهت مدّةُ حفظه، أو أُطفئت مرآتُه) لا يُقال عنه شيء.
     *
     * @param  list<string>  $refs
     * @return array<string, true>
     */
    public function gone(string $company, string $kind, array $refs): array
    {
        $gone = [];
        foreach (self::byOrigin($refs) as $origin => $keys) {
            $source = Said::sourceOf($origin);
            if ($source === null && ! $this->hasBooks($company)) continue;
            foreach (array_chunk($keys, 500) as $some) {
                if ($source === null) {
                    $table = $kind === 'order' ? 'odoo_sales_orders' : 'odoo_products';
                    $rows = DB::table($table)->where('connection_id', substr($origin, 5))->whereIn('odoo_id', array_map('intval', $some))->whereNotNull('removed_at')
                        ->when($kind === 'order', fn (Builder $q) => $q->whereIn('odoo_company_id', $this->books($company)->pluck('id')))->pluck('odoo_id');
                    foreach ($rows as $key) $gone["{$origin}|{$key}"] = true;
                } elseif ($kind === 'order') {
                    $rows = DB::table('fabric_orders')->where('company_id', $company)->where('connect_source_id', $source)->whereIn('key', $some)->where(fn (Builder $w) => $w->whereNotNull('gone_at')->orWhere('is_test', true))->pluck('key');
                    foreach ($rows as $key) $gone["{$origin}|{$key}"] = true;
                } else {
                    // الصنفُ ذهب إن ذهب كلُّ عرضٍ له
                    $names = array_map(static fn (string $key): string => substr($key, 2), $some);
                    $rows = DB::table('fabric_listings')->where('company_id', $company)->where('connect_source_id', $source)->where(fn (Builder $w) => $w->whereIn('product_key', $names)->orWhereIn('variant_key', $names))->get(['product_key', 'variant_key', 'gone_at']);
                    $stands = [];
                    foreach ($rows as $row) $stands[self::article($row->product_key, $row->variant_key)] = ($stands[self::article($row->product_key, $row->variant_key)] ?? false) || $row->gone_at === null;
                    foreach ($some as $key) if (($stands[$key] ?? true) === false) $gone["{$origin}|{$key}"] = true;
                }
            }
        }

        return $gone;
    }

    // ── الأسئلة ──

    /** @var list<string> */
    private const BOOKED = ['connection_id', 'odoo_id', 'name', 'client_ref', 'amount_total', 'currency_code', 'order_day'];

    private function orders(string $company): Builder
    {
        return FactScope::forCompany('orders', $company)->orderBy('fabric_orders.id')
            ->select(array_map(static fn (string $one): string => "fabric_orders.{$one}", ['id', 'connect_source_id', 'key', 'number', 'refs', 'total', 'currency', 'on_day']));
    }

    private function bookedOrders(string $company): Builder
    {
        return DB::table('odoo_sales_orders')->whereIn('odoo_company_id', $this->books($company)->pluck('id'))->whereNull('removed_at');
    }

    /**
     * الاتصالُ الواحدُ قد يجمع شركاتٍ والأصنافُ فيه بلا شركة: حيث فيه أكثرُ من شركةٍ لا يُؤخذ إلا صنفٌ له حركةٌ في شركات
     * هذه.
     *
     * @return iterable<\stdClass>
     */
    private function bookedProducts(string $company): iterable
    {
        foreach ($this->books($company)->groupBy('connection_id') as $connection => $mine) {
            $isShared = OdooCompany::query()->where('connection_id', $connection)->whereNull('removed_at')->count() > $mine->count();
            $moved = static fn (string $table): \Closure => static fn (Builder $w) => $w->selectRaw('1')->from("{$table} as s")->whereColumn('s.product_odoo_id', 'odoo_products.odoo_id')
                ->whereColumn('s.connection_id', 'odoo_products.connection_id')->whereIn('s.odoo_company_id', $mine->pluck('id'));
            yield from DB::table('odoo_products')->where('connection_id', $connection)->whereNull('removed_at')
                ->when($isShared, static fn (Builder $q) => $q->where(static fn (Builder $w) => $w->whereExists($moved('odoo_sales_order_lines'))->orWhereExists($moved('odoo_invoice_lines'))->orWhereExists($moved('odoo_stock_levels'))->orWhereExists($moved('odoo_purchase_order_lines'))))
                ->select(['id', 'connection_id', 'odoo_id', 'name', 'default_code', 'barcode'])->lazyById(self::PAGE);
        }
    }

    /**
     * @param  list<string>  $refs  طلباتُ متاجر
     * @return array<string, string>
     */
    private function valueOf(string $company, array $refs, string $field): array
    {
        $values = [];
        foreach (self::byOrigin($refs) as $origin => $keys) {
            foreach (array_chunk($keys, 500) as $some) {
                foreach (FactScope::forCompany('orders', $company)->where('fabric_orders.connect_source_id', Said::sourceOf($origin))->whereIn('fabric_orders.key', $some)->whereNotNull("fabric_orders.{$field}")->get(['fabric_orders.key as its_key', "fabric_orders.{$field} as told"]) as $row) {
                    $values["{$origin}|{$row->its_key}"] = (string) $row->told;
                }
            }
        }

        return $values;
    }

    /**
     * صاحبُ كلِّ أمرٍ في أودو، بسجلّه التجاريّ إن كان عنواناً أو جهةَ اتصالٍ لغيره.
     *
     * @param  list<string>  $refs
     * @return array<string, int>
     */
    private function partnersOf(string $company, array $refs): array
    {
        $partners = [];
        foreach (self::byOrigin($refs) as $origin => $keys) {
            foreach (array_chunk($keys, 500) as $some) {
                $rows = DB::table('odoo_sales_orders as o')->leftJoin('odoo_partners as p', static fn ($join) => $join->on('p.connection_id', '=', 'o.connection_id')->on('p.odoo_id', '=', 'o.partner_odoo_id'))
                    ->whereIn('o.odoo_company_id', $this->books($company)->pluck('id'))->where('o.connection_id', substr($origin, 5))->whereIn('o.odoo_id', array_map('intval', $some))->whereNull('o.removed_at')->whereNotNull('o.partner_odoo_id')
                    ->selectRaw('o.odoo_id as its_key, coalesce(p.commercial_odoo_id, o.partner_odoo_id) as partner')->get();
                foreach ($rows as $row) $partners["{$origin}|{$row->its_key}"] = (int) $row->partner;
            }
        }

        return $partners;
    }

    /** @return Collection<int, OdooCompany> */
    private function books(string $company): Collection
    {
        return $this->books[$company] ??= MirrorScope::forCompany($company);
    }

    private static function order(object $row): Said
    {
        $refs = $row->refs === null ? [] : (array) json_decode((string) $row->refs, true);
        $named = isset($refs['marketplace']) && is_scalar($refs['marketplace']) ? Plain::number((string) $refs['marketplace']) : null;

        return new Said("source:{$row->connect_source_id}", (string) $row->key, $row->number ?? (string) $row->key, null, Plain::number($row->number), $named, null, (string) $row->total, (string) $row->currency, substr((string) $row->on_day, 0, 10));
    }

    private static function booked(object $row): Said
    {
        return new Said("odoo:{$row->connection_id}", (string) $row->odoo_id, $row->name, null, $row->client_ref, null, null, $row->amount_total === null ? null : (string) $row->amount_total, $row->currency_code, $row->order_day === null ? null : substr((string) $row->order_day, 0, 10));
    }

    /**
     * @param  list<string>  $refs
     * @return array<string, list<string>>
     */
    private static function byOrigin(array $refs): array
    {
        $by = [];
        foreach (array_unique($refs) as $ref) {
            [$origin, $key] = Said::parts($ref);
            $by[$origin][] = $key;
        }
        ksort($by);

        return $by;
    }
}
