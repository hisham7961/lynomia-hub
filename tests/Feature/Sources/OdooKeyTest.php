<?php

namespace Tests\Feature\Sources;

use App\Models\OdooConnection;
use App\Models\Role;
use App\Models\User;
use App\Support\Ops\Odoo;
use App\Support\Security\SecurityFindings;
use App\Support\Security\SecurityPosture;
use App\Support\Sources\Odoo\DefaultConnection;
use App\Support\Sources\Odoo\KeyLife;
use App\Support\Sources\Odoo\KeyRights;
use App\Support\Sources\Odoo\MethodAllowlist;
use App\Support\Sources\Odoo\MirrorSync;
use App\Support\Sources\Odoo\OdooFailure;
use App\Support\Sources\Odoo\ReadModels;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/**
 * مفتاحُ أودو: لا يخرج في شيء، ويُقال حين لا يُفكّ وحين يقترب انتهاؤه وحين يملك أكثرَ من القراءة.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Odoo/{KeyLifeTest,AccessCheckFallbackTest,ReadOnlyVerificationCommandTest}.php
 */
class OdooKeyTest extends TestCase
{
    use FakesOdooServer;

    private const H = 'odoo.example.com';
    private const KEY = 'sk-odoo-secret-771903';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->bootOdooServer();
        $this->odooKey = self::KEY;
    }

    private function server(array $over = []): OdooConnection
    {
        $c = $this->odooHost(self::H);
        $c->forceFill(['key_cipher' => self::KEY] + $over)->save();

        return $c->fresh();
    }

    private function settings(): void
    {
        foreach (['odoo.url' => 'https://' . self::H, 'odoo.db' => 'd', 'odoo.user' => 'r@example.test', 'odoo.key' => self::KEY] as $k => $v) $this->hubSetting($k, $v);
    }

    /* ───────────── لا يخرج ───────────── */

    public function test_المفتاح_لا_يخرج_في_أي_تسلسل_للنموذج(): void
    {
        $c = $this->server();
        $cipher = (string) DB::table('odoo_connections')->where('id', $c->id)->value('key_cipher');
        $this->assertNotSame('', $cipher);
        $this->assertStringNotContainsString(self::KEY, $cipher);
        foreach ([json_encode($c), json_encode($c->toArray()), $c->toJson(), json_encode(OdooConnection::query()->get()), json_encode($c->attributesToArray())] as $out) {
            $this->assertStringNotContainsString(self::KEY, $out);
            $this->assertStringNotContainsString('key_cipher', $out);
            $this->assertStringNotContainsString(mb_substr($cipher, 0, 40), $out);
        }
        $this->assertSame(self::KEY, $c->key_cipher);
    }

    /** حفظٌ رُدّ يعيد ما كُتب إلى النموذج عبر الجلسة: والمفتاحُ ليس منه، من الأبواب الثلاثة */
    public function test_مفتاحٌ_كُتب_في_حفظٍ_رُدّ_لا_يبقى_في_الجلسة_ولا_في_التدقيق(): void
    {
        $c = $this->server();
        $body = ['name' => '', 'url' => 'ليس رابطاً', 'db' => 'd', 'username' => 'r@example.test', 'key' => self::KEY];
        $this->actingAs($this->owner);
        foreach ([['post', 'integrations.odoo.store', []], ['put', 'integrations.odoo.update', [$c->id]], ['post', 'integrations.odoo.defaults', []]] as [$verb, $name, $args]) {
            $this->from(route('integrations.odoo'))->{$verb}(route($name, $args), $body)->assertRedirect()->assertSessionHasErrors('url');
            $this->assertSame('d', session()->getOldInput('db'), 'ما سواه يعود إلى النموذج');
            $this->assertNull(session()->getOldInput('key'), $name);
            $this->assertStringNotContainsString(self::KEY, json_encode(session()->all()), $name);
        }
        $this->put(route('integrations.odoo.update', $c->id), ['name' => 'أودو', 'url' => 'https://' . self::H, 'key' => 'sk-new-key-55210'] + $body)->assertSessionHasNoErrors();
        $this->assertSame('sk-new-key-55210', $c->fresh()->key_cipher);
        $kept = json_encode([DB::table('audits')->get(), DB::table('setting_changes')->get()]);
        $after = json_decode((string) DB::table('audits')->where('module', 'settings')->orderByDesc('id')->value('after'), true);
        $this->assertSame('بُدّل', $after['key']);
        foreach ([self::KEY, 'sk-new-key-55210'] as $key) $this->assertStringNotContainsString($key, $kept);
        $this->assertStringNotContainsString('sk-new-key-55210', $this->get(route('integrations.odoo'))->assertOk()->getContent());
    }

    /** خادمٌ يردّد ما أُرسل إليه: في رسالة رفضه، أو في اسم إصداره. والمفتاحُ بأيِّ كتابةٍ رُدّد بها، وما يشبه مفتاحاً غيرَه */
    #[DataProvider('protocols')]
    public function test_خادمٌ_يردّد_المفتاح_لا_يُكتب_ولا_يُعرض(?string $protocol): void
    {
        $key = 'Pa/ss&w0rd-771903';
        $other = 'BADA55C0ffeeabcdefabcdefabcdefab';
        $this->odooKey = $key;
        $c = $this->server(['protocol' => $protocol]);
        $c->forceFill(['key_cipher' => $key])->save();
        $this->openOdoo($c);
        foreach ([$key, strtoupper($key), rawurlencode($key), e($key), 'Pa\\/ss&w0rd-771903', $other, 'key_' . $other] as $i => $said) {
            $this->odooDeny[self::H . '|sale.order'] = "Invalid apikey {$said} for '{$said}' ({$said}), رقم {$i}";
            MirrorSync::run($c->fresh(), 10);
            $kept = json_encode([DB::table('odoo_sync_runs')->get(), DB::table('odoo_sync_cursors')->get(), DB::table('odoo_connections')->get()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->assertStringContainsString('Invalid apikey ***', $kept);
            foreach ([$key, $said, 'w0rd-771903', 'W0RD-771903', $other] as $leak) $this->assertStringNotContainsString($leak, $kept, "رقم {$i}");
        }
        // والرسالةُ تبقى تُقرأ: لا يُطمس فيها ما ليس مفتاحاً
        $this->odooDeny[self::H . '|sale.order'] = "You are not allowed to access 'Sales Order' (sale.order) records";
        MirrorSync::run($c->fresh(), 10);
        $this->assertStringContainsString("not allowed to access '…' (sale.order) records", (string) DB::table('odoo_sync_cursors')->where('entity', 'orders')->value('last_error'));

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response(['result' => ['server_version' => '19.0 ' . $key], 'version' => '19.0 ' . $key])]);
        $this->assertSame('19.0 ***', Odoo::for($c->fresh()->forceFill(['protocol' => null]))->serverVersion());
    }

    /** ما أُلصق وفي آخره سطرٌ جديد يُقصّ حيث يُكتب، من الشاشة والطرفيّة */
    public function test_فراغٌ_حول_بيانات_الدخول_يُقصّ_عند_كتابتها(): void
    {
        foreach (['odoo.url' => 'https://' . self::H, 'odoo.db' => 'd', 'odoo.user' => 'r@example.test', 'odoo.key' => self::KEY] as $k => $v) {
            $this->artisan('hub:set', ['key' => $k, 'value' => " {$v}\n"])->assertSuccessful();
            $this->assertSame($v, setting($k), $k);
        }
        $this->assertSame(7, Odoo::for(null)->login());
        $c = $this->server();
        $form = ['name' => 'أودو', 'url' => $c->url, 'db' => 'd', 'username' => $c->username, 'key' => " new-key-55210\r\n"];
        $this->actingAs($this->owner)->put(route('integrations.odoo.update', $c->id), $form)->assertSessionHasNoErrors();
        $this->assertSame('new-key-55210', $c->fresh()->key_cipher);
        $this->post(route('integrations.odoo.store'), ['name' => 'ثانٍ'] + $form)->assertSessionHasNoErrors();
        $this->assertSame('new-key-55210', OdooConnection::where('name', 'ثانٍ')->sole()->key_cipher);
    }

    /* ───────────── لا يُفكّ ───────────── */

    /** مفتاحُ التطبيق تبدّل: القديمُ لا يُفكّ. يُقال ذلك باسمه، ولا يُرسل نصُّه المشفَّرُ مفتاحاً */
    public function test_مفتاحٌ_لا_يُفك_يقول_سببه_ولا_يُرسل_شيء(): void
    {
        $other = new Encrypter(random_bytes(32), 'AES-256-CBC');
        $this->settings();
        $c = $this->server();
        $this->openOdoo($c);
        DB::table('odoo_connections')->where('id', $c->id)->update(['key_cipher' => $other->encryptString(self::KEY)]);
        $this->hubSetting('odoo.key', 'enc:' . $other->encryptString(self::KEY));
        $c = $c->fresh();
        $sent = count(Http::recorded());

        foreach ([Odoo::for($c), Odoo::for($c->id), Odoo::for(null)] as $odoo) {
            $this->assertFalse($odoo->ready());
            $this->assertStringContainsString('تعذّر فكُّ تشفير مفتاح أودو', (string) $odoo->error());
            try {
                $odoo->login();
                $this->fail('نودي أودو بمفتاحٍ لا يُفكّ');
            } catch (OdooFailure $e) {
                $this->assertSame(OdooFailure::CONFIG, $e->kind);
                $this->assertStringContainsString('أعد إدخال المفتاح', $e->getMessage());
            }
        }
        $r = MirrorSync::run($c, 10);
        $this->assertSame('failed', $r['status']);
        $this->assertStringContainsString('تعذّر فكُّ تشفير', (string) $r['error']);
        $this->assertSame(KeyRights::UNANSWERED, KeyRights::ask($c));
        $this->assertCount($sent, Http::recorded(), 'خرج نداءٌ بمفتاحٍ لا يُفكّ');

        $this->actingAs($this->owner)->post(route('integrations.odoo.test', $c->id))->assertSessionHasErrors('conn');
        $this->get(route('integrations.odoo'))->assertOk()->assertSee('متعثّر')->assertSee('تعذّر فكُّ تشفير مفتاح أودو');
        $this->assertCount($sent, Http::recorded());

        // وقد يُفكّ غداً بالمفتاح السابق، فلا يُبدَّل خادمُه بلا مفتاح الجديد
        $form = ['name' => $c->name, 'url' => 'https://elsewhere.example.net', 'db' => 'd', 'username' => $c->username, 'key' => ''];
        $this->put(route('integrations.odoo.update', $c->id), $form)->assertSessionHasErrors(['key' => Odoo::KEY_OF_ANOTHER]);
        $this->post(route('integrations.odoo.defaults'), $form)->assertSessionHasErrors(['key' => Odoo::KEY_OF_ANOTHER]);
    }

    /* ───────────── ينتهي ───────────── */

    /** @return list<object> */
    private function reminders(): array
    {
        return DB::table('alert_instances')->where('dedup_key', 'like', 'odoo.key_ends:%')->orderBy('id')->get()->all();
    }

    private function told(User $u): int
    {
        return DB::table('notifications_hub')->where('user_id', $u->id)->where('text', 'like', '%مفتاحُ أودو%')->count();
    }

    public function test_تذكيرٌ_واحد_قبل_انتهاء_المفتاح_لمن_يملك_الاتصالات(): void
    {
        $this->travelTo('2026-06-01 08:00:00');
        $two = User::create(['name' => 'مالكٌ ثانٍ', 'email' => 'o2@test.local', 'password' => 'Secret!2026x', 'role_id' => $this->owner->role_id, 'status' => 'نشط', 'password_changed_at' => now()]);
        $gone = User::create(['name' => 'مالكٌ موقوف', 'email' => 'o3@test.local', 'password' => 'Secret!2026x', 'role_id' => $this->owner->role_id, 'status' => 'موقوف', 'password_changed_at' => now()]);
        $c = $this->server(['key_ends_on' => '2026-06-16']);
        $this->server(['key_ends_on' => null])->forceFill(['name' => 'بلا تاريخ'])->save();
        $this->server(['key_ends_on' => '2026-06-02', 'active' => false])->forceFill(['name' => 'معطّل'])->save();

        // خمسةَ عشرَ يوماً: لا شيء بعد
        $this->artisan('hub:odoo-check')->assertSuccessful();
        $this->assertSame([], $this->reminders());

        $this->travelTo('2026-06-02 08:00:00');
        $this->artisan('hub:odoo-check')->expectsOutputToContain('مفاتيحُ انتهت أو يقترب انتهاؤها: 1')->assertSuccessful();
        $this->assertCount(1, $this->reminders());
        $this->assertSame('medium', $this->reminders()[0]->severity);
        $this->assertStringContainsString('2026-06-16', $this->reminders()[0]->title);
        $this->assertStringNotContainsString(self::KEY, json_encode($this->reminders()));
        $this->assertSame([1, 1, 0, 0, 0], array_map($this->told(...), [$this->owner, $two, $gone, $this->employee, $this->viewer]));

        // وكلَّ يومٍ بعده: التنبيهُ نفسُه، ولا إشعارَ ثانياً. ويشتدّ في أيّامه الأخيرة، ويُقال إنه انتهى
        foreach (['2026-06-03', '2026-06-10'] as $day) {
            $this->travelTo($day . ' 08:00:00');
            KeyLife::remind();
        }
        $this->assertCount(1, $this->reminders());
        $this->assertSame([1, 1], array_map($this->told(...), [$this->owner, $two]));
        $this->travelTo('2026-06-14 08:00:00');
        KeyLife::remind();
        $this->assertSame('high', $this->reminders()[0]->severity);
        $this->travelTo('2026-06-17 08:00:00');
        KeyLife::remind();
        $this->assertStringStartsWith('انتهى', $this->reminders()[0]->title);
        $this->assertCount(1, $this->reminders());

        // ولا يقف الاتصالُ عند التاريخ: أودو وحدَه يعرف
        $this->assertSame(7, Odoo::for($c->id)->login());
        $this->actingAs($this->owner)->get(route('integrations.odoo'))->assertOk()->assertSee('انتهى مفتاحُه في 2026-06-16');

        // مفتاحٌ جديدٌ بتاريخه: يُغلق القديمُ ولا يُفتح غيرُه
        $this->put(route('integrations.odoo.update', $c->id), ['name' => $c->name, 'url' => $c->url, 'db' => 'd', 'username' => $c->username, 'key' => self::KEY, 'key_ends_on' => '2027-06-16'])->assertSessionHasNoErrors();
        KeyLife::remind();
        $this->assertSame(['resolved'], array_column($this->reminders(), 'status'));
    }

    public function test_تذكيرُ_المفتاح_لا_يراه_غير_المالك(): void
    {
        $this->travelTo('2026-06-01 08:00:00');
        $this->server(['key_ends_on' => '2026-06-05']);
        KeyLife::remind();
        // يملك كلَّ الوحدات ولا يملك المنشأة
        $role = Role::create(['name' => 'مدير', 'is_owner' => false, 'scope' => 'all', 'flags' => ['monitor' => 1, 'audit' => 1], 'matrix' => array_fill_keys(array_keys((array) config('hub.modules')), ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1])]);
        $u = User::create(['name' => 'مدير', 'email' => 'm@example.test', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
        $this->actingAs($this->owner)->get(route('alerts.center'))->assertOk()->assertSee('مفتاحُ أودو');
        $this->actingAs($u)->get(route('alerts.center'))->assertOk()->assertDontSee('مفتاحُ أودو');
        $this->assertSame(0, $this->told($u));
    }

    public function test_تاريخُ_المفتاح_يُراجَع_عند_كتابته(): void
    {
        $this->travelTo('2026-06-01 08:00:00');
        $c = $this->server(['key_ends_on' => '2026-05-01']);
        $form = ['name' => 'أودو', 'url' => $c->url, 'db' => 'd', 'username' => $c->username, 'key' => ''];
        $save = fn (array $over) => $this->actingAs($this->owner)->put(route('integrations.odoo.update', $c->id), $over + $form);
        // مضى من قبل: لا يمنع حفظَ ما سواه
        $save(['key_ends_on' => '2026-05-01', 'notes' => 'x'])->assertSessionHasNoErrors();
        // ومفتاحٌ جديدٌ بتاريخٍ مضى، أو تاريخٌ جديدٌ مضى، أو بعيدٌ جدّاً، أو ليس تاريخاً: خطأُ كتابة
        foreach ([['key_ends_on' => '2026-05-01', 'key' => 'k2'], ['key_ends_on' => '2026-05-20'], ['key_ends_on' => '2026-06-01'], ['key_ends_on' => '2062-01-01'], ['key_ends_on' => '1/2/2027']] as $bad) {
            $save($bad)->assertSessionHasErrors('key_ends_on');
        }
        $this->assertSame(self::KEY, $c->fresh()->key_cipher);
        $save(['key_ends_on' => '2026-12-01'])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-01', $c->fresh()->key_ends_on->toDateString());
        $save(['key_ends_on' => ''])->assertSessionHasNoErrors();
        $this->assertNull($c->fresh()->key_ends_on);
    }

    /**
     * تاريخُ انتهاءٍ كُتب لمفتاحٍ لا يقال عن مفتاحٍ حلّ محلّه: يُمحى ويُغلق تنبيهُه ساعةَ التبديل، من كلِّ باب.
     * ونموذجُ التعديل يعيد التاريخَ القديم كما عرضه، فهو ليس تاريخاً كُتب للجديد.
     */
    public function test_مفتاحٌ_بُدّل_لا_يبقى_له_تاريخُ_القديم_ولا_تنبيهُه(): void
    {
        $this->travelTo('2026-06-01 08:00:00');
        $this->settings();
        $this->actingAs($this->owner);
        $c = $this->server();
        $row = DefaultConnection::adopt();
        $form = ['name' => 'أودو', 'url' => 'https://' . self::H, 'db' => 'd', 'username' => 'r@example.test'];
        $doors = [
            'الاتصال' => [$c, fn (array $over) => $this->put(route('integrations.odoo.update', $c->id), $over + $form)],
            'الافتراضي' => [$row, fn (array $over) => $this->post(route('integrations.odoo.defaults'), $over + $form)],
        ];
        $state = fn (OdooConnection $x) => [$x->fresh()->key_ends_on?->toDateString(), DB::table('alert_instances')->where('dedup_key', 'like', 'odoo.key_ends:' . $x->routeId() . ':%')->where('status', '!=', 'resolved')->count()];
        foreach ($doors as $name => [$x, $save]) {
            $ends = function () use ($x) {
                $x->fresh()->forceFill(['key_ends_on' => '2026-06-05'])->save();
                KeyLife::remind();
            };
            $ends();
            $this->assertSame(['2026-06-05', 1], $state($x), $name);
            // حفظٌ بلا مفتاحٍ جديد لا يمسّهما
            $save(['key' => '', 'key_ends_on' => '2026-06-05'])->assertSessionHasNoErrors()->assertSessionHas('ok', fn (string $v) => ! str_contains($v, 'تاريخ'));
            $this->assertSame(['2026-06-05', 1], $state($x), $name);
            // والمفتاحُ الجديدُ مع التاريخ القديم كما عرضه النموذج
            $save(['key' => 'sk-second-key-1', 'key_ends_on' => '2026-06-05'])->assertSessionHasNoErrors()->assertSessionHas('ok', fn (string $v) => str_contains($v, 'مُحي تاريخُ انتهاء المفتاح السابق'));
            $this->assertSame([null, 0], $state($x), $name);
            // وتاريخٌ كُتب معه له: يبقى، ويُغلق ما فُتح للقديم
            $ends();
            $save(['key' => 'sk-third-key-22', 'key_ends_on' => '2027-06-05'])->assertSessionHasNoErrors()->assertSessionHas('ok', fn (string $v) => ! str_contains($v, 'مُحي تاريخ'));
            $this->assertSame(['2027-06-05', 0], $state($x), $name);
            $x->fresh()->forceFill(['key_ends_on' => null])->save();
        }

        // ومن الطرفيّة وشاشة الإعدادات لا حقلَ للتاريخ. ولا يُغلق ما يخصّ اتصالاً آخر
        foreach ([$c, $row] as $x) $x->fresh()->forceFill(['key_ends_on' => '2026-06-05'])->save();
        KeyLife::remind();
        $this->artisan('hub:set', ['key' => 'odoo.db', 'value' => 'd'])->assertSuccessful();
        $this->assertSame([['2026-06-05', 1], ['2026-06-05', 1]], [$state($c), $state($row)]);
        $this->artisan('hub:set', ['key' => 'odoo.key', 'value' => 'sk-fourth-key-3'])->assertSuccessful();
        $this->assertSame([['2026-06-05', 1], [null, 0]], [$state($c), $state($row)]);
    }

    /* ───────────── ما يملكه ───────────── */

    public static function protocols(): array
    {
        return ['JSON-RPC' => [null], 'JSON-2' => [Odoo::JSON2]];
    }

    #[DataProvider('protocols')]
    public function test_مفتاحٌ_يملك_الكتابة_يُحذَّر_منه_في_شاشته_وفي_مركز_الأمن_ولا_يوقف_شيئاً(?string $protocol): void
    {
        $c = $this->server(['protocol' => $protocol]);
        $this->odooRights = [self::H . '|sale.order|write' => true, self::H . '|sale.order|create' => true, self::H . '|res.partner|unlink' => true];
        $this->actingAs($this->owner)->post(route('integrations.odoo.test', $c->id))->assertSessionHas('ok')
            ->assertSessionHas('warn', fn (string $w) => str_contains($w, 'يملك الكتابةَ في أودو'));

        $c->refresh();
        $this->assertSame(KeyRights::MAY_WRITE, $c->rights);
        $this->assertEqualsCanonicalizing(['write', 'create'], $c->rights_found['sale.order']);
        $this->assertSame(['unlink'], $c->rights_found['res.partner']);
        $this->get(route('integrations.odoo'))->assertOk()->assertSee('مفتاحُه يملك الكتابةَ في أودو')->assertSee('تعديل، إنشاء');

        $row = collect(SecurityPosture::checks())->firstWhere('key', 'odoo_key_writes');
        $this->assertSame(['wn', 1], [$row['tone'], $row['n']]);
        $this->assertStringContainsString($c->name, $row['fix']);
        SecurityFindings::reconcile();
        $found = DB::table('security_findings')->where('code', 'odoo_key_writes')->sole();
        $this->assertSame(['open', 'medium'], [$found->status, $found->severity]);
        $this->get(route('security.findings'))->assertOk()->assertSee('مفتاحُ أودو يملك الكتابة');

        // لا يوقف شيئاً: القراءةُ والاستيرادُ كما هما، والنظامُ لا يكتب ولو ملك
        $this->openOdoo($c);
        $this->odooOrder(self::H, 1, '2026-03-01 10:00:00', '10');
        $this->assertSame('done', MirrorSync::run($c->fresh(), 20)['status']);
        foreach ($this->odooCalls as $call) $this->assertContains($call['method'], MethodAllowlist::READ_ONLY, $call['method']);
        $this->assertSame([], array_intersect(array_column($this->odooCalls, 'method'), ['write', 'create', 'unlink']));

        // وضُيّق المفتاح: يُغلق ما فُتح
        $this->odooRights = [];
        $this->post(route('integrations.odoo.test', $c->id))->assertSessionHas('ok')->assertSessionMissing('warn');
        $this->assertSame(KeyRights::READ_ONLY, $c->fresh()->rights);
        $this->assertSame('ok', collect(SecurityPosture::checks())->firstWhere('key', 'odoo_key_writes')['tone']);
        SecurityFindings::reconcile();
        $this->assertSame('resolved', DB::table('security_findings')->where('code', 'odoo_key_writes')->value('status'));
    }

    /** «لم يُجب» ليس «للقراءة وحدَها»: لا يُقال ذلك إلا بعد جوابٍ عن كلِّ نموذج */
    #[DataProvider('protocols')]
    public function test_ما_لم_يُجب_عنه_أودو_لا_يُقال_إنه_للقراءة(?string $protocol): void
    {
        $c = $this->server(['protocol' => $protocol]);
        $this->odooRights = [self::H . '|account.move|unlink' => null];
        $this->assertSame(KeyRights::UNANSWERED, KeyRights::ask($c));
        $this->assertStringContainsString('لم يُجب', KeyRights::says($c)['text']);
        $this->assertNull(collect(SecurityPosture::checks())->firstWhere('key', 'odoo_key_writes'), 'مركزُ الأمن قال «سليم» لما لم يُجب عنه');

        // وجوابٌ واحدٌ بالملك يكفي، ولو سكت عن غيره
        $this->odooRights[self::H . '|sale.order|write'] = true;
        $this->assertSame(KeyRights::MAY_WRITE, KeyRights::ask($c));
        // وما عُرف لا يمحوه سؤالٌ انقطع
        $this->odooRights = [];
        $this->odooNoMethod[self::H] = ['has_access', 'check_access_rights'];
        $this->assertSame(KeyRights::UNANSWERED, KeyRights::ask($c));
        $this->assertSame(KeyRights::MAY_WRITE, $c->fresh()->rights);
        unset($this->odooNoMethod[self::H]);
        $this->assertSame(KeyRights::READ_ONLY, KeyRights::ask($c));
        $this->assertSame(KeyRights::READ_ONLY, $c->fresh()->rights);
    }

    /** إصدارٌ لا يعرف السؤالَ الجديد يُسأل بالقديم، ونموذجٌ غيرُ مثبّتٍ لا شيءَ يُكتب فيه */
    #[DataProvider('protocols')]
    public function test_يُسأل_كل_إصدار_بما_يعرفه(?string $protocol): void
    {
        $c = $this->server(['protocol' => $protocol]);
        $this->odooNoMethod[self::H] = ['has_access'];
        unset($this->odoo[self::H]['stock.quant'], $this->odoo[self::H]['purchase.order'], $this->odoo[self::H]['purchase.order.line']);
        $this->odooRights = [self::H . '|sale.order|write' => true];
        $this->assertSame(KeyRights::MAY_WRITE, KeyRights::ask($c));
        $this->assertSame(['sale.order' => ['write']], $c->fresh()->rights_found);
        $this->odooRights = [];
        $this->assertSame(KeyRights::READ_ONLY, KeyRights::ask($c));
        // عُرف السؤالُ من أوّل نموذج: لا يُعاد طرقُ ما لا يعرفه عن كلِّ نموذج
        $this->odooCalls = [];
        KeyRights::ask($c);
        $asked = array_count_values(array_column($this->odooCalls, 'method'));
        $this->assertSame(1, $asked['has_access']);
        $this->assertGreaterThan(count(ReadModels::SPECS), $asked['check_access_rights']);
    }

    /** مفتاحٌ رُفض أو خادمٌ سقط: يقف السؤالُ من أوّل عطل، ولا يُعدّ جواباً */
    public function test_اتصالٌ_ساقط_لا_يُسأل_عن_كل_نموذج(): void
    {
        $c = $this->server();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response('', 503)]);
        $this->assertSame(KeyRights::UNANSWERED, KeyRights::ask($c));
        Http::assertSentCount(1);
    }

    /** المهمّةُ اليوميّة تسأل عن كلِّ اتصالٍ يعمل، ومنها اتصالُ الإعدادات الذي لم يفتح أحدٌ شاشتَه */
    public function test_المهمة_اليومية_تسأل_عن_الجميع_ومنهم_الافتراضي(): void
    {
        $this->settings();
        $c = $this->server();
        $off = $this->server(['active' => false]);
        $this->odooRights = [self::H . '|sale.order|write' => true];
        $this->artisan('hub:odoo-check')->expectsOutputToContain('يملك الكتابةَ في أودو')->assertSuccessful();
        $own = OdooConnection::adopted();
        $this->assertNotNull($own);
        $this->assertSame([KeyRights::MAY_WRITE, KeyRights::MAY_WRITE, null], [$c->fresh()->rights, $own->rights, $off->fresh()->rights]);
        $row = collect(SecurityPosture::checks())->firstWhere('key', 'odoo_key_writes');
        $this->assertSame(2, $row['n']);
        $this->actingAs($this->owner);
        $this->assertStringContainsString(DefaultConnection::NAME, collect(SecurityPosture::checks())->firstWhere('key', 'odoo_key_writes')['fix']);
        // وسُئلت اليوم فلا تُسأل ثانيةً في اليوم نفسه
        $this->odooCalls = [];
        $this->artisan('hub:odoo-check')->assertSuccessful();
        $this->assertSame([], array_intersect(array_column($this->odooCalls, 'method'), ['has_access', 'check_access_rights']));
    }

    /** أسماءُ الاتصالات في نتيجة الأمن للمالك وحدَه، كشاشتها */
    public function test_نتيجةُ_الأمن_لا_تسمّي_الاتصالات_لغير_المالك(): void
    {
        $this->server(['rights' => KeyRights::MAY_WRITE, 'url' => 'http://' . self::H])->forceFill(['name' => 'أودو السرّي'])->save();
        foreach (['odoo_key_writes', 'odoo_http'] as $key) {
            $this->actingAs($this->owner);
            $this->assertStringContainsString('أودو السرّي', collect(SecurityPosture::checks())->firstWhere('key', $key)['fix']);
            $this->actingAs($this->employee);
            $row = collect(SecurityPosture::checks())->firstWhere('key', $key);
            $this->assertStringNotContainsString('أودو السرّي', json_encode($row, JSON_UNESCAPED_UNICODE));
            $this->assertSame(1, $row['n']);
        }
        // وما يكتبه المجدولُ في السجلّ (بلا قارئ) عددٌ كذلك
        auth()->logout();
        SecurityFindings::reconcile();
        $this->assertStringNotContainsString('أودو السرّي', json_encode(DB::table('security_findings')->get(), JSON_UNESCAPED_UNICODE));
    }
}
