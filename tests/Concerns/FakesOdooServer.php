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
 * خادمُ أودو في الذاكرة: سجلاتٌ لكلِّ مضيف تُسأل بمرشِّحاتٍ حقيقية (`=`، `!=`، `in`، `>`، `>=`، `|`)، فالتقليبُ والنافذةُ
 * والتعديلُ أثناء القراءة تُختبر كما تقع. وما لا يعرفه الخادمُ يعيده خطأً كأودو، لا فراغاً.
 *
 * وما يشتقّه أودو يُشتقّ هنا: حالُ السطر ويومُه ونوعُه من قيده، وحالُ الدفعة من قيدها حتى ١٧، ورقمُ الحساب للشركة
 * الأولى في السياق (`codes`)، ولا يُرى سجلُّ شركةٍ ليست في `allowed_company_ids`.
 *
 * ويجيب بالبروتوكولين: `/jsonrpc` بوسائطَ بمواضعها، و`/json/2/…` بأسمائها كما يعرّفها أودو ١٩ (مكتوبةً هنا من جديد لا
 * منقولةً عن العميل) وبأخطائه وحالاتِه. وما لا اسمَ له في الطريقة يُردّ ٤٢٢.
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

    /** @var array<string, list<string>> النموذج ⇒ حقولُ إصدارٍ أقدم */
    protected array $odooExtra = [];

    /** @var null|callable(array): void يُستدعى قبل كلِّ جواب */
    protected $odooBefore = null;

    /** @var array<string, bool|null> `host|model|عمليّة` ⇒ جوابُ `has_access` و`check_access_rights`. وnull = الخادمُ لا يعرف السؤال */
    protected array $odooRights = [];

    /** @var array<string, list<string>> المضيف ⇒ طرقٌ لا يعرفها إصدارُه */
    protected array $odooNoMethod = [];

    /** مفتاحُ القراءة ومستخدمُه في كلِّ مضيف */
    protected string $odooKey = 'k';
    protected string $odooLogin = 'r@example.test';

    protected function bootOdooServer(): void
    {
        $this->app->instance('hub.dns', fn (string $h) => ['93.184.216.34']);
        Http::fake(function ($req) {
            $host = (string) parse_url($req->url(), PHP_URL_HOST);
            $path = (string) parse_url($req->url(), PHP_URL_PATH);
            if ($path === '/web/version') return Http::response(json_encode(['version_info' => [19, 0, 0, 'final', 0, ''], 'version' => '19.0']), 200, ['Content-Type' => 'application/json']);
            if (preg_match('#^/json/2/([a-z0-9_.]+)/([a-z_]+)$#', $path, $m) === 1) return $this->odooJson2($req, $host, $m[1], $m[2]);
            $p = $req->data()['params'];
            if ($p['service'] === 'common') return Http::response(['jsonrpc' => '2.0', 'result' => $p['method'] === 'version' ? ['server_version' => '19.0'] : 7]);
            [, , , $model, $method, $args, $kw] = $p['args'] + [6 => []];
            $call = ['host' => $host, 'model' => $model, 'method' => $method, 'args' => $args, 'kw' => $kw];
            if ($this->odooBefore) ($this->odooBefore)($call);
            $this->odooCalls[] = $call;
            $why = $this->odooDeny[$host . '|' . $model] ?? (isset($this->odoo[$host][$model]) || $model === 'res.users' ? null : "Object {$model} doesn't exist");
            if ($why === null && in_array($method, $this->odooNoMethod[$host] ?? [], true)) $why = "The method '{$model}.{$method}' does not exist";
            if ($why !== null) return Http::response(['jsonrpc' => '2.0', 'error' => ['message' => 'Odoo Server Error', 'data' => ['message' => $why]]]);
            if (in_array($method, ['has_access', 'check_access_rights'], true)) {
                $may = $this->odooMay($host, $model, (string) $args[$method === 'has_access' ? 1 : 0]);

                return Http::response(['jsonrpc' => '2.0'] + ($may === null ? ['error' => ['message' => 'Odoo Server Error', 'data' => ['message' => 'unknown']]] : ['result' => $may]));
            }

            return Http::response(['jsonrpc' => '2.0', 'result' => $this->odooAnswer($host, $model, $method, $args, $kw)]);
        });
    }

    /** وسائطُ كلِّ طريقةٍ كما يعرّفها أودو ١٩. والسجلاتُ في `ids`، والسياقُ في `context` لكلِّ طريقة */
    private const ODOO_SIGNATURES = [
        'search_read' => ['domain', 'fields', 'offset', 'limit', 'order'], 'search' => ['domain', 'offset', 'limit', 'order'], 'search_count' => ['domain', 'limit'],
        'read' => ['fields', 'load'], 'fields_get' => ['allfields', 'attributes'], 'name_search' => ['name', 'domain', 'operator', 'limit'],
        'read_group' => ['domain', 'fields', 'groupby', 'offset', 'limit', 'orderby', 'lazy'],
        'formatted_read_group' => ['domain', 'groupby', 'aggregates', 'having', 'offset', 'limit', 'order'],
        'has_access' => ['operation'], 'check_access_rights' => ['operation', 'raise_exception'], 'context_get' => [],
    ];

    /** ما تعمل على سجلاتٍ بعينها: غيرُها يُردّ إن أُرسلت معه `ids` */
    private const ODOO_ON_RECORDS = ['read', 'has_access'];

    private function odooJson2($req, string $host, string $model, string $method)
    {
        $say = fn (mixed $body, int $status = 200) => Http::response((string) json_encode($body), $status, ['Content-Type' => 'application/json; charset=utf-8']);
        $no = fn (int $status, string $name, string $message) => $say(['name' => $name, 'message' => $message, 'arguments' => [$message], 'context' => new \stdClass(), 'debug' => "Traceback: عميل خمسة 55555555\n{$name}: {$message}"], $status);
        if ($req->method() !== 'POST') return $no(405, 'werkzeug.exceptions.MethodNotAllowed', 'The method is not allowed for the requested URL.');
        if (($req->header('X-Odoo-Database')[0] ?? '') !== 'd') return Http::response('<!doctype html><title>404 Not Found</title>', 404);
        if (($req->header('Authorization')[0] ?? '') !== 'Bearer ' . $this->odooKey) return $no(401, 'werkzeug.exceptions.Unauthorized', 'Invalid apikey');
        $body = json_decode($req->body(), true);
        if (! str_starts_with($req->body(), '{') || ! is_array($body)) return $no(400, 'werkzeug.exceptions.BadRequest', 'Invalid JSON data');

        $call = ['host' => $host, 'model' => $model, 'method' => $method, 'args' => [], 'kw' => $body];
        if ($this->odooBefore) ($this->odooBefore)($call);
        $this->odooCalls[] = $call;
        $why = $this->odooDeny[$host . '|' . $model] ?? null;
        if ($why !== null) {
            return preg_match('/access|not allowed/i', $why) === 1 ? $no(403, 'odoo.exceptions.AccessError', $why)
                : (preg_match("/exist/i", $why) === 1 ? $no(404, 'werkzeug.exceptions.NotFound', $why) : $no(422, 'odoo.exceptions.UserError', $why));
        }
        if ($model !== 'res.users' && ! isset($this->odoo[$host][$model])) return $no(404, 'werkzeug.exceptions.NotFound', "the model '{$model}' does not exist");
        $takes = in_array($method, $this->odooNoMethod[$host] ?? [], true) ? null : self::ODOO_SIGNATURES[$method] ?? null;
        if ($takes === null) return $no(404, 'werkzeug.exceptions.NotFound', "The method '{$model}.{$method}' does not exist");
        if (isset($body['ids']) && ! in_array($method, self::ODOO_ON_RECORDS, true)) return $no(422, 'werkzeug.exceptions.UnprocessableEntity', "cannot call {$model}.{$method} with ids");
        if (($odd = array_diff(array_keys($body), ['ids', 'context', ...$takes])) !== []) return $no(422, 'werkzeug.exceptions.UnprocessableEntity', "got an unexpected keyword argument '" . reset($odd) . "'");

        if ($method === 'context_get') return $say(['lang' => 'ar_001', 'tz' => 'Asia/Kuwait', 'uid' => 7]);
        if ($model === 'res.users' && $method === 'search_read') return $say(($body['domain'] ?? []) === [['id', '=', 7]] || ($body['domain'] ?? []) === [['login', '=', $this->odooLogin]] ? [['id' => 7, 'login' => $this->odooLogin]] : []);
        if (in_array($method, ['has_access', 'check_access_rights'], true)) {
            $may = $this->odooMay($host, $model, (string) ($body['operation'] ?? ''));

            return $may === null ? $no(500, 'builtins.ValueError', 'unknown') : $say($may);
        }
        // ثم السؤالُ نفسُه بمواضعه التي يفهمها الجوابُ أدناه
        $args = match ($method) {
            'read_group' => [$body['domain'], $body['fields'], $body['groupby']],
            'formatted_read_group' => [$body['domain'], $body['groupby'], $body['aggregates']],
            default => [$body['domain'] ?? []],
        };

        return $say($this->odooAnswer($host, $model, $method, $args, $body));
    }

    private function odooMay(string $host, string $model, string $operation): ?bool
    {
        $key = $host . '|' . $model . '|' . $operation;

        return array_key_exists($key, $this->odooRights) ? $this->odooRights[$key] : $operation === 'read';
    }

    private function odooAnswer(string $host, string $model, string $method, array $args, array $kw): mixed
    {
        if ($model === 'res.users') return [['id' => 7, 'company_ids' => array_keys($this->odoo[$host]['res.company'] ?? []), 'lang' => 'ar_001']];
        $lacks = $this->odooLacks[$host . '|' . $model] ?? [];
        if ($method === 'fields_get') return array_fill_keys(array_values(array_diff([...self::ODOO_FIELDS[$model], ...($this->odooExtra[$model] ?? [])], $lacks)), ['type' => 'char']);
        $allowed = $kw['context']['allowed_company_ids'] ?? null;
        $hit = [];
        foreach ($this->odoo[$host][$model] as $id => $r) {
            $r = $this->odooView($host, $model, $r, $allowed);
            if ($allowed !== null && is_array($r['company_id'] ?? null) && ! in_array($r['company_id'][0], $allowed, true)) continue;
            if ($this->odooMatches($host, $r, $args[0] ?? [])) $hit[$id] = $r;
        }
        ksort($hit);
        if ($method === 'search_count') return count($hit);
        if (in_array($method, ['read_group', 'formatted_read_group'], true)) return $this->odooGroups($hit, $method, $args);
        foreach ($kw['fields'] ?? [] as $f) if (in_array($f, $lacks, true)) throw new \LogicException("طُلب حقلٌ لا تعرفه القاعدة: {$f}");

        return array_values(array_map(fn (array $r) => array_intersect_key($r, array_flip([...($kw['fields'] ?? []), 'id'])), array_slice($hit, 0, $kw['limit'] ?? 1000, true)));
    }

    /** الحقولُ التي يشتقّها أودو من سجلٍّ آخر */
    private function odooView(string $host, string $model, array $r, ?array $allowed): array
    {
        $move = isset($r['move_id'][0]) ? $this->odoo[$host]['account.move'][$r['move_id'][0]] ?? [] : [];
        if ($model === 'account.move.line') $r += ['parent_state' => $move['state'] ?? 'draft', 'date' => $move['date'] ?? false, 'move_type' => $move['move_type'] ?? 'entry', 'move_name' => $move['name'] ?? '/'];
        if ($model === 'account.move.line') $r += ['amount_residual' => $this->odooResidual($host, $r)];
        if ($model === 'account.payment') $r += ['state' => $move['state'] ?? 'draft'];
        if (isset($r['codes'])) $r['code'] = $r['codes'][$allowed[0] ?? 0] ?? false;

        return $r;
    }

    /** المتبقّي من السطر: رصيدُه إلا ما سوّته التسويات، كما يشتقّه أودو. والصفرُ عددٌ صحيحٌ كي يصدق معه `!=` */
    private function odooResidual(string $host, array $r): float|int
    {
        $rest = (float) ($r['debit'] ?? 0) - (float) ($r['credit'] ?? 0);
        foreach ($this->odoo[$host]['account.partial.reconcile'] ?? [] as $p) $rest += ($p['credit_move_id'][0] === $r['id'] ? $p['amount'] : 0) - ($p['debit_move_id'][0] === $r['id'] ? $p['amount'] : 0);

        return round($rest, 3) ?: 0;
    }

    private function odooMatches(string $host, array $r, array $domain): bool
    {
        $or = 0;
        $any = false;
        foreach ($domain as $c) {
            if ($c === '|') {
                [$or, $any] = [2, false];   // «أو» بين الشرطين التاليين: لا يُرسل سواها
                continue;
            }
            $ok = $this->odooIs($host, $r, $c);
            if ($or > 0) {
                $any = $any || $ok;
                if (--$or > 0) continue;
                $ok = $any;
            }
            if (! $ok) return false;
        }

        return true;
    }

    private function odooIs(string $host, array $r, array $c): bool
    {
        [$f, $op, $v] = $c;
        $x = match (true) {
            str_starts_with($f, 'move_id.') => $this->odoo[$host]['account.move'][$r['move_id'][0] ?? 0][substr($f, 8)] ?? false,
            str_starts_with($f, 'account_id.') => $this->odoo[$host]['account.account'][$r['account_id'][0] ?? 0][substr($f, 11)] ?? false,
            $f === 'location_id.usage' => $r['usage'] ?? 'internal',
            default => $r[$f] ?? false,
        };
        if ($f === 'company_ids') return array_intersect((array) $x, $v) !== [];
        if (is_array($x)) $x = $x[0];

        return match ($op) { '=' => $x === $v, '!=' => $x !== $v, 'in' => in_array($x, $v, true), '>' => $x > $v, '>=' => $x >= $v, '<' => $x < $v, '<=' => $x <= $v, 'ilike' => mb_stripos((string) $x, (string) $v) !== false };
    }

    /** ‏`read_group(domain, fields, groupby)` و`formatted_read_group(domain, groupby, aggregates)` */
    private function odooGroups(array $hit, string $method, array $args): array
    {
        $new = $method === 'formatted_read_group';
        [$by, $sums] = $new ? [$args[1], array_values(array_diff($args[2], ['__count']))] : [$args[2], $args[1]];
        $out = [];
        foreach ($hit as $r) {
            $key = json_encode(array_map(fn ($f) => $r[$f] ?? false, $by));
            $out[$key] ??= array_combine($by, array_map(fn ($f) => $r[$f] ?? false, $by)) + ['__count' => 0];
            $out[$key]['__count']++;
            foreach ($sums as $s) {
                $name = $new ? $s : explode(':', $s)[0];
                $out[$key][$name] = ($out[$key][$name] ?? 0.0) + (float) ($r[explode(':', $s)[0]] ?? 0);
            }
        }

        return array_values($out);
    }

    private const ODOO_FIELDS = [
        'res.company' => ['id', 'name', 'currency_id', 'write_date'],
        'sale.order' => ['id', 'name', 'company_id', 'partner_id', 'date_order', 'state', 'currency_id', 'amount_untaxed', 'amount_tax', 'amount_total', 'write_date', 'currency_rate', 'team_id', 'website_id', 'note',
            'is_subscription', 'subscription_state', 'recurring_monthly', 'start_date', 'end_date', 'next_invoice_date'],
        'sale.order.line' => ['id', 'order_id', 'company_id', 'product_id', 'name', 'product_uom_qty', 'price_subtotal', 'price_tax', 'price_total', 'display_type', 'write_date'],
        'account.move' => ['id', 'name', 'company_id', 'partner_id', 'move_type', 'state', 'date', 'invoice_date', 'invoice_date_due', 'currency_id', 'amount_untaxed', 'amount_tax', 'amount_total',
            'amount_residual', 'amount_total_signed', 'amount_untaxed_signed', 'payment_state', 'team_id', 'reversed_entry_id', 'write_date'],
        'account.move.line' => ['id', 'move_id', 'company_id', 'product_id', 'name', 'quantity', 'price_subtotal', 'price_total', 'display_type', 'write_date',
            'account_id', 'journal_id', 'partner_id', 'date', 'date_maturity', 'debit', 'credit', 'currency_id', 'amount_currency', 'amount_residual', 'parent_state', 'move_name', 'move_type'],
        'product.product' => ['id', 'name', 'default_code', 'categ_id', 'active', 'type', 'is_storable', 'write_date'],
        'uom.uom' => ['id', 'name', 'category_id', 'factor', 'factor_inv', 'relative_uom_id', 'parent_path', 'write_date'],
        'account.account' => ['id', 'name', 'code', 'account_type', 'company_ids', 'active', 'reconcile', 'write_date'],
        'account.journal' => ['id', 'name', 'type', 'company_id', 'currency_id', 'default_account_id', 'suspense_account_id', 'active', 'write_date'],
        'account.tax' => ['id', 'name', 'company_id', 'amount_type', 'amount', 'type_tax_use', 'tax_group_id', 'price_include', 'active', 'write_date'],
        'account.payment' => ['id', 'name', 'company_id', 'amount', 'currency_id', 'state', 'payment_type', 'partner_type', 'partner_id', 'date', 'journal_id', 'move_id',
            'paired_internal_transfer_payment_id', 'memo', 'write_date'],
        'account.partial.reconcile' => ['id', 'debit_move_id', 'credit_move_id', 'amount', 'company_id', 'max_date', 'write_date'],
        'stock.quant' => ['id', 'product_id', 'location_id', 'company_id', 'quantity', 'reserved_quantity', 'value', 'write_date'],
        'purchase.order' => ['id', 'name', 'company_id', 'partner_id', 'date_order', 'date_planned', 'state', 'currency_id', 'amount_untaxed', 'amount_tax', 'amount_total', 'notes', 'write_date'],
        'purchase.order.line' => ['id', 'order_id', 'company_id', 'product_id', 'name', 'product_qty', 'qty_received', 'price_subtotal', 'date_planned', 'display_type', 'write_date'],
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

    protected function odooAccount(string $host, int $id, string $code, string $kind, array $over = [], string $write = '2026-01-01 00:00:00'): void
    {
        $this->odooPut($host, 'account.account', $id, $over + ['name' => 'حساب ' . $code, 'code' => $code, 'account_type' => $kind, 'company_ids' => [1], 'active' => true, 'reconcile' => in_array($kind, ['asset_receivable', 'liability_payable'], true)], $write);
    }

    /**
     * قيدٌ مرحَّلٌ وسطورُه.
     *
     * @param array<int, array{0: int, 1: string, 2: string, 3?: array<string, mixed>}> $lines رقمُ السطر ⇒ [الحساب، مدين، دائن، زيادات]
     */
    protected function odooEntry(string $host, int $id, string $day, array $lines, array $over = [], string $write = '2026-01-01 00:00:00'): void
    {
        $this->odooPut($host, 'account.move', $id, $over + ['name' => 'MISC/' . $id, 'company_id' => [1, 'x'], 'partner_id' => false, 'move_type' => 'entry', 'state' => 'posted', 'date' => $day,
            'invoice_date' => false, 'invoice_date_due' => false, 'currency_id' => [1, 'KWD'], 'amount_untaxed' => 0.0, 'amount_tax' => 0.0, 'amount_total' => 0.0, 'amount_residual' => 0.0], $write);
        foreach ($lines as $line => $l) {
            $this->odooPut($host, 'account.move.line', $line, ($l[3] ?? []) + ['move_id' => [$id, 'MISC/' . $id], 'company_id' => $over['company_id'] ?? [1, 'x'], 'account_id' => [$l[0], 'حساب'],
                'journal_id' => [1, 'يوميّة'], 'partner_id' => false, 'date_maturity' => false, 'debit' => (float) $l[1], 'credit' => (float) $l[2], 'currency_id' => [1, 'KWD'],
                'amount_currency' => (float) $l[1] - (float) $l[2], 'display_type' => 'product', 'product_id' => false, 'quantity' => 0.0, 'price_subtotal' => 0.0, 'price_total' => 0.0, 'name' => 'بيانٌ حرّ لفلان'], $write);
        }
    }

    protected function odooPayment(string $host, int $id, string $day, string $amount, array $over = [], string $write = '2026-01-01 00:00:00'): void
    {
        $this->odooPut($host, 'account.payment', $id, $over + ['name' => 'PAY' . $id, 'company_id' => [1, 'x'], 'amount' => (float) $amount, 'currency_id' => [1, 'KWD'], 'state' => 'paid',
            'payment_type' => 'inbound', 'partner_type' => 'customer', 'partner_id' => [5, 'عميل خمسة'], 'date' => $day, 'journal_id' => [1, 'x'], 'move_id' => false,
            'paired_internal_transfer_payment_id' => false, 'memo' => 'مذكّرةٌ خاصّة'], $write);
    }

    protected function odooReconcile(string $host, int $id, int $debit, int $credit, string $amount, string|false $day, string $write = '2026-01-01 00:00:00', array $over = []): void
    {
        $this->odooPut($host, 'account.partial.reconcile', $id, $over + ['debit_move_id' => [$debit, 'x'], 'credit_move_id' => [$credit, 'x'], 'amount' => (float) $amount, 'company_id' => [1, 'x'], 'max_date' => $day], $write);
    }

    protected function odooQuant(string $host, int $id, int $product, string $quantity, array $over = [], string $write = '2026-01-01 00:00:00'): void
    {
        $this->odooPut($host, 'stock.quant', $id, $over + ['product_id' => [$product, 'صنف'], 'location_id' => [8, 'WH/Stock'], 'company_id' => [1, 'x'], 'quantity' => (float) $quantity, 'reserved_quantity' => 0.0,
            'usage' => 'internal'], $write);
    }

    protected function odooPurchase(string $host, int $id, string $atUtc, string $total, array $over = [], string $write = '2026-01-01 00:00:00'): void
    {
        $this->odooPut($host, 'purchase.order', $id, $over + ['name' => 'P' . $id, 'company_id' => [1, 'x'], 'partner_id' => [6, 'مورّد ستّة'], 'date_order' => $atUtc, 'date_planned' => $atUtc, 'state' => 'purchase',
            'currency_id' => [1, 'KWD'], 'amount_untaxed' => (float) $total, 'amount_tax' => 0.0, 'amount_total' => (float) $total, 'notes' => 'ملاحظةٌ خاصّة'], $write);
        $this->odooPut($host, 'purchase.order.line', $id * 10, ['order_id' => [$id, 'P' . $id], 'company_id' => $over['company_id'] ?? [1, 'x'], 'product_id' => [40, 'صنف أربعون'], 'name' => 'وصفٌ حرّ',
            'product_qty' => 4.0, 'qty_received' => 1.0, 'price_subtotal' => (float) $total, 'date_planned' => $atUtc, 'display_type' => false], $write);
    }

    /** يكتشف شركاتِ الحساب ويربط إحداها بشركةٍ في Hub ويفعّلها */
    protected function openOdoo(OdooConnection $c, int $odooCompany = 1, ?Company $hub = null, array $areas = []): Company
    {
        MirrorSync::discover($c);
        $hub ??= Company::create(['name_ar' => 'شركة ' . $c->name . $odooCompany]);
        OdooCompany::where('connection_id', $c->id)->where('odoo_id', $odooCompany)->firstOrFail()->update(['company_id' => $hub->id, 'mapped_at' => now()]);
        foreach ([MirrorScope::FEATURE, ...$areas] as $f) CompanyFeatures::set($this->owner, $f, $hub->id, true, 'تجربة');

        return $hub;
    }
}
