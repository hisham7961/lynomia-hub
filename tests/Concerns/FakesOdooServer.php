<?php

namespace Tests\Concerns;

use App\Models\Company;
use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\Odoo\MirrorSync;
use Illuminate\Support\Facades\Http;

/**
 * خادمُ أودو في الذاكرة: سجلاتٌ لكلِّ مضيف تُسأل بمرشِّحاتٍ حقيقية (`=`، `in`، `>`، `>=`)، فالتقليبُ والنافذةُ
 * والتعديلُ أثناء القراءة تُختبر كما تقع. وما لا يعرفه الخادمُ يعيده خطأً كأودو، لا فراغاً.
 */
trait FakesOdooServer
{
    /** @var array<string, array<string, array<int, array<string, mixed>>>> المضيف ⇒ النموذج ⇒ المعرّف ⇒ السجل */
    protected array $odoo = [];

    /** @var list<array{host: string, model: string, method: string, args: array, kw: array}> */
    protected array $odooCalls = [];

    /** @var array<string, string> `host|model` ⇒ رسالةُ الرفض */
    protected array $odooDeny = [];

    /** @var array<string, list<string>> `host|model` ⇒ حقولٌ غيرُ موجودة في تلك القاعدة */
    protected array $odooLacks = [];

    /** @var null|callable(array): void يُستدعى قبل كلِّ جواب */
    protected $odooBefore = null;

    protected function bootOdooServer(): void
    {
        $this->app->instance('hub.dns', fn (string $h) => ['93.184.216.34']);
        Http::fake(function ($req) {
            $host = (string) parse_url($req->url(), PHP_URL_HOST);
            $p = $req->data()['params'];
            if ($p['service'] === 'common') return Http::response(['jsonrpc' => '2.0', 'result' => $p['method'] === 'version' ? ['server_version' => '19.0'] : 7]);
            [, , , $model, $method, $args, $kw] = $p['args'] + [6 => []];
            $call = ['host' => $host, 'model' => $model, 'method' => $method, 'args' => $args, 'kw' => $kw];
            if ($this->odooBefore) ($this->odooBefore)($call);
            $this->odooCalls[] = $call;
            $why = $this->odooDeny[$host . '|' . $model] ?? (isset($this->odoo[$host][$model]) || $model === 'res.users' ? null : "Object {$model} doesn't exist");
            if ($why !== null) return Http::response(['jsonrpc' => '2.0', 'error' => ['message' => 'Odoo Server Error', 'data' => ['message' => $why]]]);

            return Http::response(['jsonrpc' => '2.0', 'result' => $this->odooAnswer($host, $model, $method, $args, $kw)]);
        });
    }

    private function odooAnswer(string $host, string $model, string $method, array $args, array $kw): mixed
    {
        if ($model === 'res.users') return [['id' => 7, 'company_ids' => array_keys($this->odoo[$host]['res.company'] ?? []), 'lang' => 'ar_001']];
        $all = $this->odoo[$host][$model];
        $lacks = $this->odooLacks[$host . '|' . $model] ?? [];
        if ($method === 'fields_get') return array_fill_keys(array_values(array_diff(self::ODOO_FIELDS[$model], $lacks)), ['type' => 'char']);
        $hit = array_filter($all, function (array $r) use ($args, $host) {
            foreach ($args[0] ?? [] as [$f, $op, $v]) {
                $x = str_starts_with($f, 'move_id.') ? $this->odoo[$host]['account.move'][$r['move_id'][0]][substr($f, 8)] ?? null : ($r[$f] ?? false);
                if (is_array($x)) $x = $x[0];
                $ok = match ($op) { '=' => $x === $v, 'in' => in_array($x, $v, true), '>' => $x > $v, '>=' => $x >= $v };
                if (! $ok) return false;
            }

            return true;
        });
        ksort($hit);
        if ($method === 'search_count') return count($hit);
        foreach ($kw['fields'] ?? [] as $f) if (in_array($f, $lacks, true)) throw new \LogicException("طُلب حقلٌ لا تعرفه القاعدة: {$f}");

        return array_values(array_map(fn (array $r) => array_intersect_key($r, array_flip([...($kw['fields'] ?? []), 'id'])), array_slice($hit, 0, $kw['limit'] ?? 1000, true)));
    }

    private const ODOO_FIELDS = [
        'res.company' => ['id', 'name', 'currency_id', 'write_date'],
        'sale.order' => ['id', 'name', 'company_id', 'partner_id', 'date_order', 'state', 'currency_id', 'amount_untaxed', 'amount_tax', 'amount_total', 'write_date', 'currency_rate', 'team_id', 'website_id', 'note'],
        'sale.order.line' => ['id', 'order_id', 'company_id', 'product_id', 'name', 'product_uom_qty', 'price_subtotal', 'price_tax', 'price_total', 'display_type', 'write_date'],
        'account.move' => ['id', 'name', 'company_id', 'partner_id', 'move_type', 'state', 'date', 'invoice_date', 'invoice_date_due', 'currency_id', 'amount_untaxed', 'amount_tax', 'amount_total',
            'amount_residual', 'amount_total_signed', 'amount_untaxed_signed', 'payment_state', 'team_id', 'reversed_entry_id', 'write_date'],
        'account.move.line' => ['id', 'move_id', 'company_id', 'product_id', 'name', 'quantity', 'price_subtotal', 'price_total', 'display_type', 'write_date'],
        'product.product' => ['id', 'name', 'default_code', 'categ_id', 'active', 'write_date'],
        'res.partner' => ['id', 'name', 'email', 'phone', 'country_id', 'country_code', 'commercial_partner_id', 'write_date'],
    ];

    /** خادمٌ بشركاته وعملاتها، وسجلاتُه فارغة @param array<int, array{0: string, 1: string}> $companies */
    protected function odooHost(string $host, array $companies = [1 => ['شركة', 'KWD']]): OdooConnection
    {
        $this->odoo[$host] = array_fill_keys(array_keys(self::ODOO_FIELDS), []);
        foreach ($companies as $id => [$name, $cur]) $this->odooPut($host, 'res.company', $id, ['name' => $name, 'currency_id' => [9, $cur]]);

        return OdooConnection::create(['name' => 'حساب ' . $host, 'url' => 'https://' . $host, 'db' => 'd', 'username' => 'r@example.test', 'key_cipher' => 'k', 'active' => true]);
    }

    protected function odooPut(string $host, string $model, int $id, array $r, string $write = '2026-01-01 00:00:00'): void
    {
        $this->odoo[$host][$model][$id] = $r + ['id' => $id, 'write_date' => $write];
    }

    protected function odooOrder(string $host, int $id, string $atUtc, string $total, array $over = [], string $write = '2026-01-01 00:00:00'): void
    {
        $this->odooPut($host, 'sale.order', $id, $over + ['name' => 'S' . $id, 'company_id' => [1, 'x'], 'partner_id' => [5, 'عميل خمسة'], 'date_order' => $atUtc, 'state' => 'sale', 'currency_id' => [1, 'KWD'],
            'amount_untaxed' => (float) $total, 'amount_tax' => 0.0, 'amount_total' => (float) $total, 'team_id' => [3, 'فريق'], 'website_id' => false, 'note' => 'ملاحظةٌ خاصّة'], $write);
        $this->odoo[$host]['res.partner'][5] ??= ['id' => 5, 'name' => 'عميل خمسة', 'email' => 'someone@example.test', 'phone' => '55555555', 'country_id' => [1, 'Kuwait'], 'commercial_partner_id' => [5, 'x'], 'write_date' => '2026-01-01 00:00:00'];
    }

    protected function odooLine(string $host, int $id, int $order, string $subtotal, array $over = [], string $write = '2026-01-01 00:00:00'): void
    {
        $this->odooPut($host, 'sale.order.line', $id, $over + ['order_id' => [$order, 'S' . $order], 'company_id' => [1, 'x'], 'product_id' => [40, 'صنف أربعون'], 'name' => 'وصفٌ حرّ لفلان', 'product_uom_qty' => 1.0,
            'price_subtotal' => (float) $subtotal, 'price_tax' => 0.0, 'price_total' => (float) $subtotal, 'display_type' => false], $write);
        $this->odoo[$host]['product.product'][40] ??= ['id' => 40, 'name' => 'صنف أربعون', 'default_code' => 'P40', 'categ_id' => false, 'active' => true, 'write_date' => '2026-01-01 00:00:00'];
    }

    protected function odooInvoice(string $host, int $id, string $type, string $day, string $total, array $over = [], string $write = '2026-01-01 00:00:00'): void
    {
        $this->odooPut($host, 'account.move', $id, $over + ['name' => 'INV' . $id, 'company_id' => [1, 'x'], 'partner_id' => [5, 'عميل خمسة'], 'move_type' => $type, 'state' => 'posted', 'date' => $day, 'invoice_date' => $day,
            'invoice_date_due' => $day, 'currency_id' => [1, 'KWD'], 'amount_untaxed' => (float) $total, 'amount_tax' => 0.0, 'amount_total' => (float) $total, 'amount_residual' => 0.0,
            'payment_state' => 'paid', 'team_id' => false, 'reversed_entry_id' => false], $write);
        $this->odooPut($host, 'account.move.line', $id * 10, ['move_id' => [$id, 'x'], 'company_id' => $over['company_id'] ?? [1, 'x'], 'product_id' => [40, 'صنف أربعون'], 'quantity' => 1.0,
            'price_subtotal' => (float) $total, 'price_total' => (float) $total, 'display_type' => 'product'], $write);
        $this->odooPut($host, 'account.move.line', $id * 10 + 1, ['move_id' => [$id, 'x'], 'company_id' => $over['company_id'] ?? [1, 'x'], 'product_id' => false, 'quantity' => 0.0,
            'price_subtotal' => 0.0, 'price_total' => 0.0, 'display_type' => 'payment_term'], $write);
    }

    /** يكتشف شركاتِ الحساب ويربط إحداها بشركةٍ في Hub ويفعّلها */
    protected function openOdoo(OdooConnection $c, int $odooCompany = 1, ?Company $hub = null): Company
    {
        MirrorSync::discover($c);
        $hub ??= Company::create(['name_ar' => 'شركة ' . $c->name . $odooCompany]);
        OdooCompany::where('connection_id', $c->id)->where('odoo_id', $odooCompany)->firstOrFail()->update(['company_id' => $hub->id, 'mapped_at' => now()]);
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $hub->id, true, 'تجربة');

        return $hub;
    }
}
