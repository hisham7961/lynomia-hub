<?php

namespace Tests\Feature\Sources;

use App\Models\OdooConnection;
use App\Models\Project;
use App\Support\Ops\Integrations;
use App\Support\Ops\Odoo;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesOdoo;
use Tests\TestCase;

/** عيوبُ المسار الحيّ لأودو H1–H7 (docs/integration/premier/inventory/01-sources.md §٦) */
class OdooLiveHardeningTest extends TestCase
{
    use FakesOdoo;

    private const BASE = 'https://main.example.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance('hub.dns', fn (string $h) => ['93.184.216.34']);
        $this->seedCore();
        foreach (['odoo.url' => self::BASE, 'odoo.db' => 'db', 'odoo.user' => 'ro@example.test', 'odoo.key' => 'k'] as $k => $v) $this->hubSetting($k, $v);
    }

    private function conn(string $name, string $host, array $over = []): OdooConnection
    {
        return OdooConnection::create($over + ['name' => $name, 'url' => 'https://' . $host, 'db' => 'd', 'username' => 'r@example.test', 'key_cipher' => 'k', 'active' => true]);
    }

    /** خادمٌ سليم؛ وما يمرَّر يغلب */
    private function healthy(array $over = []): array
    {
        return $over + [
            'common.authenticate' => 7,
            'sale.order.read_group' => [], 'sale.order.search_count' => 0,
            'account.move.read_group' => [], 'account.move.search_count' => 0,
        ];
    }

    /* ── H1 ── */

    public function test_h1_a_write_is_refused_before_any_socket_opens(): void
    {
        Http::fake();
        foreach (['create', 'write', 'unlink', 'action_confirm', 'message_post', 'no_such_method'] as $m) {
            try {
                Odoo::for(null)->call('sale.order', $m, [[1], ['note' => 'x']]);
                $this->fail("مرّت {$m}");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('قراءة', $e->getMessage(), $m);
            }
        }
        $this->assertCount(0, Http::recorded(), 'فُتح اتصالٌ لطريقةِ كتابة');
    }

    public function test_h1_a_method_hidden_in_the_body_is_refused_and_a_cancelled_filter_is_not(): void
    {
        $this->fakeOdoo(self::BASE, $this->healthy(['sale.order.search_count' => 3]));
        $this->assertSame(3, Odoo::for(null)->call('sale.order', 'search_count', [[['state', '=', 'cancel']]]));
        $n = count(Http::recorded());
        $this->expectException(\RuntimeException::class);
        try {
            Odoo::for(null)->call('sale.order', 'search_read', [[]], ['context' => ['force_method' => 'action_confirm']]);
        } finally {
            $this->assertSame($n, count(Http::recorded()));
        }
    }

    /* ── H2 ── */

    public function test_h2_a_refused_read_is_a_failure_not_zero_and_is_not_kept(): void
    {
        $deny = ['#error' => 'Access Denied'];
        $this->fakeOdoo(self::BASE, $this->healthy(['sale.order.read_group' => $deny, 'sale.order.search_read' => $deny, 'sale.order.search_count' => $deny]));
        $s = Odoo::for(null)->stats(5);
        $this->assertNull($s['sales'], 'رفضُ الصلاحية صار «لا مبيعات»');
        $this->assertNotSame('', (string) $s['salesWhy']);

        $this->travel(2)->minutes();
        Http::swap(new \Illuminate\Http\Client\Factory());
        $this->fakeOdoo(self::BASE, $this->healthy(['sale.order.read_group' => [['currency_id' => [1, 'KWD'], 'amount_total' => 40]], 'sale.order.search_count' => 1]));
        $this->assertSame(['KWD' => '40'], Odoo::for(null)->stats(5)['sales'], 'العطلُ بقي عشرَ دقائق بعد زواله');
    }

    public function test_h2_a_page_that_is_not_odoo_is_a_failure(): void
    {
        Http::fake([self::BASE . '/jsonrpc' => fn ($r) => $r->data()['params']['service'] === 'common'
            ? Http::response(['jsonrpc' => '2.0', 'result' => 7]) : Http::response('<html>صيانة</html>', 200)]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('غيرِ أودو');
        Odoo::for(null)->call('sale.order', 'search_count', [[]]);
    }

    public function test_h2_the_card_says_unavailable_not_zero(): void
    {
        $deny = ['#error' => 'Access Denied'];
        $this->fakeOdoo(self::BASE, $this->healthy(['sale.order.read_group' => $deny, 'sale.order.search_read' => $deny, 'sale.order.search_count' => $deny]));
        $p = Project::create(['name' => 'مشروع', 'status' => 'نشط']);
        $p->meta = ['odoo_partner_id' => 5, 'odoo_partner_name' => 'شريك'];
        $p->save();
        $this->actingAs($this->owner)->get("/m/projects/{$p->id}")->assertOk()->assertSee('مبيعات مؤكدة')->assertSee('غير متاح');
    }

    /* ── H3 · H4 ── */

    public function test_h3_h4_totals_are_per_currency_and_refunds_are_subtracted(): void
    {
        $domains = [];
        $this->fakeOdoo(self::BASE, $this->healthy([
            'sale.order.read_group' => [['currency_id' => [1, 'KWD'], 'amount_total' => 100.125], ['currency_id' => [2, 'USD'], 'amount_total' => 50]],
            'account.move.read_group' => function ($args) use (&$domains) {
                $domains[] = json_encode($args[0]);
                if (! str_contains((string) json_encode($args[0]), 'out_invoice')) return [];

                return [
                    ['currency_id' => [1, 'KWD'], 'move_type' => 'out_invoice', 'amount_total' => 300.5, 'amount_residual' => 30],
                    ['currency_id' => [1, 'KWD'], 'move_type' => 'out_refund', 'amount_total' => 100.25, 'amount_residual' => 10],
                    ['currency_id' => [2, 'USD'], 'move_type' => 'out_invoice', 'amount_total' => 7, 'amount_residual' => 0],
                ];
            },
        ]));
        $s = Odoo::for(null)->stats(5);
        $this->assertSame(['KWD' => '100.125', 'USD' => '50'], $s['sales']);
        $this->assertSame(['KWD' => '200.25', 'USD' => '7'], $s['invoiced']);
        $this->assertSame(['KWD' => '20', 'USD' => '0'], $s['residual']);
        $this->assertStringContainsString('out_refund', implode(' ', $domains));
        $this->assertStringContainsString('in_refund', implode(' ', $domains));
    }

    public function test_h4_the_fallback_subtracts_too_and_the_journal_channel_nets(): void
    {
        $rows = [
            ['currency_id' => [1, 'KWD'], 'move_type' => 'out_invoice', 'amount_total' => 90],
            ['currency_id' => [1, 'KWD'], 'move_type' => 'out_refund', 'amount_total' => 15.5],
        ];
        $this->fakeOdoo(self::BASE, $this->healthy(['account.move.read_group' => ['#error' => 'read_group is gone'], 'account.move.search_read' => $rows, 'account.move.search_count' => 1]));
        $s = Odoo::for(null)->channelStats('p', ['key' => 'c1', 'mode' => 'journal', 'ref_id' => 3]);
        $this->assertSame(['KWD' => '74.5'], $s['totals']);
    }

    /* ── H5 ── */

    public function test_h5_a_partner_and_a_channel_stay_with_the_server_they_were_chosen_on(): void
    {
        $b = $this->conn('خادم باء', 'b.example.com');
        $p = Project::create(['name' => 'مشروع', 'status' => 'نشط']);
        // صفٌّ قديم بلا وسم: يبقى يعمل ما دام خادمُه لم يتغيّر
        $p->meta = ['odoo_partner_id' => 44, 'odoo_partner_name' => 'شريكُ الأول', 'odoo' => ['channels' => [['key' => 'c1', 'label' => 'متجر', 'icon' => '🛒', 'mode' => 'team', 'ref_id' => 5, 'ref_name' => 'x']]]];
        $p->save();
        $this->assertSame(44, Odoo::partnerOf($p)['id']);

        $this->actingAs($this->owner)->post("/odoo/projects/{$p->id}/conn", ['conn' => $b->id])->assertRedirect();
        $seen = [];
        Http::fake(['https://b.example.com/*' => function ($req) use (&$seen) {
            $seen[] = json_encode($req->data());

            return Http::response(['jsonrpc' => '2.0', 'result' => 7]);
        }]);
        $html = $this->actingAs($this->owner)->get("/m/projects/{$p->id}")->assertOk()->getContent();
        $this->assertSame(0, Odoo::partnerOf($p->fresh())['id']);
        $this->assertStringContainsString('خادمٍ آخر', $html);
        $this->assertStringNotContainsString('44', implode('', array_filter($seen, fn ($x) => str_contains($x, 'partner_id'))), 'سُئل الخادمُ الجديد عن رقم شريكِ القديم');
        $this->assertStringNotContainsString('team_id', implode('', $seen));

        // والعودةُ إلى الأول تعيد الربط كما كان
        $this->actingAs($this->owner)->post("/odoo/projects/{$p->id}/conn", ['conn' => 'default']);
        $this->assertSame(44, Odoo::partnerOf($p->fresh())['id']);
    }

    public function test_h5_linking_stamps_the_connection(): void
    {
        $p = Project::create(['name' => 'مشروع', 'status' => 'نشط']);
        $this->actingAs($this->owner)->post("/odoo/projects/{$p->id}/link", ['pid' => 9, 'pname' => 'ش'])->assertRedirect();
        $this->assertSame('default', ((array) $p->fresh()->meta)['odoo_partner_conn']);
    }

    /* ── H6 ── */

    public function test_h6_a_key_that_cannot_be_decrypted_is_an_error_and_ciphertext_never_leaves(): void
    {
        $c = $this->conn('خادم', 'b.example.com');
        $foreign = (new Encrypter(random_bytes(32), config('app.cipher')))->encryptString('secret');
        DB::table('odoo_connections')->where('id', $c->id)->update(['key_cipher' => $foreign]);
        Http::fake();
        $cli = Odoo::for($c->fresh());
        $this->assertFalse($cli->ready());
        $this->assertStringContainsString('تشفير', (string) $cli->error());
        try { $cli->login(); $this->fail(); } catch (\RuntimeException) {}
        $this->assertCount(0, Http::recorded());

        // والقديمُ الصريح يبقى يعمل
        DB::table('odoo_connections')->where('id', $c->id)->update(['key_cipher' => 'plain-legacy']);
        $this->assertTrue(Odoo::for($c->fresh())->ready());
    }

    public function test_h6_the_default_key_that_cannot_be_decrypted_says_so(): void
    {
        $foreign = (new Encrypter(random_bytes(32), config('app.cipher')))->encryptString('secret');
        $this->hubSetting('odoo.key', 'enc:' . $foreign);
        $this->assertStringContainsString('تشفير', (string) Odoo::for(null)->error());
    }

    public function test_h6_other_senders_do_not_send_ciphertext_either(): void
    {
        $foreign = (new Encrypter(random_bytes(32), config('app.cipher')))->encryptString('secret');
        $this->assertTrue(\App\Casts\EncryptedOrPlain::locked($foreign));
        foreach (['plain-legacy', '', null, 'eyJhbGciOiJIUzI1NiJ9.e30.x', \Illuminate\Support\Facades\Crypt::encryptString('ok')] as $v) {
            $this->assertFalse(\App\Casts\EncryptedOrPlain::locked($v));
        }

        $v = \App\Models\VaultSecret::create(['title' => 'رمز', 'type' => 'API', 'secret_cipher' => 'x']);
        DB::table('vault_secrets')->where('id', $v->id)->update(['secret_cipher' => $foreign]);
        $this->hubSetting('security.edge_adapter', 'cloudflare');
        $this->hubSetting('security.edge_cloudflare_secret_ref', $v->id);
        $this->assertFalse(\App\Support\Security\EdgeDefense::configured());

        $h = \App\Models\Webhook::create(['name' => 'w', 'url' => 'https://hook.example.com/x', 'events' => '*', 'secret' => 's', 'active' => true]);
        DB::table('webhooks')->where('id', $h->id)->update(['secret' => $foreign]);
        Http::fake();
        $d = \App\Models\WebhookDelivery::create(['webhook_id' => $h->id, 'event' => 'x', 'event_id' => (string) \Illuminate\Support\Str::uuid(), 'payload' => '{}', 'state' => 'queued', 'tries' => 0, 'created_at' => now()]);
        $this->assertFalse(\App\Support\Ops\WebhookDispatcher::send($d->fresh()));
        $this->assertCount(0, Http::recorded(), 'وُقّعت الرسالةُ بنصٍّ مشفّر');
        $this->assertStringContainsString('تشفير', (string) $d->fresh()->error);
    }

    /* ── H7 ── */

    public function test_h7_a_healthy_server_does_not_hide_a_dead_one(): void
    {
        $a = $this->conn('سليم', 'a.example.com');
        $b = $this->conn('ميت', 'b.example.com');
        Http::fake([
            'https://a.example.com/*' => Http::response(['jsonrpc' => '2.0', 'result' => ['server_version' => '19.0']]),
            'https://b.example.com/*' => Http::response('x', 502),
        ]);
        try { Odoo::for($b)->serverVersion(); } catch (\RuntimeException) {}
        $this->travel(1)->minutes();
        Odoo::for($a)->serverVersion();
        Cache::forget('settings:all');
        $i = Integrations::installed()['odoo'];
        $this->assertSame(Integrations::FAILED, $i['health']);
        $this->assertStringContainsString('ميت', (string) $i['last_error']);

        $b->update(['active' => false]);
        $this->assertSame(Integrations::CONNECTED, Integrations::installed()['odoo']['health'], 'المعطّلُ عمداً لا يُحسب عطلاً');
    }
}
