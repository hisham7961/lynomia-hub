<?php

namespace Tests\Feature\Sources;

use App\Models\OdooConnection;
use App\Support\Ops\Odoo;
use App\Support\Sources\Odoo\ConnectionData;
use App\Support\Sources\Odoo\MethodAllowlist;
use App\Support\Sources\Odoo\MirrorSync;
use App\Support\Sources\Odoo\OdooFailure;
use App\Support\Sources\Odoo\OdooReader;
use App\Support\Sources\Odoo\ReadModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/**
 * الاستعلامُ نفسُه يعطي النتيجةَ نفسَها على JSON-RPC وعلى JSON-2، والحارسُ واحد.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Odoo/{ProtocolAdapterTest,MethodAllowlistTest}.php
 */
class OdooProtocolsTest extends TestCase
{
    use FakesOdooServer;

    private const H = 'odoo.example.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-03-10 12:00:00');
        $this->bootOdooServer();
    }

    public static function protocols(): array
    {
        return ['JSON-RPC' => [Odoo::RPC], 'JSON-2' => [Odoo::JSON2]];
    }

    /** يستبدل بالخادم الوهميّ أجوبةً بعينها */
    private function only(array $answers): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake($answers);
    }

    /** خادمٌ فيه مبيعاتٌ ودفترٌ ومخزونٌ ومشتريات، وشركتان */
    private function server(): OdooConnection
    {
        $c = $this->odooHost(self::H, [1 => ['ألف', 'KWD'], 2 => ['باء', 'USD']]);
        foreach ([[100, '10.125'], [101, '7.5'], [102, '3']] as [$id, $total]) {
            $this->odooOrder(self::H, $id, '2026-03-01 10:00:00', $total);
            $this->odooLine(self::H, $id + 100, $id, $total);
        }
        $this->odooOrder(self::H, 103, '2026-03-01 21:30:00', '55', ['company_id' => [2, 'x'], 'currency_id' => [2, 'USD']]);
        $this->odooInvoice(self::H, 300, 'out_invoice', '2026-03-02', '10.125', ['amount_residual' => 4.5]);
        $this->odooInvoice(self::H, 301, 'out_refund', '2026-03-03', '2');
        $this->odooAccount(self::H, 11, '1100', 'asset_receivable');
        $this->odooAccount(self::H, 12, '4000', 'income', ['codes' => [1 => '4000', 2 => '4000B'], 'company_ids' => [1, 2]]);
        $this->odooEntry(self::H, 500, '2026-02-15', [5001 => [11, '25.375', '0'], 5002 => [12, '0', '25.375']]);
        $this->odooPayment(self::H, 600, '2026-02-20', '25.375');
        $this->odooReconcile(self::H, 700, 5001, 5002, '25.375', '2026-02-20');
        $this->odooPut(self::H, 'account.journal', 1, ['name' => 'مبيعات', 'type' => 'sale', 'company_id' => [1, 'x'], 'currency_id' => false, 'default_account_id' => false, 'suspense_account_id' => false, 'active' => true, 'code' => 'INV']);
        $this->odooQuant(self::H, 800, 40, '12');
        $this->odooPurchase(self::H, 900, '2026-02-01 08:00:00', '30');

        return $c;
    }

    private function speak(OdooConnection $c, string $protocol): OdooConnection
    {
        $c->forceFill(['protocol' => $protocol === Odoo::RPC ? null : $protocol])->save();
        Cache::flush();   // لا يُجاب الثاني من ذاكرة الأوّل
        $this->odooCalls = [];

        return $c->fresh();
    }

    public function test_كل_أسئلة_المستورد_تعطي_الجواب_نفسه(): void
    {
        $c = $this->server();
        $ask = function (string $protocol) use ($c): array {
            $r = new OdooReader($this->speak($c, $protocol));
            $out = ['companies' => $r->companies()];
            $r->forCompanies([1, 2]);
            $seen = array_diff(array_keys(ReadModels::SPECS), ['journals']);
            foreach ($seen as $e) {
                if (isset(ReadModels::spec($e)['area'])) $r->forCompanies([1]);
                $out[$e] = ['page' => $r->page($e, 0, null, 50), 'since' => $r->page($e, 0, '2026-02-01 00:00:00', 50), 'count' => $r->count($e), 'index' => $r->index($e, 0, 50),
                    'ids' => $r->byIds($e, [100, 200, 300, 40, 5])];
                $r->forCompanies([1, 2]);
            }
            $out['linesOf'] = $r->linesOf('order_lines', [100, 101], 0, 50);
            $out['children'] = $r->children('order_lines', [100, 101], 0, 50);
            $out['pick'] = $r->pick('orders', [['state', 'in', ['sale']]], ['write_date', 'amount_untaxed'], 100, 50);
            $out['anywhere'] = $r->countAnywhere('stock', [['location_id.usage', '=', 'internal']]);
            $out['totals'] = $r->totals('orders', [['state', 'in', ['sale', 'done']]], ['amount_untaxed'], ['currency_id']);

            return $out;
        };
        $rpc = $ask(Odoo::RPC);
        $json2 = $ask(Odoo::JSON2);

        $this->assertSame($rpc, $json2);
        // والأجوبةُ أجوبةٌ لا فراغان متساويان
        $this->assertCount(4, $rpc['orders']['page']);
        $this->assertSame([200, 201], $rpc['linesOf']);
        $this->assertSame([[4, 3], [1]], [[$rpc['orders']['count'], $rpc['order_lines']['count']], [$rpc['stock']['count']]]);
        $this->assertCount(2, $rpc['totals']);
    }

    public function test_استيراد_كامل_يكتب_الصفوف_نفسها(): void
    {
        $c = $this->server();
        $this->openOdoo($c, 1, null, ['sources.odoo_books', 'sources.odoo_supply']);
        $import = function (string $protocol) use ($c): array {
            $c = $this->speak($c, $protocol);
            foreach (array_keys(ConnectionData::TABLES) as $t) if ($t !== 'odoo_companies') DB::table($t)->delete();
            $r = MirrorSync::run($c, 60);
            $this->assertNotContains('failed', array_column($r['entities'], 'status'), json_encode($r, JSON_UNESCAPED_UNICODE));
            $out = [];
            foreach (array_keys(ConnectionData::TABLES) as $t) {
                if (in_array($t, ['odoo_sync_runs', 'odoo_sync_cursors', 'odoo_checks'], true)) continue;   // أثرُ تشغيلٍ لا صفوفُ مصدر
                // المعرّفُ المحلّيُّ يتبدّل مع كلِّ استيراد، وما عداه لا
                $out[$t] = DB::table($t)->orderBy('odoo_id')->get()->map(fn ($row) => array_diff_key((array) $row, array_flip(['id', 'order_id', 'invoice_id', 'purchase_id'])))->all();
            }

            return $out;
        };
        $rpc = $import(Odoo::RPC);
        $json2 = $import(Odoo::JSON2);

        $this->assertEquals($rpc, $json2);
        foreach (['odoo_sales_orders' => 4, 'odoo_sales_order_lines' => 3, 'odoo_invoices' => 2, 'odoo_ledger_lines' => 2, 'odoo_payments' => 1, 'odoo_stock_levels' => 1, 'odoo_purchase_orders' => 1] as $t => $n) {
            $this->assertCount($n, $rpc[$t], $t);
        }
    }

    public function test_بطاقات_اليوم_تقرأ_الأرقام_نفسها(): void
    {
        $c = $this->server();
        $ask = function (string $protocol) use ($c): array {
            $this->speak($c, $protocol);
            $o = Odoo::for($c->id);

            return ['stats' => $o->stats(5, true), 'channel' => $o->channelStats('p', ['key' => 'k', 'mode' => 'team', 'ref_id' => 3], true),
                'journal' => $o->channelStats('p', ['key' => 'j', 'mode' => 'journal', 'ref_id' => 1], true), 'options' => $o->channelOptions('journal'), 'people' => $o->partners('عميل')];
        };
        $rpc = $ask(Odoo::RPC);
        $this->assertSame($rpc, $ask(Odoo::JSON2));
        $this->assertSame(['KWD' => '20.625', 'USD' => '55'], $rpc['stats']['sales']);
        $this->assertSame(['KWD' => '8.125'], $rpc['stats']['invoiced']);
    }

    public function test_JSON2_يرسل_الوسائط_بأسمائها_والمفتاح_في_ترويسته_وحدها(): void
    {
        $c = $this->speak($this->server(), Odoo::JSON2);
        Odoo::for($c)->call('sale.order', 'search_read', [[['id', '=', 100]]], ['fields' => ['name'], 'limit' => 1]);
        Http::assertSent(function ($req) {
            if (! str_ends_with($req->url(), '/json/2/sale.order/search_read')) return false;
            $sent = json_decode($req->body(), true);
            foreach (['domain' => [['id', '=', 100]], 'fields' => ['name'], 'limit' => 1] as $name => $value) $this->assertSame($value, $sent[$name] ?? null, $name);
            $this->assertCount(3, $sent);
            $this->assertSame(['Bearer k'], $req->header('Authorization'));
            $this->assertSame(['d'], $req->header('X-Odoo-Database'));
            $this->assertStringNotContainsString('Bearer', $req->url() . $req->body());

            return true;
        });
        // وطريقةٌ بلا وسائط يصل جسمُها كائناً لا قائمة
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/json/2/res.users/context_get') && $req->body() === '{}');
        Http::assertNotSent(fn ($req) => str_ends_with($req->url(), '/jsonrpc'));

        // وJSON-RPC كما كان: المفتاحُ في الجسم لا في ترويسة
        $this->only(['*' => Http::response(['result' => 7])]);
        $o = OdooConnection::create(['name' => 'ر', 'url' => 'https://rpc.example.com', 'db' => 'd', 'username' => 'u', 'key_cipher' => 'k-secret-1', 'active' => true]);
        Odoo::for($o)->call('sale.order', 'search_count', [[]]);
        Http::assertSent(function ($req) {
            if (! str_contains($req->url(), 'rpc.example.com')) return false;
            $this->assertSame('https://rpc.example.com/jsonrpc', $req->url());
            $this->assertStringNotContainsString('k-secret-1', (string) json_encode($req->headers()));

            return true;
        });
    }

    #[DataProvider('protocols')]
    public function test_المستخدم_المعرِّف_لا_يذكر_الشركة_ولا_الخادم(string $protocol): void
    {
        $c = $this->speak($this->server(), $protocol);
        Odoo::for($c)->serverVersion();
        Odoo::for($c)->login();
        Http::assertSent(function ($req) {
            $this->assertSame(['LynomiaHub/1.0 (read-only)'], $req->header('User-Agent'));

            return true;
        });
    }

    #[DataProvider('protocols')]
    public function test_الكتابة_لا_ترسل_شيئا(string $protocol): void
    {
        $c = $this->speak($this->server(), $protocol);
        foreach (['create', 'write', 'unlink', 'copy', 'action_post', 'button_confirm', 'message_post', 'execute', 'web_save', 'load', 'name_create', '_read_group', 'has_access ', 'WRITE'] as $m) {
            try {
                Odoo::for($c)->call('sale.order', $m, [[1], ['state' => 'done']]);
                $this->fail("قُبلت {$m}");
            } catch (OdooFailure $e) {
                $this->assertSame(OdooFailure::FORBIDDEN, $e->kind);
            }
        }
        try {
            Odoo::for($c)->call('sale.order', 'search_read', [[]], ['context' => ['force_method' => 'unlink']]);
            $this->fail('قُبلت طريقةٌ في السياق');
        } catch (OdooFailure $e) {
            $this->assertSame(OdooFailure::FORBIDDEN, $e->kind);
        }
        Http::assertNothingSent();
        $this->assertSame([], array_intersect(MethodAllowlist::READ_ONLY, ['create', 'write', 'unlink', 'copy', 'load']));
    }

    #[DataProvider('protocols')]
    public function test_العطل_بنوعه_نفسه(string $protocol): void
    {
        $c = $this->speak($this->server(), $protocol);
        $kind = function (string $model, string $method = 'search_read') use ($c): string {
            try {
                Odoo::for($c)->call($model, $method, [[]], $method === 'search_read' ? ['fields' => ['id']] : []);
            } catch (OdooFailure $e) {
                $this->assertStringNotContainsString('عميل خمسة', $e->getMessage());
                $this->assertStringNotContainsString('Traceback', $e->getMessage());

                return $e->kind;
            }

            return 'ok';
        };
        $this->assertSame(OdooFailure::MISSING_MODEL, $kind('mrp.production'));
        $this->odooDeny[self::H . '|sale.order'] = "You are not allowed to access 'Sales Order' (sale.order) records.";
        $this->assertSame(OdooFailure::PERMISSION, $kind('sale.order'));
        $this->odooDeny[self::H . '|sale.order'] = "Invalid field 'zz' on model 'sale.order'";
        $this->assertSame(OdooFailure::INVALID_FIELD, $kind('sale.order'));
        $this->odooDeny[self::H . '|sale.order'] = 'Access to unauthorized or invalid companies.';
        $this->assertSame(OdooFailure::COMPANY_SCOPE, $kind('sale.order'));
        $this->odooDeny = [];
        $this->odooNoMethod[self::H] = ['read_group'];
        $this->assertSame(OdooFailure::REJECTED, $kind('sale.order', 'read_group'));
        $this->assertSame('ok', $kind('sale.order'));

        // وبعد زوال `read_group` المجموعُ نفسُه من `formatted_read_group`
        $r = new OdooReader($c);
        $r->forCompanies([1]);
        $this->assertSame([3, 20.625], [($t = $r->totals('orders', [['state', 'in', ['sale']]], ['amount_untaxed'], ['currency_id'])[0])['__count'], $t['amount_untaxed']]);
    }

    public function test_JSON2_مفتاح_مرفوض_أو_لمستخدم_آخر(): void
    {
        $c = $this->speak($this->server(), Odoo::JSON2);
        $this->odooKey = 'other';
        try {
            Odoo::for($c)->login();
            $this->fail('قُبل مفتاحٌ مرفوض');
        } catch (OdooFailure $e) {
            $this->assertSame(OdooFailure::AUTH, $e->kind);
            $this->assertStringNotContainsString('Bearer', $e->getMessage());
        }
        // المفتاحُ يعمل لكنه لمديرٍ لا لمستخدم القراءة المكتوب
        $this->odooKey = 'k';
        $this->odooLogin = 'admin@example.test';
        try {
            Odoo::for($c)->call('sale.order', 'search_count', [[]]);
            $this->fail('قُرئ بمفتاحِ غيرِ المكتوب');
        } catch (OdooFailure $e) {
            $this->assertSame(OdooFailure::AUTH, $e->kind);
            $this->assertStringContainsString('لمستخدمٍ آخر', $e->getMessage());
        }
        $this->assertNotContains('sale.order', array_column($this->odooCalls, 'model'));
        $this->odooLogin = 'R@Example.test';   // حالةُ الأحرف ليست مستخدماً آخر
        $this->assertSame(7, Odoo::for($c)->login());
    }

    public static function strangers(): array
    {
        $html = '<html><title>Login</title></html>';

        return [
            'صفحةُ دخولٍ' => [$html, 200, OdooFailure::NOT_ODOO],
            'تحويلٌ' => ['', 302, OdooFailure::NOT_ODOO],
            'لا يعرف الواجهة' => [$html, 404, OdooFailure::NOT_ODOO],
            'وسيطٌ متعثّر' => [$html, 502, OdooFailure::TRANSPORT],
            'زحام' => ['', 429, OdooFailure::TRANSPORT],
            'خمسمئةٌ بلا جواب أودو' => [$html, 500, OdooFailure::TRANSPORT],
            // وسيطٌ يجيب بـJSON ليس أودو: أودو يسمّي الخطأَ بصنفه في بايثون
            'وسيطٌ متعثّر بـJSON' => ['{"message":"Internal server error"}', 500, OdooFailure::TRANSPORT],
            'وسيطٌ يسمّي خطأه' => ['{"name":"Error","message":"upstream request failed"}', 500, OdooFailure::TRANSPORT],
            'وسيطٌ يغلّف خطأه' => ['{"error":{"message":"backend unavailable","name":"Backend Error"}}', 500, OdooFailure::TRANSPORT],
            'وسيطٌ يمنع بـJSON' => ['{"message":"Forbidden"}', 403, OdooFailure::NOT_ODOO],
            'وسيطٌ لا يعرف المسار' => ['{"message":"no Route matched with those values"}', 404, OdooFailure::NOT_ODOO],
            'غلافُ البروتوكول الآخر' => ['{"jsonrpc":"2.0","id":null,"result":[]}', 200, OdooFailure::NOT_ODOO],
            'جسمٌ فارغ' => ['', 200, OdooFailure::NOT_ODOO],
        ];
    }

    #[DataProvider('strangers')]
    public function test_JSON2_ما_ليس_جواب_أودو_ليس_لا_سجلات(string $body, int $status, string $kind): void
    {
        $this->only(['*' => Http::response($body, $status, $status === 302 ? ['Location' => 'http://127.0.0.1/'] : [])]);
        $c = OdooConnection::create(['name' => 'غ', 'url' => 'https://x.example.com', 'db' => 'd', 'username' => 'u', 'key_cipher' => 'k', 'active' => true, 'protocol' => Odoo::JSON2]);
        try {
            Odoo::for($c)->call('sale.order', 'search_count', [[]]);
            $this->fail('قُرئ ما ليس جواباً');
        } catch (OdooFailure $e) {
            $this->assertSame($kind, $e->kind);
            $this->assertStringNotContainsString('<', $e->getMessage());
        }
        Http::assertSentCount(1);   // العطلُ العابرُ لا يُطرق بعده، والغريبُ لا يُسأل ثانية
    }

    public function test_JSON2_خمسمئة_بجواب_أودو_رفض_لطلب_واحد_لا_انقطاع(): void
    {
        $this->only(['*' => Http::response(['name' => 'psycopg2.errors.QueryCanceled', 'message' => 'canceling statement due to statement timeout', 'debug' => 'x'], 500)]);
        $c = OdooConnection::create(['name' => 'غ', 'url' => 'https://x.example.com', 'db' => 'd', 'username' => 'u', 'key_cipher' => 'k', 'active' => true, 'protocol' => Odoo::JSON2]);
        Cache::put(Odoo::for($c)->cacheKey('uid'), 7, 600);
        try {
            Odoo::for($c)->call('sale.order', 'search_count', [[]]);
            $this->fail('');
        } catch (OdooFailure $e) {
            $this->assertSame(OdooFailure::REJECTED, $e->kind);
            $this->assertFalse($e->stopsTheConnection());
        }
    }

    public function test_JSON_RPC_هوية_فارغة_أو_رد_بلا_نتيجة_يرفض(): void
    {
        foreach ([[['result' => false], OdooFailure::AUTH], [['jsonrpc' => '2.0', 'id' => 3], OdooFailure::NOT_ODOO],
            [['error' => ['message' => 'Odoo Server Error', 'data' => ['name' => 'odoo.exceptions.AccessDenied', 'message' => 'Access Denied']]], OdooFailure::AUTH]] as $i => [$body, $kind]) {
            $this->only(['*' => Http::response($body, 200)]);
            $c = OdooConnection::create(['name' => 'غ' . $i, 'url' => 'https://x.example.com', 'db' => 'd', 'username' => 'u', 'key_cipher' => 'k', 'active' => true]);
            try {
                Odoo::for($c)->login();
                $this->fail('دخولٌ بلا هوية');
            } catch (OdooFailure $e) {
                $this->assertSame($kind, $e->kind);
            }
        }
    }

    public function test_مفتاح_لا_يصلح_ترويسة_لا_يبلغ_الشبكة_ولا_الرسالة(): void
    {
        $c = $this->speak($this->server(), Odoo::JSON2);
        foreach (["abc\ndef-secret", 'مفتاح-secret', 'a b-secret'] as $key) {
            $c->forceFill(['key_cipher' => $key])->save();
            try {
                Odoo::for($c->fresh())->login();
                $this->fail('أُرسل ' . $key);
            } catch (OdooFailure $e) {
                $this->assertSame(OdooFailure::CONFIG, $e->kind);
                $this->assertStringNotContainsString('secret', $e->getMessage() . $e->getTraceAsString());
            }
        }
        Http::assertNothingSent();
    }

    public function test_لا_يعرض_XML_RPC(): void
    {
        $this->assertSame([Odoo::RPC, Odoo::JSON2], array_keys(Odoo::PROTOCOLS));
        $this->assertStringNotContainsStringIgnoringCase('xml', implode(' ', Odoo::PROTOCOLS));
    }
}
