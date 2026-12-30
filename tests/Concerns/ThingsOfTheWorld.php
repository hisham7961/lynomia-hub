<?php

namespace Tests\Concerns;

use App\Models\Company;
use App\Models\Connect\ConnectSource;
use App\Models\Fabric\FabricEntity;
use App\Models\Fabric\FabricEntityLink;
use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Models\User;
use App\Support\Fabric\Contracts\Reference;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Identity\Decision;
use App\Support\Fabric\Identity\DecisionRefused;
use App\Support\Fabric\Identity\Matcher;
use App\Support\Fabric\Identity\Proposed;
use App\Support\Fabric\Identity\Things;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** ما تقوله مصادرُ `FabricWorld` ومرآةُ أودو عن الأصناف والطلبات والعملاء، وما يُسأل عنها. كلُّه مخترع */
trait ThingsOfTheWorld
{
    /** باركودٌ صحيحُ خانةِ التحقّق، وليس لأحد */
    protected const BAR_CODE = '9501101530003';

    private int $inBooks = 100;

    /** @param array<string, mixed> $as */
    protected function offers(ConnectSource $source, string $key, array $as = [], ?string $seen = null): void
    {
        $this->takeIn($source, 'listings', new Row($key, CarbonImmutable::parse($seen ?? '2026-03-02T10:00:00Z'), ['product_key' => $key, 'name' => 'صنف ' . $key, 'state' => 'live', 'price' => '5', 'currency' => 'KWD', ...$as]));
    }

    /**
     * @param  array<string, mixed>  $as
     * @param  list<array<string, mixed>>  $lines
     */
    protected function sells(ConnectSource $source, string $key, array $as = [], array $lines = [], ?string $seen = null): void
    {
        $this->takeIn($source, 'orders', new Row($key, CarbonImmutable::parse($seen ?? '2026-03-02T10:00:00Z'), ['number' => $key, 'placed_at' => '2026-03-02T09:00:00Z', 'state' => 'completed', 'currency' => 'KWD', 'total' => '12.500', ...$as], ['order_lines' => $lines]));
    }

    // ── المال ──

    /** تحويلٌ من مزوّد دفع @param array<string, mixed> $as @param list<array<string, mixed>> $lines */
    protected function pays(ConnectSource $source, string $key, string $day, string $amount, array $as = [], array $lines = [], ?string $seen = null): void
    {
        $this->takeIn($source, 'payouts', new Row($key, CarbonImmutable::parse($seen ?? "{$day}T10:00:00Z"), $as + ['state' => 'paid', 'made_on' => $day, 'amount' => $amount, 'currency' => 'KWD', 'reference' => "PO-{$key}"], ['payout_items' => $lines]));
    }

    /** حركةٌ في البنك @param array<string, mixed> $as */
    protected function moves(ConnectSource $bank, string $key, string $day, string $amount, array $as = [], ?string $seen = null): void
    {
        $this->takeIn($bank, 'movements', new Row($key, CarbonImmutable::parse($seen ?? "{$day}T10:00:00Z"), $as + ['state' => 'booked', 'booked_on' => $day, 'amount' => $amount, 'currency' => 'KWD', 'kind' => 'transfer']));
    }

    /** دفعةُ عميلٍ عند مزوّد دفع @param array<string, mixed> $as */
    protected function charged(ConnectSource $source, string $key, string $day, string $amount, array $as = [], ?string $seen = null): void
    {
        $this->takeIn($source, 'charges', new Row($key, CarbonImmutable::parse($seen ?? "{$day}T10:00:00Z"), $as + ['state' => 'captured', 'way' => 'card', 'amount' => $amount, 'captured' => $amount, 'currency' => 'KWD', 'made_at' => "{$day}T09:00:00Z"]));
    }

    // ── مرآةُ أودو ──

    /** شركةٌ في أودو مربوطةٌ بهذه، ومرآتُها مفعَّلة */
    protected function booksOf(Company $company, ?string $connection = null, int $odooId = 1): OdooCompany
    {
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $company->id, true, 'تجربة');
        $connection ??= (string) OdooConnection::create(['name' => 'أودو المخترع', 'url' => 'https://odoo.example.test', 'db' => 'x', 'username' => 'r@example.test'])->id;

        return OdooCompany::create(['connection_id' => $connection, 'odoo_id' => $odooId, 'name' => 'دفاتر مخترعة', 'currency_code' => 'KWD', 'company_id' => $company->id]);
    }

    /** أمرٌ في أودو، ورقمُه فيه @param array<string, mixed> $as */
    protected function booked(OdooCompany $books, ?string $ref, string $total = '12.5', array $as = []): string
    {
        $id = $this->inBooks++;
        DB::table('odoo_sales_orders')->insert($as + ['id' => (string) Str::uuid(), 'connection_id' => $books->connection_id, 'odoo_company_id' => $books->id, 'odoo_id' => $id, 'name' => "S{$id}", 'client_ref' => $ref,
            'state' => 'sale', 'order_day' => '2026-03-02', 'currency_code' => 'KWD', 'amount_total' => $total, 'amount_untaxed' => $total, 'partner_odoo_id' => 7, 'created_at' => now(), 'updated_at' => now()]);

        return (string) $id;
    }

    protected function article(OdooCompany $books, string $name, ?string $code = null, ?string $barcode = null): string
    {
        $id = $this->inBooks++;
        DB::table('odoo_products')->insert(['id' => (string) Str::uuid(), 'connection_id' => $books->connection_id, 'odoo_id' => $id, 'name' => $name, 'default_code' => $code, 'barcode' => $barcode, 'created_at' => now(), 'updated_at' => now()]);

        return (string) $id;
    }

    protected function partner(OdooCompany $books, string $name, ?int $commercial = null): int
    {
        $id = $this->inBooks++;
        DB::table('odoo_partners')->insert(['id' => (string) Str::uuid(), 'connection_id' => $books->connection_id, 'odoo_id' => $id, 'name' => $name, 'commercial_odoo_id' => $commercial ?? $id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    // ── ما وُجد ──

    protected function look(Company $company, string $kind, ?CarbonImmutable $since = null): Proposed
    {
        return $this->app->make(Matcher::class)->propose((string) $company->id, $kind, $since);
    }

    protected static function odoo(OdooCompany $books): string
    {
        return "odoo:{$books->connection_id}";
    }

    /** على أيِّ شيءٍ يقوم مفتاح */
    protected function thingOf(Company $company, string $kind, ConnectSource|OdooCompany $origin, string $key): ?int
    {
        return Things::linkedTo((string) $company->id, new Reference($kind, $origin instanceof ConnectSource ? "source:{$origin->id}" : self::odoo($origin), $key))?->id;
    }

    /** @return Collection<int, FabricEntityLink> */
    protected function questions(Company $company, string $state = FabricEntityLink::PROPOSED): Collection
    {
        return FabricEntityLink::query()->where('company_id', $company->id)->where('state', $state)->whereNull('valid_to')->orderBy('id')->get()->toBase();
    }

    /** @return array<string, int> أيُّ مفتاحٍ على أيِّ شيء، لكلِّ ما يقوم */
    protected function hanging(Company $company, string $kind): array
    {
        return DB::table('fabric_entity_links')->where('company_id', $company->id)->where('kind', $kind)->whereNotNull('live_key')->orderBy('origin')->orderBy('key')->get()
            ->mapWithKeys(static fn (object $one): array => ["{$one->origin}|{$one->key}" => (int) $one->fabric_entity_id])->all();
    }

    protected function thing(int $id): FabricEntity
    {
        return FabricEntity::query()->findOrFail($id);
    }

    protected function decides(int $thing, string $why = 'قارنّا العبوتين', ?User $by = null, ?int $lock = null): Decision
    {
        return new Decision($by ?? $this->owner, $why, $lock ?? $this->thing($thing)->lock_version);
    }

    protected function things(): Things
    {
        return $this->app->make(Things::class);
    }

    protected function assertRefused(string $why, \Closure $work): void
    {
        try {
            $work();
        } catch (DecisionRefused $no) {
            $this->assertSame($why, $no->why);

            return;
        }
        $this->fail('نُفّذ القرار.');
    }

    /** @return list<string> */
    protected static function codes(array $some): array
    {
        $codes = array_column($some, 'code');
        sort($codes);

        return $codes;
    }
}
