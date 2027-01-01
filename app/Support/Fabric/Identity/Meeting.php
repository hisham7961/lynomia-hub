<?php

namespace App\Support\Fabric\Identity;

use App\Models\Fabric\FabricEntityChange;
use App\Models\User;
use App\Support\Fabric\FactScope;
use App\Support\Sources\MirrorScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * عميلُ متجرٍ وعميلُ أودو يضعهما شخصٌ جنباً إلى جنب، فيقول إنهما واحد. لا اقتراحَ هنا: بريدُ عميل أودو وهاتفُه لا يُقرآن، والاسمُ
 * والرقمُ لا يقولان من هو أحد.
 *
 * عميلُ المتجر يُعرف بطلبٍ له لا باسمه، فليس عندنا له اسم. وعميلُ أودو لا يُعرض إلا بمستندٍ له في شركةٍ يقرؤها السائل:
 * الاتصالُ الواحدُ قد يجمع شركات.
 */
final class Meeting
{
    private const MOST = 10;

    private const DOCUMENTS = 5;

    public function __construct(private readonly Desk $desk, private readonly Sides $sides, private readonly Told $told, private readonly Things $things) {}

    /** أيربط العملاءَ في هذه الشركة؟ يقرّر، ويرى أسماءَ العملاء ومرآةَ أودو */
    public static function may(?User $u, string $company): bool
    {
        return Desk::mayDecide($u, $company) && in_array('customer', Desk::kinds($u, $company), true) && MirrorScope::seesCustomers($u) && MirrorScope::sources($u, [$company])->isNotEmpty();
    }

    /** طلباتُ المتاجر بهذا الرقم، ولصاحب كلٍّ منها بصمةٌ يُعرف بها @return list<array{pick: string, name: string, where: string, values: list<array{label: string, value: string}>}> */
    public function orders(User $by, string $company, string $number): array
    {
        $number = (string) Plain::number($number);
        if ($number === '' || ! self::may($by, $company)) return [];
        $refs = array_keys(array_slice($this->told->ordersCalled($company, [$number]), 0, self::MOST, true));

        return array_values(array_map(static fn (array $one): array => ['pick' => $one['source'] . '|' . $one['key'], 'name' => (string) $one['name'], 'where' => $one['where'], 'values' => $one['values']],
            array_filter($this->sides->of($company, 'order', $refs, $by), fn (array $one): bool => $one['source'] !== null && $one['key'] !== null && $this->customerOf($company, $one['source'] . '|' . $one['key']) !== null)));
    }

    /** عملاءُ أودو بهذا الاسم أو رقم المستند @return list<array{pick: string, name: string, where: string}> */
    public function partners(User $by, string $company, string $search): array
    {
        $search = trim($search);
        if (mb_strlen($search) < 2 || ! self::may($by, $company)) return [];
        $books = MirrorScope::sources($by, [$company]);
        $found = [];
        foreach ($books->groupBy('connection_id') as $connection => $mine) {
            $ids = $mine->pluck('id')->all();
            $has = static fn (string $table): \Closure => static fn (Builder $w) => $w->selectRaw('1')->from("{$table} as d")->whereColumn('d.partner_odoo_id', 'odoo_partners.odoo_id')
                ->where('d.connection_id', $connection)->whereIn('d.odoo_company_id', $ids)->whereNull('d.removed_at');
            $named = static fn (string $table): \Closure => static fn (Builder $w) => $has($table)($w)->where('d.name', $search);
            $rows = DB::table('odoo_partners')->where('connection_id', $connection)->whereNull('removed_at')
                ->where(static fn (Builder $w) => $w->whereExists($has('odoo_sales_orders'))->orWhereExists($has('odoo_invoices')))
                ->where(static fn (Builder $w) => $w->where('name', 'like', '%' . addcslashes($search, '%_\\') . '%')->orWhereExists($named('odoo_sales_orders'))->orWhereExists($named('odoo_invoices')))
                ->orderBy('name')->orderBy('odoo_id')->limit(self::MOST)->get(['odoo_id', 'name']);
            foreach ($rows as $row) $found[] = ['pick' => "{$connection}|{$row->odoo_id}", 'name' => (string) $row->name, 'where' => 'أودو · ' . $mine->pluck('name')->implode('، ')];
        }

        return array_slice($found, 0, self::MOST);
    }

    /**
     * الطرفان كما يُعرضان، أو null إن لم يكن أحدُهما هنا.
     *
     * @return ?array{sides: list<array<string, mixed>>, same: bool, warn: ?string, seen: string}
     */
    public function pair(User $by, string $company, string $order, string $partner): ?array
    {
        if (! self::may($by, $company) || ($its = $this->said($by, $company, $order, $partner)) === null) return null;
        [$shop, $book] = $its;
        $sides = [];
        foreach ([$shop, $book] as $i => $one) {
            $thing = $this->desk->thingOf($by, $company, 'customer', $one->ref);
            $sides[] = ['part' => $this->sides->of($company, 'customer', [$one->ref], $by)[$one->ref], 'with' => array_values(array_filter($thing['parts'] ?? [], static fn (array $p): bool => $p['ref'] !== $one->ref)),
                'documents' => $i === 0 ? $this->ordersOf($company, $one) : $this->papersOf($by, $company, $one), 'thing' => $thing === null ? null : [$thing['id'], $thing['lock']]];
        }
        $refs = array_map(static fn (array $side): array => array_column($side['with'], 'ref'), $sides);
        $isSame = in_array($book->ref, $refs[0], true);
        // من يُربط ومعه غيرُه يأتي به: يُقال قبل أن يُقرَّر
        $with = count($refs[0]) + count($refs[1]);
        $warn = $isSame || $with === 0 ? null : 'أحدهما مربوط بغيره من قبل، فيصير الجميع عميلاً واحداً.';

        return ['sides' => $sides, 'same' => $isSame, 'warn' => $warn, 'seen' => substr(hash('sha256', (string) json_encode([$company, $shop->ref, $book->ref, $sides], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 32)];
    }

    /** هما واحد، على ما عُرض وبسببه. ويُرجَع عنه من «ما قُرّر» */
    public function join(User $by, string $company, string $order, string $partner, string $why, string $seen): FabricEntityChange
    {
        if (! self::may($by, $company)) throw new DecisionRefused('hidden_side', 403);
        $pair = $this->pair($by, $company, $order, $partner);
        $its = $pair === null ? null : $this->said($by, $company, $order, $partner);
        if ($pair === null || $its === null) throw new DecisionRefused('is_unknown', 404);
        if ($pair['same']) throw new DecisionRefused('is_the_same');
        foreach ($pair['sides'] as $side) foreach ([$side['part'], ...$side['with']] as $part) if ($part['hidden'] !== null) throw new DecisionRefused('hidden_side', 403);
        if (! hash_equals($pair['seen'], $seen)) throw new DecisionRefused('changed_meanwhile', 409);

        return $this->things->join($company, 'customer', $its[0], $its[1], $by, $why);
    }

    /** @return ?array{0: Said, 1: Said} */
    private function said(User $by, string $company, string $order, string $partner): ?array
    {
        $customer = $this->customerOf($company, $order);
        [$connection, $id] = Said::parts($partner);
        if ($customer === null || preg_match('/^[1-9]\d{0,17}$/D', $id) !== 1) return null;
        $books = MirrorScope::sources($by, [$company])->where('connection_id', $connection)->pluck('id')->all();
        $book = new Said("odoo:{$connection}", $id);
        if ($books === [] || ! DB::table('odoo_partners')->where('connection_id', $connection)->where('odoo_id', (int) $id)->whereNull('removed_at')->exists() || $this->papers($books, $id) === []) return null;

        return [new Said('source:' . Said::parts($order)[0], $customer), $book];
    }

    /** بصمةُ صاحب هذا الطلب. ومن نُسي لا يُبحث عنه */
    private function customerOf(string $company, string $order): ?string
    {
        [$source, $key] = Said::parts($order);
        $its = FactScope::forCompany('orders', $company)->where('fabric_orders.connect_source_id', $source)->where('fabric_orders.key', $key)->value('fabric_orders.customer');

        return $its === null || $its === '' || ((string) $its)[0] === 'x' ? null : (string) $its;
    }

    /** @return list<array{name: string, day: ?string, amount: ?string}> */
    private function ordersOf(string $company, Said $customer): array
    {
        return array_values(FactScope::forCompany('orders', $company)->where('fabric_orders.connect_source_id', $customer->source())->where('fabric_orders.customer', $customer->key)
            ->orderByDesc('fabric_orders.on_day')->orderByDesc('fabric_orders.id')->limit(self::DOCUMENTS)->get(['fabric_orders.key', 'fabric_orders.number', 'fabric_orders.on_day', 'fabric_orders.total', 'fabric_orders.currency'])
            ->map(static fn (object $o): array => ['name' => 'طلب ' . ($o->number ?? $o->key), 'day' => $o->on_day === null ? null : substr((string) $o->on_day, 0, 10), 'amount' => Sides::money($o->total, $o->currency)])->all());
    }

    /** @return list<array{name: string, day: ?string, amount: ?string}> */
    private function papersOf(User $by, string $company, Said $partner): array
    {
        return $this->papers(MirrorScope::sources($by, [$company])->where('connection_id', substr($partner->origin, 5))->pluck('id')->all(), $partner->key);
    }

    /** @param list<string> $books @return list<array{name: string, day: ?string, amount: ?string}> أوامرُه وفواتيرُه في هذه الدفاتر وحدَها، الأحدثُ أولاً */
    private function papers(array $books, string $partner): array
    {
        $its = [];
        foreach (['odoo_sales_orders' => ['order_day', 'أمر '], 'odoo_invoices' => ['invoice_day', 'فاتورة ']] as $table => [$day, $word]) {
            $rows = DB::table($table)->whereIn('odoo_company_id', $books)->where('partner_odoo_id', (int) $partner)->whereNull('removed_at')
                ->when($table === 'odoo_invoices', static fn (Builder $q) => $q->where('move_type', 'like', 'out_%'))
                ->orderByDesc($day)->orderByDesc('odoo_id')->limit(self::DOCUMENTS)->get(['odoo_id', 'name', "{$day} as its_day", 'amount_total', 'currency_code']);
            foreach ($rows as $o) $its[] = ['name' => $word . ($o->name ?? $o->odoo_id), 'day' => $o->its_day === null ? null : substr((string) $o->its_day, 0, 10), 'amount' => Sides::money($o->amount_total, $o->currency_code)];
        }
        usort($its, static fn (array $a, array $b): int => [$b['day'], $b['name']] <=> [$a['day'], $a['name']]);

        return array_slice($its, 0, self::DOCUMENTS);
    }
}
