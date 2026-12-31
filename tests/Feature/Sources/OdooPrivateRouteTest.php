<?php

namespace Tests\Feature\Sources;

use App\Http\Controllers\Web\OdooAccessController;
use App\Models\OdooConnection;
use App\Models\OdooPrivateRoute;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Support\Ai\Gateway\AiGateway;
use App\Support\Ops\Odoo;
use App\Support\Ops\Uptime;
use App\Support\Ops\WebhookDispatcher;
use App\Support\Platform\Redactor;
use App\Support\Platform\Settings;
use App\Support\Security\SecurityPosture;
use App\Support\Sources\Odoo\ConnectionCard;
use App\Support\Sources\Odoo\MirrorSync;
use App\Support\Sources\Odoo\OdooAddress;
use App\Support\Sources\Odoo\OdooFailure;
use App\Support\Sources\Odoo\PrivateRoute;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\ServesForReal;
use Tests\TestCase;

/**
 * **إذنٌ لوجهةٍ خاصةٍ واحدةٍ لاتصالٍ واحد**: مغلقٌ أصلاً، ولا يفتح غيرَه، ولا يتعلّم شيئاً، ويُغلق في الطلب التالي.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Odoo/{PrivateDestinationTest,PrivateCertificateTest,OnlyOdooReachesInsideTest}.php
 */
class OdooPrivateRouteTest extends TestCase
{
    use ServesForReal;

    private const HOST = 'erp.company.example';
    private const INSIDE = 'https://erp.company.example';
    private const AT = '10.20.30.5';

    /** @var array<string, list<string>> الاسمُ ⇒ جوابُ DNS */
    private array $names = [];

    /** @var list<array<string, mixed>> خياراتُ كلِّ طلبٍ خرج */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->names = [self::HOST => [self::AT]];
        $this->app->instance('hub.dns', fn (string $h) => $this->names[$h] ?? ['93.184.216.34']);
        $this->app->instance('hub.own_addresses', ['172.18.0.4']);
        Http::fake(function ($request, array $options) {
            $this->sent[] = $options + ['url' => $request->url()];

            return Http::response(['jsonrpc' => '2.0', 'result' => 7]);
        });
    }

    private function sure(): static
    {
        return $this->actingAs($this->owner)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
    }

    private function server(string $url = self::INSIDE, string $name = 'أودو الداخل'): OdooConnection
    {
        return OdooConnection::query()->create(['name' => $name, 'url' => $url, 'db' => 'd', 'username' => 'r@example.test', 'key_cipher' => 'k', 'active' => true]);
    }

    /** اتصالٌ أُذن بوجهته */
    private function allowed(?OdooConnection $c = null, ?string $certificate = null): OdooConnection
    {
        $c ??= $this->server();
        $route = PrivateRoute::ask($c->id, (string) $c->url);
        $this->assertNull(PrivateRoute::allow($route, PrivateRoute::seen($route), 'خادمُنا', $certificate, $this->owner));

        return $c;
    }

    private function whyRefused(OdooConnection|string|null $c): string
    {
        $before = count($this->sent);
        try {
            Odoo::for($c)->serverVersion();
        } catch (OdooFailure $e) {
            $this->assertSame(OdooFailure::TRANSPORT, $e->kind);
            $this->assertCount($before, $this->sent, 'خرج الطلبُ ثم رُفض');

            return $e->getMessage();
        }

        return '';
    }

    /** ردُّ أودو الوهميّ ليس إصداراً: ما يهمّ هنا هل خرج الطلب */
    private function reaches(OdooConnection|string|null $c): bool
    {
        $before = count($this->sent);
        try {
            Odoo::for($c)->login(fresh: true);
        } catch (OdooFailure) {
        }

        return count($this->sent) === $before + 1;
    }

    public function test_مغلقٌ_حتى_يرى_المالكُ_الوجهةَ_ويأذن_بها_بتأكيد_هويته_وسببه(): void
    {
        $body = ['name' => 'أودو الداخل', 'url' => self::INSIDE, 'db' => 'd', 'username' => 'r@example.test', 'key' => 'k'];
        // بلا العلامة لا يُحفظ أصلاً، ويُدلّ عليها
        $this->actingAs($this->owner)->post(route('integrations.odoo.store'), $body)->assertSessionHasErrors('url');
        $this->assertStringContainsString('الخادم داخل شبكةٍ خاصة', session('errors')->first('url'));
        $this->assertSame(0, OdooConnection::query()->count());

        // بها يُحفظ وتُسجَّل وجهتُه بلا إذن، ولا يُنادى
        $this->post(route('integrations.odoo.store'), $body + ['private' => 1])->assertSessionHasNoErrors();
        $c = OdooConnection::query()->sole();
        $route = OdooPrivateRoute::query()->sole();
        $this->assertSame([$c->id, 'https', self::HOST, 443, self::AT, null], [$route->connection_id, $route->scheme, $route->host, $route->port, $route->addresses, $route->allowed_at]);
        $this->assertStringContainsString(PrivateRoute::WAITING, $this->whyRefused($c));
        $this->get(route('integrations.odoo'))->assertOk()->assertSee('ينتظر إذنَ الوجهة')->assertSee('راجع الوجهة');

        // تأكيدُ الهوية قبل النموذج وقبل التنفيذ
        $allow = route('integrations.odoo.route', $c->id);
        $page = route('integrations.odoo', ['allow' => $c->id]);
        $this->get($page)->assertRedirect(route('stepup.show', ['next' => route('integrations.odoo', ['allow' => $c->id], false)]));
        $form = ['reason' => 'خادمُ الشركة على Tailscale', 'seen' => PrivateRoute::seen($route)];
        $this->post($allow, $form)->assertRedirect(route('stepup.show', ['next' => route('integrations.odoo', ['allow' => $c->id], false)]));
        $this->assertNull($route->fresh()->allowed_at);

        // يرى المضيفَ والمنفذَ والعنوانَ بعينها، ولا إذنَ بلا سبب
        $this->sure()->get($page)->assertOk()->assertSee('https://erp.company.example:443')->assertSee(self::AT)->assertSee('ائذن بهذه الوجهة');
        $this->post($allow, ['reason' => ' '] + $form)->assertSessionHasErrors('reason');
        $this->assertNull($route->fresh()->allowed_at);
        $this->post($allow, $form)->assertSessionHasNoErrors()->assertRedirect(route('integrations.odoo'));

        $this->assertTrue($this->reaches($c));
        $last = end($this->sent);
        $this->assertSame([CURLOPT_RESOLVE => [self::HOST . ':443:' . self::AT]], $last['curl']);
        $this->assertSame(['', false, true], [$last['proxy'], $last['allow_redirects'], $last['verify']]);
        $this->get(route('integrations.odoo'))->assertOk()->assertSee('بإذن المالك')->assertSee('خادمُ الشركة على Tailscale')->assertSee('أغلق الوجهةَ الخاصة');

        $audit = DB::table('audits')->where('action', OdooAccessController::AUDIT_ALLOW)->sole();
        $this->assertSame($this->owner->id, $audit->user_id);
        $after = json_decode((string) $audit->after, true);
        $this->assertSame([$route->id, 'خادمُ الشركة على Tailscale', null], [$after['route'], $after['reason'], $audit->company_id]);
        $this->assertSame('INTEGRATION_CHANGED', $audit->category);
        // والعنوانُ في بطاقته، برقم الإذن الذي في السجلّ
        $this->get(route('integrations.odoo'))->assertSeeInOrder([self::AT, $route->id]);
    }

    /** يقرأ السجلَّ من ليس مالكاً: لا العنوانُ الداخليّ ولا بصمتُه (تُخمَّن)، ولا قاعدةُ أودو ومستخدمُه إلا بصمةً. والعامُّ يُقرأ */
    public function test_السجلُّ_لا_يحمل_العنوانَ_الداخليّ_ولا_القاعدةَ_ولا_المستخدم_من_أيِّ_باب(): void
    {
        $other = '10.20.30.77';
        $this->names[$other] = [$other];
        $body = ['name' => 'أودو الداخل', 'url' => self::INSIDE, 'db' => 'prod-db-440917', 'username' => 'reader-440917@example.test', 'key' => 'k', 'private' => 1];
        $this->sure()->post(route('integrations.odoo.store'), $body)->assertSessionHasNoErrors();
        $id = (string) OdooConnection::query()->sole()->id;
        $this->post(route('integrations.odoo.route', $id), ['reason' => 'خادمُنا', 'seen' => PrivateRoute::seen(PrivateRoute::of($id))])->assertSessionHasNoErrors();
        $this->delete(route('integrations.odoo.route.close', $id))->assertSessionHasNoErrors();
        $this->put(route('integrations.odoo.update', $id), ['url' => 'https://odoo.example.com', 'db' => 'prod-db-551028', 'private' => 0] + $body)->assertSessionHasNoErrors();
        $this->put(route('integrations.odoo.update', $id), ['url' => 'https://' . $other, 'username' => 'reader-551028@example.test'] + $body)->assertSessionHasNoErrors();
        $this->post(route('integrations.odoo.defaults'), $body)->assertSessionHasNoErrors();
        $this->post(route('settings.update'), ['odoo_url' => 'https://main.example.com', 'odoo_db' => 'prod-db-662139', 'odoo_user' => 'reader-662139@example.test', 'odoo_key' => 'k2'])->assertSessionHasNoErrors();
        // واسمٌ لا يُحلّ لا يُعرف أداخليٌّ هو
        $this->names['gone.example.com'] = [];
        DB::table('odoo_connections')->where('id', $id)->update(['url' => 'https://gone.example.com']);
        $this->put(route('integrations.odoo.update', $id), ['url' => 'https://odoo.example.com', 'private' => 0] + $body)->assertSessionHasNoErrors();

        $said = DB::table('audits')->where('module', 'settings')->orderBy('id')->get()
            ->map(fn (object $a) => json_encode([$a->name, $a->reason, json_decode((string) $a->before, true), json_decode((string) $a->after, true)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))->implode("\n");
        foreach ([self::HOST, self::AT, $other, 'gone.example.com', 'prod-db-', 'reader-'] as $leak) {
            $this->assertStringNotContainsString($leak, $said);
            $this->assertStringNotContainsString(Redactor::fingerprint($leak), $said);
        }
        $this->assertStringNotContainsString(Redactor::fingerprint(self::INSIDE), $said);
        foreach (['https://odoo.example.com', 'https://main.example.com', Redactor::fingerprint('prod-db-440917'), Redactor::fingerprint('prod-db-551028'), Redactor::fingerprint('prod-db-662139'),
            Redactor::fingerprint('reader-440917@example.test'), Redactor::fingerprint('reader-551028@example.test'), Redactor::fingerprint('reader-662139@example.test')] as $told) $this->assertStringContainsString($told, $said);
        // وتاريخُ الإعدادات يقرؤه المالكُ وحدَه، وتُستعاد منه القيمة
        $this->assertSame(['prod-db-440917', 'prod-db-662139'], DB::table('setting_changes')->where('key', 'odoo.db')->orderBy('id')->pluck('after')->map(fn ($v) => json_decode((string) $v))->all());
    }

    /** وإلا عاد النموذجُ بلا علامته، ورُدّ الحفظُ التالي بأن العنوانَ داخليّ */
    public function test_حفظٌ_رُدّ_يعيد_علامةَ_الشبكة_الخاصة_إلى_نموذجه_وحدَه(): void
    {
        $c = $this->server('https://odoo.example.com');
        $body = ['name' => '', 'url' => self::INSIDE, 'db' => '', 'username' => 'r', 'key' => 'k'];
        foreach ([['post', 'integrations.odoo.store', [], 'new'], ['put', 'integrations.odoo.update', [$c->id], $c->id], ['post', 'integrations.odoo.defaults', [], 'default']] as [$verb, $name, $args, $form]) {
            foreach ([1 => ['private' => 1], 0 => []] as $ticked => $more) {
                $this->actingAs($this->owner)->from(route('integrations.odoo'))->{$verb}(route($name, $args), $body + $more + ['_form' => $form])->assertSessionHasErrors('db');
                $html = (string) $this->get(route('integrations.odoo'))->assertOk()->getContent();
                $this->assertSame([3, $ticked], [substr_count($html, 'name="private"'), substr_count($html, 'name="private" value="1" checked')], $name);
            }
        }
    }

    /** ما لا يُفتح بأيِّ إذن: لا يُسأل عنه، ولا يُنادى ولو كُتب في القاعدة أنه مأذون */
    public function test_عناوينُ_لا_يفتحها_إذنٌ_أيّاً_كان_من_كتبه(): void
    {
        foreach (['127.0.0.1' => 'هذا الخادم', '127.8.8.8' => 'هذا الخادم', '::1' => 'هذا الخادم', '::ffff:127.0.0.1' => 'هذا الخادم', '172.18.0.4' => 'هذا الخادم', '::ffff:172.18.0.4' => 'هذا الخادم',
            '169.254.169.254' => 'السحابة', '168.63.129.16' => 'السحابة', '100.100.100.200' => 'السحابة', 'fd00:ec2::254' => 'السحابة', '::ffff:169.254.169.254' => 'السحابة',
            '224.0.0.1' => 'ليس عنوانَ شبكةٍ خاصة', '0.0.0.0' => 'ليس عنوانَ شبكةٍ خاصة', '192.0.2.7' => 'ليس عنوانَ شبكةٍ خاصة', 'fe80::1' => 'السحابة'] as $ip => $why) {
            $this->names[self::HOST] = [$ip];
            foreach ([self::INSIDE, 'https://' . (str_contains($ip, ':') ? "[{$ip}]" : $ip)] as $url) {
                $this->assertStringContainsString($why, (string) PrivateRoute::whyNotAsk($url), $url . ' ⇒ ' . $ip);
                $this->assertNotNull(OdooAddress::refusal($url, true), $url . ' ⇒ ' . $ip);
                // ومن له يدٌ في القاعدة كتب أنه مأذون
                OdooPrivateRoute::query()->delete();
                $c = $this->server($url, 'أودو ' . $ip);
                OdooPrivateRoute::query()->create(OdooAddress::origin($url) + ['connection_id' => $c->id, 'addresses' => \App\Support\Security\PublicAddress::plain($ip), 'allowed_at' => now(), 'allowed_by' => $this->owner->id, 'reason' => 'x']);
                $this->assertStringContainsString($why, $this->whyRefused($c), $url . ' ⇒ ' . $ip);
                // ولا بالمفتاح العامّ معه
                $this->hubSetting('monitor.allow_private', '1');
                $this->assertStringContainsString($why, $this->whyRefused($c->fresh()), $url . ' ⇒ ' . $ip);
                $this->hubSetting('monitor.allow_private', '0');
            }
        }
        $this->assertSame([], $this->sent);
    }

    public function test_منافذُ_القواعد_والإدارة_لا_تُفتح(): void
    {
        foreach ([22, 2375, 3306, 5432, 6379, 8006, 9200, 10250] as $port) {
            $this->assertStringContainsString('لقاعدة بياناتٍ أو إدارة', (string) PrivateRoute::whyNotAsk(self::INSIDE . ':' . $port), (string) $port);
            $this->actingAs($this->owner)->post(route('integrations.odoo.store'), ['name' => 'x', 'url' => self::INSIDE . ':' . $port, 'db' => 'd', 'username' => 'r', 'key' => 'k', 'private' => 1])->assertSessionHasErrors('url');
        }
        $this->assertSame(0, OdooConnection::query()->count());
        foreach ([80, 443, 8069, 8443] as $port) $this->assertNull(PrivateRoute::whyNotAsk(self::INSIDE . ':' . $port), (string) $port);
    }

    /** كلُّ شبكةٍ خاصةٍ تُؤذن، ومنها Tailscale. ولا يُؤذن بنطاقٍ ولا باسمٍ يؤدّي إلى عامٍّ وخاصّ معاً */
    public function test_ما_يُؤذن_به_شبكاتُ_الشركات_وحدَها(): void
    {
        foreach (['10.0.0.9', '172.16.4.4', '192.168.1.20', '100.64.0.7', '100.101.102.103', 'fd7a:115c:a1e0::1'] as $ip) {
            $this->names[self::HOST] = [$ip];
            $this->assertNull(PrivateRoute::whyNotAsk(self::INSIDE), $ip);
            OdooPrivateRoute::query()->delete();
            $this->assertTrue($this->reaches($this->allowed($this->server(self::INSIDE, 'أودو ' . $ip))), $ip);
        }
        // ولا باسمٍ يؤدّي إلى عناوينَ لا يراجعها أحدٌ بعينه
        $many = array_map(fn (int $i) => '10.0.0.' . $i, range(1, 40));
        foreach ([[self::AT, '8.8.8.8'], ['8.8.8.8'], [self::AT, '127.0.0.1'], $many] as $answer) {
            $this->names[self::HOST] = $answer;
            $this->assertNotNull(PrivateRoute::whyNotAsk(self::INSIDE), implode('،', $answer));
        }
        $this->actingAs($this->owner)->post(route('integrations.odoo.store'), ['name' => 'كثير', 'url' => self::INSIDE, 'db' => 'd', 'username' => 'r', 'key' => 'k', 'private' => 1])->assertSessionHasErrors('url');
    }

    /** اسمٌ كأسماء الإنترنت لخادمٍ خاصّ: لا يُقال إن المفتاحَ يسافر على الإنترنت، لا في شاشته ولا في مركز الأمن */
    public function test_http_داخل_الشبكة_الخاصة_ليس_مفتاحاً_مكشوفاً_على_الإنترنت(): void
    {
        $this->names['odoo.tail1234.ts.net'] = ['100.101.102.103'];
        $url = 'http://odoo.tail1234.ts.net:8069';
        $row = fn (): array => collect(SecurityPosture::checks())->firstWhere('key', 'odoo_http');
        $say = fn (OdooConnection $c): string => json_encode(ConnectionCard::of($c->fresh(), PrivateRoute::of($c->id)), JSON_UNESCAPED_UNICODE);

        $waits = $this->server($url, 'ينتظر');
        PrivateRoute::ask($waits->id, $url);
        $open = $this->allowed($this->server($url, 'مأذون'));
        foreach ([$waits, $open] as $c) $this->assertStringNotContainsString('على الإنترنت', $say($c), $c->name);
        $this->assertSame(['ok', 0], [$row()['tone'], $row()['n']]);
        $this->sure()->put(route('integrations.odoo.update', $open->id), ['name' => 'مأذون', 'url' => $url, 'db' => 'd', 'username' => 'r@example.test'])->assertSessionHasNoErrors()->assertSessionMissing('warn');

        // وبلا إذنٍ يبقى التحذيرُ لاسمٍ مثله
        $plain = $this->server('http://odoo.example.com', 'مكشوف');
        $this->assertStringContainsString('على الإنترنت', $say($plain));
        $this->assertSame(['bad', 1], [$row()['tone'], $row()['n']]);
    }

    /** طُلب لخادمٍ خاصّ ثم صار اسمُه يؤدّي إلى الإنترنت قبل الإذن: لا يخرج إليه المفتاحُ حتى يقرّر المالك */
    public function test_طلبٌ_معلَّق_صار_اسمُه_عامّاً_لا_يُنادى(): void
    {
        $c = $this->server();
        PrivateRoute::ask($c->id, self::INSIDE);
        $this->names[self::HOST] = ['93.184.216.34'];
        $this->assertStringContainsString(PrivateRoute::WAITING, $this->whyRefused($c));
        // ويُلغى الطلبُ فيعود خادماً على الإنترنت كغيره
        $this->sure()->get(route('integrations.odoo'))->assertOk()->assertSee('ألغِ الطلب');
        $this->delete(route('integrations.odoo.route.close', $c->id))->assertSessionHas('ok', 'أُلغي طلبُ الإذن لاتصال «أودو الداخل»');
        $this->assertTrue($this->reaches($c));
    }

    /** إذنُ اتصالٍ ليس إذنَ غيره، ولا يخرج به شيءٌ سوى أودو: لا الخطّافات ولا المراقبة ولا بوّابةُ الذكاء */
    public function test_فتحُ_وجهةٍ_لاتصال_لا_يفتحها_لغيره(): void
    {
        $c = $this->allowed();
        $this->assertTrue($this->reaches($c));
        $this->sent = [];

        $other = $this->server(self::INSIDE, 'اتصالٌ آخر');
        $this->assertStringContainsString('داخل شبكةٍ خاصة', $this->whyRefused($other));
        foreach (['odoo.url' => self::INSIDE, 'odoo.db' => 'd', 'odoo.user' => 'r', 'odoo.key' => 'k'] as $k => $v) $this->hubSetting($k, $v);
        $this->assertNotSame('', $this->whyRefused(null));

        $this->assertFalse(hub_outbound_ok(self::INSIDE . '/')['ok']);
        $h = Webhook::create(['name' => 'w', 'url' => self::INSIDE . '/h', 'secret' => 's', 'events' => '*', 'active' => true]);
        $d = WebhookDelivery::create(['webhook_id' => $h->id, 'event' => 'clients.created', 'event_id' => 'e1', 'payload' => '{}', 'state' => 'queued', 'tries' => 0, 'created_at' => now()]);
        $this->assertFalse(WebhookDispatcher::send($d));
        $s = Server::create(['name' => 'خادم', 'provider' => 'x', 'status' => 'نشط', 'monitor_url' => self::INSIDE . '/health', 'monitor_on' => true]);
        $this->assertStringContainsString('عنوان داخلي', (string) Uptime::check('servers', $s)['error']);
        Settings::put('ai.gateway_url', self::INSIDE, 'ai');
        $this->assertFalse(AiGateway::outboundGate(self::INSIDE . '/v1/models')['ok']);
        $this->assertSame([], $this->sent, 'خرج شيءٌ إلى داخل الشبكة بإذنٍ أُعطي لاتصال أودو');

        // والإذنُ لا يُسأل عنه إلا من عميل أودو، ومن الأمر الذي يقول ما يبلغه العميلُ ولا ينادي أحداً
        $asks = [];
        foreach ((new \Symfony\Component\Finder\Finder())->files()->in(app_path())->name('*.php') as $f) {
            if (preg_match('/PrivateRoute::(about|judge|of)\(|OdooAddress::way\(/', $f->getContents()) === 1) $asks[] = $f->getFilename();
        }
        sort($asks);
        $this->assertSame(['HubOutboundCheck.php', 'Odoo.php', 'OdooAccessController.php', 'OdooAddress.php', 'OdooConnectionController.php', 'PrivateRoute.php'], $asks);
    }

    public function test_الإذنُ_لمنفذٍ_ومخطَّطٍ_واحد(): void
    {
        $c = $this->allowed();
        foreach ([self::INSIDE . ':8443', 'http://' . self::HOST, 'https://also.company.example'] as $url) {
            $this->names['also.company.example'] = [self::AT];
            // كتابةٌ من غير الشاشة: الإذنُ باقٍ في صفّه ولا يصلح لها
            DB::table('odoo_connections')->where('id', $c->id)->update(['url' => $url]);
            $this->assertNotSame('', $this->whyRefused($c->fresh()), $url);
        }
        DB::table('odoo_connections')->where('id', $c->id)->update(['url' => self::INSIDE . '/']);
        $this->assertTrue($this->reaches($c->fresh()));
    }

    /** اسمٌ صار يؤدّي إلى مكانٍ آخر يُرفض، ولا يُضاف إلى الإذن شيء، ولو كان المفتاحُ العامُّ مفتوحاً */
    public function test_اسمٌ_صار_يؤدّي_إلى_مكانٍ_آخر_يُرفض_ولا_يتعلّم_الإذن(): void
    {
        $c = $this->allowed();
        foreach (['0', '1'] as $global) {
            $this->hubSetting('monitor.allow_private', $global);
            foreach ([['10.20.30.6'], [self::AT, '10.20.30.6'], [self::AT, '93.184.216.34'], ['93.184.216.34'], ['127.0.0.1'], []] as $answer) {
                $this->names[self::HOST] = $answer;
                $this->assertNotSame('', $this->whyRefused($c), implode('،', $answer) . ' والمفتاحُ العامّ ' . $global);
            }
        }
        $this->assertSame(self::AT, OdooPrivateRoute::query()->sole()->addresses);
        // والكتابةُ الأخرى للعنوان نفسِه هي العنوانُ نفسُه
        $this->names[self::HOST] = ['::ffff:' . self::AT];
        $this->assertTrue($this->reaches($c));
        $this->assertSame([self::HOST . ':443:' . self::AT], end($this->sent)['curl'][CURLOPT_RESOLVE]);
    }

    public function test_الإغلاقُ_يبلغ_الطلبَ_التالي_لعميلٍ_يقرأ_الآن(): void
    {
        $c = $this->allowed();
        $odoo = Odoo::for($c);
        $odoo->login(fresh: true);
        $this->assertCount(1, $this->sent);
        // بلا تأكيد هوية: يمنع ولا يفتح
        $this->actingAs($this->owner)->delete(route('integrations.odoo.route.close', $c->id))->assertSessionHasNoErrors();
        try {
            $odoo->login(fresh: true);
            $this->fail('بقي يُقرأ بعد الإغلاق');
        } catch (OdooFailure) {
            $this->assertCount(1, $this->sent);
        }
        $this->assertSame(1, DB::table('audits')->where('action', OdooAccessController::AUDIT_CLOSE)->count());
        // إغلاقٌ ثانٍ لا يكتب قيداً
        $this->delete(route('integrations.odoo.route.close', $c->id))->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('audits')->where('action', OdooAccessController::AUDIT_CLOSE)->count());
    }

    /** تبديلُ عنوان الاتصال يُسقط الإذن، والعودةُ إلى العنوان الأوّل لا تُحييه */
    public function test_يسقط_الإذن_إن_تبدّل_العنوان(): void
    {
        $c = $this->allowed();
        $save = fn (string $url, array $over = []) => $this->sure()->put(route('integrations.odoo.update', $c->id), $over + ['name' => $c->name, 'url' => $url, 'db' => 'd', 'username' => 'r@example.test', 'key' => '']);
        // حفظٌ لم يتبدّل فيه العنوان يبقيه
        $save(self::INSIDE . '/', ['notes' => 'ملاحظة'])->assertSessionHasNoErrors();
        $this->assertNotNull(PrivateRoute::of($c->id)?->allowed_at);
        $this->assertTrue($this->reaches($c->fresh()));

        $save('https://public.example.com', ['key' => 'k2'])->assertSessionHasNoErrors()->assertSessionHas('ok', fn (string $v) => str_contains($v, 'سقط إذنُ الوجهة'));
        $this->assertNull(PrivateRoute::of($c->id));
        $save(self::INSIDE)->assertSessionHasErrors('url');
        $save(self::INSIDE, ['private' => 1, 'key' => 'k'])->assertSessionHasNoErrors();
        $this->assertNull(PrivateRoute::of($c->id)?->allowed_at, 'العودةُ إلى العنوان أحيت إذناً سقط');
        $this->assertNotSame('', $this->whyRefused($c->fresh()));
    }

    /** ولاتصال الإعدادات كذلك، ولو بُدّل رابطُه من شاشة الإعدادات لا من هنا */
    public function test_الاتصالُ_الافتراضي_يُؤذن_له_ويسقط_إذنه_من_أي_باب(): void
    {
        $form = ['url' => self::INSIDE, 'db' => 'd', 'username' => 'r@example.test', 'key' => 'k'];
        $this->sure()->post(route('integrations.odoo.defaults'), $form)->assertSessionHasErrors('url');
        $this->assertSame('', (string) setting('odoo.url', ''));
        $this->post(route('integrations.odoo.defaults'), $form + ['private' => 1])->assertSessionHasNoErrors()->assertRedirect(route('integrations.odoo', ['allow' => 'default']));
        $this->assertStringContainsString(PrivateRoute::WAITING, $this->whyRefused(null));
        $this->get(route('integrations.odoo', ['allow' => 'default']))->assertOk()->assertSee('ائذن بهذه الوجهة')->assertSee(self::AT);
        $this->post(route('integrations.odoo.route', 'default'), ['reason' => 'خادمُنا', 'seen' => PrivateRoute::seen(PrivateRoute::of('default'))])->assertSessionHasNoErrors();
        $this->assertTrue($this->reaches(null));
        // حفظُ الإعدادات بلا تبديل الرابط لا يُسقطه
        $this->post(route('settings.update'), ['odoo_url' => self::INSIDE, 'odoo_db' => 'd2', 'odoo_user' => 'r@example.test'])->assertSessionHasNoErrors();
        $this->assertTrue($this->reaches(null));
        $this->post(route('settings.update'), ['odoo_url' => 'https://public.example.com', 'odoo_db' => 'd2', 'odoo_user' => 'r@example.test', 'odoo_key' => 'k2'])->assertSessionHasNoErrors();
        $this->assertNull(PrivateRoute::of('default'));
        // والكاتبُ الواحد لا يقبل العودةَ بلا إذن، من أيِّ باب
        $this->post(route('settings.update'), ['odoo_url' => self::INSIDE, 'odoo_db' => 'd2', 'odoo_user' => 'r@example.test', 'odoo_key' => 'k'])->assertSessionHasErrors();
        $this->artisan('hub:set', ['key' => 'odoo.url', 'value' => self::INSIDE])->assertFailed();
        $this->assertSame('https://public.example.com', setting('odoo.url'));
    }

    /** شخصٌ لا يأذن بغير ما رآه */
    public function test_وجهةٌ_تبدّلت_بين_العرض_والإذن_تُردّ_ويُعرض_الجديد(): void
    {
        $c = $this->server();
        $route = PrivateRoute::ask($c->id, self::INSIDE);
        $seen = PrivateRoute::seen($route);
        $allow = fn (string $seen) => $this->sure()->post(route('integrations.odoo.route', $c->id), ['reason' => 'خادمُنا', 'seen' => $seen]);

        $this->names[self::HOST] = ['10.20.30.99'];
        $allow($seen)->assertSessionHasErrors('route');
        $route->refresh();
        $this->assertSame(['10.20.30.99', null], [$route->addresses, $route->allowed_at]);
        $allow($seen)->assertSessionHasErrors('route');
        $this->assertNull($route->fresh()->allowed_at);
        $allow(PrivateRoute::seen($route))->assertSessionHasNoErrors();
        $this->assertNotNull($route->fresh()->allowed_at);

        // وطلبٌ أُعيد لرابطٍ آخر: بصمةُ الأوّل لا تصلح له
        $two = $this->server('https://two.company.example', 'ثانٍ');
        $this->names['two.company.example'] = ['10.20.30.5'];
        PrivateRoute::ask($two->id, 'https://two.company.example');
        $this->post(route('integrations.odoo.route', $two->id), ['reason' => 'x', 'seen' => $seen])->assertSessionHasErrors('route');
        $this->post(route('integrations.odoo.route', $two->id), ['reason' => 'x'])->assertSessionHasErrors('seen');
        $this->assertNull(PrivateRoute::of($two->id)->allowed_at);
    }

    /** غيرُ المالك لا يرى ولا يأذن ولا يُغلق ولا يمسح، ولو ملك كلَّ الوحدات */
    public function test_المالكُ_وحدَه(): void
    {
        $c = $this->allowed();
        $role = Role::create(['name' => 'مدير', 'is_owner' => false, 'scope' => 'all', 'flags' => ['secrets' => 1, 'monitor' => 1, 'audit' => 1, 'users' => 1],
            'matrix' => array_fill_keys(array_keys((array) config('hub.modules')), ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1])]);
        $u = User::create(['name' => 'مدير', 'email' => 'm@example.test', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
        foreach ([$u, $this->employee, $this->viewer] as $who) {
            $this->actingAs($who)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
            $this->get(route('integrations.odoo', ['allow' => $c->id]))->assertForbidden()->assertDontSee(self::AT);
            $this->post(route('integrations.odoo.route', $c->id), ['reason' => 'x', 'seen' => str_repeat('a', 64)])->assertForbidden();
            $this->delete(route('integrations.odoo.route.close', $c->id))->assertForbidden();
            $this->post(route('integrations.odoo.purge', $c->id), ['name' => $c->name])->assertForbidden();
        }
        $this->assertNotNull(PrivateRoute::of($c->id)->allowed_at);
        auth()->logout();
        $this->post(route('integrations.odoo.route', $c->id), [])->assertRedirect(route('login'));
    }

    public function test_حذفُ_الاتصال_يُسقط_إذنه(): void
    {
        $c = $this->allowed();
        $this->actingAs($this->owner)->delete(route('integrations.odoo.destroy', $c->id))->assertSessionHasNoErrors();
        $this->assertSame(0, OdooPrivateRoute::query()->count());
    }

    /* ───────────── الشهادة ───────────── */

    public function test_ما_يُلصق_يُقرأ_قبل_أن_يُحفظ(): void
    {
        [$ca, $caKey] = $this->authority();
        [$own, $key] = $this->certificate(self::HOST, $ca, $caKey);
        openssl_pkey_export($key, $private);
        $c = $this->server();
        $route = PrivateRoute::ask($c->id, self::INSIDE);
        $say = fn (string $pasted) => PrivateRoute::readCertificate($pasted, self::HOST)[1];

        $this->assertStringContainsString('مفتاحٌ خاصّ لا شهادة', (string) $say($this->pem($own) . $private));
        $this->assertStringContainsString('سلسلةُ شهادات', (string) $say($this->pem($own) . $this->pem($ca)));
        $this->assertStringContainsString('لاسمٍ آخر', (string) $say($this->pem($this->certificate('printer.company.example', $ca, $caKey)[0])));
        $this->assertStringContainsString('لم تُقرأ', (string) $say("-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----"));
        $this->assertStringContainsString('لم تُقرأ', (string) $say('كلامٌ ليس شهادة'));
        $this->assertNull($say($this->pem($this->certificate('*.company.example', $ca, $caKey)[0])));
        $this->assertNull($say($this->pem($ca)));
        $this->travel(40)->days();
        $this->assertStringContainsString('انتهت', (string) $say($this->pem($own)));
        $this->travelBack();

        // ومن الشاشة: مفتاحٌ خاصٌّ لُصق بالخطأ لا يُحفظ ولا يعود إلى الجلسة ولا إلى التدقيق
        $this->sure()->post(route('integrations.odoo.route', $c->id), ['reason' => 'خادمُنا', 'seen' => PrivateRoute::seen($route), 'certificate' => $this->pem($own) . $private])->assertSessionHasErrors('route');
        $line = explode("\n", $private)[3];
        $this->assertSame('خادمُنا', session()->getOldInput('reason'));
        $this->assertStringNotContainsString($line, json_encode([session()->all(), DB::table('audits')->get(), OdooPrivateRoute::query()->get()], JSON_UNESCAPED_SLASHES));
        $this->assertNull($route->fresh()->allowed_at);
        // وشهادةٌ مع http لا معنى لها
        $plain = $this->server('http://' . self::HOST, 'بلا تشفير');
        $r = PrivateRoute::ask($plain->id, 'http://' . self::HOST);
        $this->assertStringContainsString('لا معنى لها', (string) PrivateRoute::allow($r, PrivateRoute::seen($r), 'x', $this->pem($ca), $this->owner));
    }

    /** الشهادةُ لوجهةِ هذا الاتصال وحدَها، والتحقّقُ لا يُعطَّل لأحد */
    public function test_الشهادةُ_الخاصة_لذلك_الاتصال_وحدَه(): void
    {
        [$ca] = $this->authority();
        $c = $this->allowed(null, $this->pem($ca));
        $this->assertTrue($this->reaches($c));
        $file = end($this->sent)['verify'];
        $this->assertIsString($file);
        $this->assertSame($this->pem($ca), file_get_contents($file));
        $this->assertSame(openssl_x509_fingerprint($ca, 'sha256'), PrivateRoute::of($c->id)->fingerprint);
        // ملفٌّ ضاع أو عُبث به يُكتب من الصفّ من جديد
        file_put_contents($file, 'غيرُه');
        $this->reaches($c);
        $this->assertSame($this->pem($ca), file_get_contents($file));
        unlink($file);
        $this->reaches($c);
        $this->assertFileExists($file);

        $public = $this->server('https://public.example.com', 'عامّ');
        $this->assertTrue($this->reaches($public));
        $this->assertTrue(end($this->sent)['verify']);
        $this->sure()->get(route('integrations.odoo'))->assertOk()->assertSee('بصمةُ شهادته الخاصة (SHA-256)')->assertSee(strtoupper(substr(openssl_x509_fingerprint($ca, 'sha256'), 0, 2)) . ':');
        foreach ((new \Symfony\Component\Finder\Finder())->files()->in([app_path('Support/Sources/Odoo'), app_path('Support/Ops')])->name('*.php') as $f) {
            $this->assertDoesNotMatchRegularExpression("/withoutVerifying\(|'verify'\s*=>\s*false/", $f->getContents(), $f->getFilename());
        }
        unlink($file);
    }

    /** بعميل HTTP الحقيقيّ وخادمٍ حقيقيّ: ما تقبله الشهادةُ المحفوظة وما ترفضه */
    public function test_على_السلك_الشهادةُ_الخاصة_تقبل_خادمها_وترفض_سواه(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        [$ca, $caKey] = $this->authority();
        $own = $this->certificate(self::HOST, $ca, $caKey);
        [$stranger] = $this->authority();   // بالاسم نفسِه
        // ملفُّ الشهادة كما يعيده الحكمُ لوجهةٍ مأذونة، والاتصالُ مثبَّتٌ على هذا الجهاز (الذي لا يُؤذن به لاتصال)
        $ask = function (int $port, ?string $pem): string {
            OdooPrivateRoute::query()->delete();
            OdooConnection::query()->forceDelete();
            $way = OdooAddress::way($this->allowed(null, $pem)->id, self::INSIDE . '/');
            $this->assertTrue($way['ok']);
            $url = self::INSIDE . ":{$port}/";

            return Http::withOptions(['proxy' => '', 'verify' => $way['verify'], 'curl' => hub_resolve_pin($url, '127.0.0.1')])->timeout(5)->get($url)->body();
        };
        $refused = function (int $port, ?string $pem) use ($ask): void {
            try {
                $ask($port, $pem);
                $this->fail('قُبلت شهادةٌ لا يعرفها أحد');
            } catch (ConnectionException $e) {
                $this->assertStringContainsString('لم تُقبل', (string) OdooAddress::whyTlsFailed($e->getMessage()));
            }
            $this->assertSame('', $this->heard($port));
        };
        $port = $this->serving('odoo', $own);
        $refused($port, null);
        $refused($port, $this->pem($stranger));
        $this->assertSame('odoo', $ask($port, $this->pem($ca)));

        // سلطةُ الشركة نفسُها، والاسمُ لجهازٍ آخر
        $refused($this->serving('odoo', $this->certificate('printer.company.example', $ca, $caKey)), $this->pem($ca));
        // وشهادةُ الخادم تثبيتٌ: أخرى من السلطة نفسها وبالاسم نفسه ليست هي
        $this->assertSame('odoo', $ask($port, $this->pem($own[0])));
        $refused($this->serving('odoo', $this->certificate(self::HOST, $ca, $caKey)), $this->pem($own[0]));
    }

    public function test_الاستيرادُ_من_خادمٍ_خاص_يمرّ_بالإذن_نفسه(): void
    {
        $c = $this->server();
        $this->assertSame('failed', MirrorSync::discover($c)['status']);
        $this->assertSame([], $this->sent);
        $this->allowed($c);
        MirrorSync::discover($c);
        $this->assertNotSame([], $this->sent);
        foreach ($this->sent as $o) $this->assertSame([self::HOST . ':443:' . self::AT], $o['curl'][CURLOPT_RESOLVE]);
    }
}
