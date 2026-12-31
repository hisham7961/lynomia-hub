<?php

namespace Tests\Feature\Strategy;

use App\Models\AuditEntry;
use App\Models\Brand;
use App\Models\Domain;
use App\Models\Issue;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\Strategy\PresenceCheck;
use App\Models\Task;
use App\Models\User;
use App\Models\Website;
use App\Support\Collaboration\NotificationLink;
use App\Support\Insights\Strategy\Presence\ChannelBook;
use App\Support\Insights\Strategy\Presence\PresenceBook;
use App\Support\Insights\Strategy\Presence\PresenceWatch;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Ops\AlertFindings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** صفحةُ الحضور الرقمي: ما تقوله، ومن يراها، وما يُصلَح منها */
class PresenceScreensTest extends TestCase
{
    use PresenceFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPresence();
    }

    private function send(array $in, ?User $u = null)
    {
        return $this->actingAs($u ?? $this->keeper)->post(route('presence.act'), $in);
    }

    private function text(User $u, array $q = []): string
    {
        return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(static::withoutOpaqueIds((string) $this->actingAs($u)->get(route('presence.index', $q))->assertOk()->getContent()))));
    }

    /** سجلٌّ كُتب قبل قاعدة «موقعٌ واحدٌ لكل نطاق» */
    private function twin(string $name, string $url, ?string $company): string
    {
        $id = (string) Str::uuid();
        DB::table('websites')->insert(['id' => $id, 'name' => $name, 'url' => $url, 'site_host' => 'shop.example.test', 'company_id' => $company, 'version' => 1, 'created_at' => '2025-01-05 10:00:00', 'updated_at' => '2025-01-05 10:00:00']);

        return $id;
    }

    /** @return list<string> */
    private function needs(?User $u = null): array
    {
        return array_column(PresenceBook::needs(PresenceBook::of($u ?? $this->keeper, (string) $this->co->id)), 'said');
    }

    public function test_الصفحةُ_تقول_ما_يحتاج_نظراً_أولاً(): void
    {
        $down = $this->site('موقع الحجز', 'https://booking.example.test/');
        $off = $this->site('بوابة الموزعين', 'https://partners.example.test/', ['monitor_on' => false]);
        $this->site('موقعٌ قيد البناء', 'https://next.example.test/', ['status' => 'قيد التطوير', 'monitor_on' => false]);
        $this->cert($this->site, '2026-07-02', '2026-07-09');
        Domain::create(['name' => 'example.test', 'company_id' => $this->co->id, 'expiry' => '2026-07-20']);
        Brand::create(['name' => 'مذاق', 'company_id' => $this->co->id, 'website' => 'https://www.shop.example.test', 'tm_status' => 'مسجّلة', 'tm_expiry' => '2026-06-30', 'status' => 'نشطة']);
        $loose = Brand::create(['name' => 'مذاق إكسبرس', 'company_id' => $this->co->id, 'website' => 'express.example.test', 'status' => 'نشطة']);
        $this->read($this->site, '2026-07-02 09:55', true);
        $this->goes($down, '2026-07-02 10:00', false, ['code' => 502]);
        $this->assertSame(['«موقع الحجز» لا يُجيب', 'شهادةُ «متجر الشركة» تنتهي قريباً', 'نطاقُ example.test ينتهي قريباً', '«بوابة الموزعين» لا نراقبه', 'تسجيلُ علامة «مذاق» انتهى', 'موقعُ علامة «مذاق إكسبرس» بلا سجلّ'], $this->needs());
        $text = $this->text($this->keeper);
        foreach (['1 من 2 تُجيب', 'ولا نعرف حالَ موقع واحد', 'لا يُجيب منذ اليوم 09:50: يردّ بخطأٍ في الخادم (502).', 'تنتهي في 2026-07-09، بعد 7 أيّام. قرأناها من الموقع في 2026-07-02.', 'لم تُكتب في السجل', 'ينتهي في 2026-07-20، كما كُتب في سجله.', 'التسجيل: مسجّلة، وانتهى في 2026-06-30.', 'التسجيل: حالُه غيرُ مكتوب.', 'express.example.test بلا سجلّ', 'أضف سجلَّه', 'لا نراقبه، فلا نعرف إن كان يُجيب.'] as $said) $this->assertStringContainsString($said, $text, $said);
        $this->assertStringContainsString(e(route('m.create', ['websites', 'name' => $loose->name, 'url' => 'https://express.example.test'])), (string) $this->get(route('presence.index'))->getContent());
        $this->assertStringContainsString('href="#s-' . $down->id . '"', (string) $this->get(route('presence.index'))->getContent());
        $this->assertSame('unwatched', $this->shown($off)['state']);
        // وما لا شيء فيه يقولها
        $quiet = $this->company('شركة هادئة');
        $this->feature(SectionAccess::PRESENCE, $quiet);
        $this->goes($this->site('هادئ', 'https://calm.example.test/', ['company_id' => $quiet->id]), '2026-07-02 10:30', true);
        $calm = $this->text($this->owner, ['company' => $quiet->id]);
        foreach (['1 من 1 تُجيب كلُّها', 'آخرُ فحصٍ اليوم 10:30. لا شيء مما نقيسه يحتاج نظراً الآن.'] as $said) $this->assertStringContainsString($said, $calm);
    }

    public function test_ما_يُصلَح_بضغطة(): void
    {
        $this->app->instance('hub.dns', fn (string $h) => str_contains($h, 'intra') ? ['10.0.0.9'] : ['93.184.216.34']);
        $off = $this->site('بوابة الموزعين', 'https://partners.example.test/', ['monitor_on' => false]);
        $this->actingAs($this->keeper)->get(route('presence.index'))->assertSee('راقبه');
        $this->send(['do' => 'watch', 'company' => $this->co->id, 'site' => $off->id])->assertSessionHasNoErrors()->assertRedirect(route('presence.index', ['company' => $this->co->id], false) . '#s-' . $off->id);
        $this->assertTrue((bool) $off->refresh()->monitor_on);
        $version = $off->version;
        $this->send(['do' => 'watch', 'site' => $off->id])->assertSessionHasNoErrors();
        $this->assertSame($version, $off->refresh()->version, 'ضغطةٌ ثانيةٌ لا تكتب');
        // عنوانٌ داخليّ لا يُراقَب
        $in = $this->site('داخليّ', 'https://intra.example.test/', ['monitor_on' => false]);
        $this->assertStringContainsString('لا يُفحص هذا العنوان', (string) $this->send(['do' => 'watch', 'site' => $in->id])->assertSessionHasErrors('site')->getSession()->get('errors')->first('site'));
        $this->assertFalse((bool) $in->refresh()->monitor_on);

        // نهايةُ الشهادة: يُكتب ما رآه من ضغط لا ما تغيّر بعده
        $this->cert($this->site, '2026-07-02', '2026-07-09');
        $this->actingAs($this->keeper)->get(route('presence.index'))->assertSee('اكتب 2026-07-09 في السجل');
        $this->cert($this->site, '2026-07-02', '2026-09-30');
        $this->send(['do' => 'cert', 'site' => $this->site->id, 'seen' => '2026-07-09'])->assertSessionHasErrors('site');
        $this->assertNull($this->site->refresh()->ssl_expiry);
        $this->send(['do' => 'cert', 'site' => $this->site->id, 'seen' => '2026-09-30'])->assertSessionHasNoErrors();
        $this->assertSame('2026-09-30', substr((string) $this->site->refresh()->ssl_expiry, 0, 10));
        $this->assertStringContainsString('ssl_expiry', json_encode(AuditEntry::query()->where('record_id', $this->site->id)->orderByDesc('id')->firstOrFail()->after));
        $this->get(route('presence.index'))->assertDontSee('في السجل</button>', false);

        // المهمة: واحدةٌ مهما ضُغط
        $this->goes($this->site, '2026-07-02 10:00', false);
        $this->actingAs($this->keeper)->get(route('presence.index'))->assertSee('افتح مهمة');
        foreach ([1, 2] as $_) $this->send(['do' => 'task', 'site' => $this->site->id])->assertSessionHasNoErrors();
        $t = Task::sole();
        $this->assertSame(['presence', (string) $this->co->id, 'عالية'], [$t->meta['origin']['kind'], (string) $t->company_id, $t->priority]);
        $this->assertStringContainsString('لا يُجيب منذ', (string) $t->desc . $t->description . json_encode($t->getAttributes(), JSON_UNESCAPED_UNICODE));

        // «افحصه الآن» بابُه القائم
        Http::fake(['*' => Http::response('', 200)]);
        $this->travelTo('2026-07-02 10:10');
        $this->post(route('monitor.check', ['websites', $this->site->id]))->assertSessionHas('ok');
        $this->assertSame('up', $this->shown($this->site)['state']);
    }

    public function test_موقعٌ_بلا_شركةٍ_يُنسب_مرةً_واحدة(): void
    {
        $w = Website::create(['name' => 'قديمٌ بلا شركة', 'url' => 'https://old.example.test/', 'status' => 'يعمل']);
        $this->assertSame([], array_filter(PresenceBook::sites($this->owner, (string) $this->co->id), fn ($s) => $s['id'] === $w->id));
        $this->assertStringContainsString('قديمٌ بلا شركة', $this->text($this->owner));
        // من لا يرى سجلاً بلا شركةٍ لا ينسبه
        $this->assertStringNotContainsString('قديمٌ بلا شركة', $this->text($this->keeper));
        $this->send(['do' => 'own', 'site' => $w->id])->assertNotFound();
        $this->send(['do' => 'own', 'company' => $this->co->id, 'site' => $w->id], $this->owner)->assertSessionHasNoErrors();
        $this->assertSame((string) $this->co->id, (string) $w->refresh()->company_id);
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::PRESENCE, $other);
        $this->send(['do' => 'own', 'company' => $other->id, 'site' => $w->id], $this->owner)->assertSessionHasErrors('site');
        $this->assertSame((string) $this->co->id, (string) $w->refresh()->company_id);
    }

    public function test_شركةٌ_أخرى_ودورٌ_بلا_الوحدة_وقدرةٌ_مطفأة(): void
    {
        $this->goes($this->site, '2026-07-02 10:00', false);
        $this->cert($this->site, '2026-07-02', '2026-07-09');
        SocialAccount::create(['platform' => 'Instagram', 'handle' => '@secret.shop', 'company_id' => $this->co->id, 'followers' => 4567]);
        Brand::create(['name' => 'علامةُ السر', 'company_id' => $this->co->id]);
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::PRESENCE, $other);
        $far = $this->reader([$other->id], self::presenceMatrix());
        $acts = [['do' => 'watch'], ['do' => 'cert', 'seen' => '2026-07-09'], ['do' => 'task'], ['do' => 'own']];
        foreach (['متجر الشركة', '@secret.shop', 'علامةُ السر'] as $mine) {
            $this->assertStringContainsString($mine, $this->text($this->keeper));
            $this->assertStringNotContainsString($mine, $this->text($far));
        }
        $this->get(route('presence.index', ['company' => $this->co->id]))->assertNotFound();
        // والمحرّكُ يردّ وحدَه بلا شاشة: منه يقرأ الجوالُ والمساعد
        $limited = $this->reader([$this->co->id], self::presenceMatrix(), ['scope' => 'proj']);
        $this->assertSame([[], [], 1], [PresenceBook::sites($far, (string) $this->co->id), PresenceBook::sites($limited, (string) $this->co->id), count(PresenceBook::sites($this->keeper, (string) $this->co->id))]);
        foreach ($acts as $in) foreach ([$this->co->id, $other->id, null] as $c) $this->send($in + ['company' => $c, 'site' => $this->site->id], $far)->assertNotFound();
        $this->assertSame([0, 1], [AlertFindings::visible(DB::table('alert_instances'), $far)->where('dedup_key', 'like', 'presence:%')->count(), AlertFindings::visible(DB::table('alert_instances'), $this->keeper)->where('dedup_key', 'like', 'presence:%')->count()]);

        $blind = $this->reader([$this->co->id], ['social' => ['v' => 1], 'brands' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1]]);
        $this->actingAs($blind)->get(route('presence.index'))->assertForbidden();
        foreach ($acts as $in) $this->send($in + ['site' => $this->site->id], $blind)->assertForbidden();
        // محدودٌ بمشاريعه: ما في الصفحة على مستوى الشركة
        $this->actingAs($this->reader([$this->co->id], self::presenceMatrix(), ['scope' => 'proj']))->get(route('presence.index'))->assertForbidden();
        // يقرأ ولا يعدّل: يرى ولا يكتب
        $eyes = $this->reader([$this->co->id], ['websites' => ['v' => 1]]);
        $text = $this->text($eyes);
        $this->assertStringContainsString('لا يُجيب منذ', $text);
        foreach (['@secret.shop', 'علامةُ السر', 'افحصه الآن', 'افتح مهمة', 'في السجل', 'راقبه'] as $no) $this->assertStringNotContainsString($no === 'في السجل' ? 'اكتب 2026' : $no, $text, $no);
        foreach ([$acts[0], $acts[1], $acts[3]] as $in) $this->send($in + ['site' => $this->site->id], $eyes)->assertForbidden();
        $this->send($acts[2] + ['site' => $this->site->id], $eyes)->assertForbidden();

        $this->feature(SectionAccess::PRESENCE, null, false);
        $this->assertStringNotContainsString('متجر الشركة', $this->text($this->keeper));
        $this->assertSame([], PresenceBook::sites($this->keeper, (string) $this->co->id));
        foreach ($acts as $in) $this->send($in + ['site' => $this->site->id])->assertNotFound();
        $this->assertSame([null, 0], [$this->site->refresh()->ssl_expiry, Task::count()]);
        $this->assertSame(0, AlertFindings::visible(DB::table('alert_instances'), $this->keeper)->where('dedup_key', 'like', 'presence:%')->count());
    }

    public function test_موقعُ_شركةٍ_لم_تُفعَّل_لها_لا_يُكتب_من_باب_شركةٍ_أخرى(): void
    {
        $other = $this->company('شركة باء');
        $theirs = Website::create(['name' => 'موقعُ باء', 'url' => 'https://b.example.test', 'company_id' => $other->id, 'status' => 'يعمل']);
        $both = $this->reader([$this->co->id, $other->id], self::presenceMatrix());
        foreach ([['do' => 'watch'], ['do' => 'cert', 'seen' => '2026-07-09'], ['do' => 'task']] as $in) $this->send($in + ['company' => $this->co->id, 'site' => $theirs->id], $both)->assertNotFound();
        $this->assertSame([false, null, 0], [(bool) $theirs->refresh()->monitor_on, $theirs->ssl_expiry, Task::count()]);
    }

    public function test_إشعارٌ_يسمّي_الموقعَ_لمن_يرى_اسمَه(): void
    {
        $n = ['link' => PresenceWatch::link((string) $this->co->id, $this->site->id)];
        $nameless = $this->reader([$this->co->id], self::presenceMatrix(), ['field_rules' => ['websites' => ['name' => 'hide']]]);
        $far = $this->reader([$this->company('شركة باء')->id], self::presenceMatrix());
        $this->assertSame([false, true, true], array_map(fn (User $u) => NotificationLink::withheld($u, $n), [$this->keeper, $nameless, $far]));
    }

    public function test_المحجوبُ_لا_يُعرض_ولا_يُستنتج(): void
    {
        $this->site->update(['ssl_expiry' => '2026-07-10', 'last_audit' => '2026-06-15', 'status' => 'صيانة']);
        $this->cert($this->site, '2026-07-02', '2026-07-09');
        $this->goes($this->site, '2026-07-02 10:00', false);
        Domain::create(['name' => 'example.test', 'company_id' => $this->co->id, 'expiry' => '2026-07-20']);
        $a = SocialAccount::create(['platform' => 'Instagram', 'handle' => '@taste', 'url' => 'https://ig.example.test/taste', 'company_id' => $this->co->id, 'followers' => 4567, 'status' => 'موقوف']);
        SocialPost::create(['title' => 'منشور', 'company_id' => $this->co->id, 'social_id' => $a->id, 'status' => 'منشور', 'pub_at' => '2026-05-01 10:00']);
        Brand::create(['name' => 'علامةُ السر', 'company_id' => $this->co->id, 'website' => 'https://hidden.example.test', 'tm_status' => 'مرفوضة', 'tm_expiry' => '2026-06-30', 'status' => 'متوقفة']);
        $rules = ['websites' => ['name', 'url', 'status', 'sslExpiry', 'lastAudit', 'monitorOn', 'domainId'], 'social' => ['platform', 'handle', 'url', 'status', 'followers'], 'brands' => ['name', 'website', 'tmStatus', 'tmExpiry', 'status'], 'domains' => ['name', 'expiry'], 'posts' => ['pubAt']];
        $masked = $this->reader([$this->co->id], self::presenceMatrix(), ['field_rules' => array_map(fn ($f) => array_fill_keys($f, 'hide'), $rules)]);
        $all = PresenceBook::of($masked, (string) $this->co->id);
        $said = json_encode([$all, PresenceBook::needs($all)], JSON_UNESCAPED_UNICODE) . $this->text($masked);
        foreach (['متجر الشركة', 'shop.example.test', 'صيانة', '2026-07-10', '2026-06-15', '2026-07-20', 'Instagram', '@taste', '4567', '4,567', 'موقوف', 'علامةُ السر', 'hidden.example.test', 'مرفوضة', '2026-06-30', 'متوقفة', '2026-05-01', 'لا يُجيب منذ'] as $secret) $this->assertStringNotContainsString($secret, $said, $secret);
        [$s, $b, $c] = [$all['sites'][0], $all['brands'][0], $all['accounts'][0]];
        $this->assertSame(['hidden', [], true, null, null, null], [$s['state'], $s['issues'], $s['works'], $s['percent'], $s['domain'], $s['cert']]);
        $this->assertSame([null, false, false, null], [$b['tm'], $b['tm_near'], $b['loose'], $b['host']]);
        $this->assertSame([true, false, null, null, null], [$c['active'], $c['quiet'], $c['said'], $c['post_said'], $c['followers']]);
        $this->assertSame([], PresenceBook::twice($masked, (string) $this->co->id));
        // ومن حُجب عنه الحقلُ أو أُعطيه للقراءة لا يكتبه من هنا
        foreach (['hide', 'ro'] as $mode) {
            $u = $this->reader([$this->co->id], self::presenceMatrix(), ['field_rules' => ['websites' => ['sslExpiry' => $mode, 'monitorOn' => $mode]]]);
            $this->send(['do' => 'cert', 'site' => $this->site->id, 'seen' => '2026-07-09'], $u)->assertForbidden();
            $this->send(['do' => 'watch', 'site' => $this->site->id], $u)->assertForbidden();
            $this->assertStringNotContainsString('اكتب 2026-07-09', $this->text($u));
            if ($mode === 'hide') foreach (['2026-07-10', 'في السجل:', 'لم تُكتب في السجل'] as $no) $this->assertStringNotContainsString($no, $this->text($u));
        }
        $this->assertSame('2026-07-10', substr((string) $this->site->refresh()->ssl_expiry, 0, 10));
    }

    public function test_النطاقُ_الذي_له_سجلّان(): void
    {
        $other = $this->company('شركة باء');
        $old = $this->twin('نسخةٌ قديمة', 'http://www.shop.example.test/old', (string) $this->co->id);
        $far = $this->twin('سجلُّ باء', 'https://shop.example.test/b', (string) $other->id);
        Issue::create(['title' => 'صورةٌ مكسورة', 'site_id' => $old, 'company_id' => $this->co->id]);
        $rows = PresenceBook::twice($this->keeper, (string) $this->co->id);
        $this->assertSame([['shop.example.test', ['نسخةٌ قديمة', 'متجر الشركة']]], array_map(fn ($t) => [$t['host'], array_column($t['rows'], 'name')], $rows));
        $text = $this->text($this->keeper);
        $this->assertStringContainsString('shop.example.test له أكثرُ من سجلّ', $text);
        $this->assertStringNotContainsString('سجلُّ باء', $text);
        // من يقرأ الشركتين والمشكلات يرى الثلاثة وما يشير إليها
        $wide = $this->reader([$this->co->id, $other->id], self::presenceMatrix() + ['issues' => ['v' => 1]]);
        $said = implode(' ', array_column(PresenceBook::twice($wide, (string) $this->co->id)[0]['rows'], 'said'));
        $this->assertStringContainsString('لشركةٍ أخرى', $said);
        $this->assertMatchesRegularExpression('/يشير إليه: [^.]+ 1\./u', $said);
        $this->assertStringNotContainsString('يشير إليه:', implode(' ', array_column($rows[0]['rows'], 'said')), 'عددٌ من وحدةٍ لا يقرؤها لا يُقال');
        // الدمجُ بيد إنسان: حُذف الأقدمُ من صفحته فلا يبقى مكرَّر
        $this->actingAs($this->keeper)->delete(route('m.destroy', ['websites', $old]))->assertSessionHasNoErrors();
        $this->assertSame([], PresenceBook::twice($this->keeper, (string) $this->co->id));
        $this->assertSame($far, PresenceBook::twice($wide, (string) $this->co->id)[0]['rows'][0]['id']);
    }

    public function test_الحسابات_بأيامها(): void
    {
        $mk = fn (string $h, ?int $n, array $x = []) => SocialAccount::create($x + ['platform' => 'X', 'handle' => $h, 'company_id' => $this->co->id, 'followers' => $n, 'status' => 'نشط']);
        $put = fn (SocialAccount $a, string $on, int $n, string $by) => hub_metric_put('social', $a->id, 'followers', $n, $on, $by);
        $measured = $mk('@a', 1200);
        foreach (['2026-05-20' => 900, '2026-06-01' => 1000, '2026-07-01' => 1200] as $on => $n) $put($measured, $on, $n, 'n8n');
        // كُتب باليد في 10 يونيو، ونسخته اللقطةُ كلَّ يوم: يومُه يومُ تغيّر
        $typed = $mk('@b', 500);
        foreach (['2026-05-05' => 400, '2026-06-09' => 400, '2026-06-10' => 500, '2026-06-30' => 500, '2026-07-02' => 500] as $on => $n) $put($typed, $on, $n, 'sync');
        $still = $mk('@c', 300);
        foreach (['2026-06-20', '2026-07-01'] as $on) $put($still, $on, 300, 'sync');
        $mk('@d', 70);
        $mk('@e', null);
        foreach ([['2026-05-10 10:00', 'منشور'], ['2026-06-25 10:00', 'منشور'], ['2026-07-01 10:00', 'مجدول'], ['2026-08-01 10:00', 'منشور']] as [$at, $st]) SocialPost::create(['title' => 'م', 'company_id' => $this->co->id, 'social_id' => $measured->id, 'status' => $st, 'pub_at' => $at]);
        SocialPost::create(['title' => 'م', 'company_id' => $this->co->id, 'social_id' => $typed->id, 'status' => 'منشور', 'pub_at' => '2026-05-10 10:00']);
        SocialPost::create(['title' => 'م', 'company_id' => $this->co->id, 'social_id' => $still->id, 'status' => 'منشور', 'pub_at' => '2026-05-10 10:00']);
        $still->update(['status' => 'موقوف']);
        $a = collect(ChannelBook::accounts($this->keeper, (string) $this->co->id))->keyBy('name');
        $this->assertSame([
            'X @a' => 'المتابعون 1,200 في 2026-07-01، وكانوا 1,000 في 2026-06-01.',
            'X @b' => 'المتابعون 500 في 2026-06-10، وكانوا 400 في 2026-05-05.',
            'X @c' => 'المتابعون 300، ولم يتغيّر الرقمُ منذ 2026-06-20.',
            'X @d' => 'المتابعون 70، ولا نعرف متى كُتب.',
            'X @e' => 'لا رقمَ لمتابعيه.',
        ], $a->map(fn ($x) => $x['said'])->sortKeys()->all());
        $this->assertSame(['آخرُ منشورٍ في 2026-06-25، ومنشور واحد في ثلاثين يوماً.', 'آخرُ منشورٍ في 2026-05-10.', 'لا منشورَ مسجلاً له فيما تقرؤه.'], [$a['X @a']['post_said'], $a['X @b']['post_said'], $a['X @d']['post_said']]);
        // ساكنٌ ما سُجِّل له ثم انقطع، لا ما لم يُسجَّل له شيءٌ ولا الموقوف
        $this->assertSame(['X @b'], $a->filter(fn ($x) => $x['quiet'])->keys()->all());
    }

    /** القائمةُ مرتّبةٌ بالاسم: سقفُها يُخفي ما لا يُجيب خلف ما يُجيب، ويُنقص عددَ ما نراقبه */
    public function test_كثرةُ_المواقع_لا_تُخفي_ما_لا_يُجيب(): void
    {
        $row = fn (string $name, int $n, ?string $co) => ['id' => (string) Str::uuid(), 'name' => sprintf('%s %03d', $name, $n), 'url' => "https://{$n}.many.example.test/", 'site_host' => ($co === null ? 'x' : 'm') . "{$n}.many.example.test", 'company_id' => $co, 'version' => 1, 'created_at' => '2026-01-05 10:00:00', 'updated_at' => '2026-01-05 10:00:00'];
        foreach (array_chunk([...array_map(fn ($n) => $row('أ', $n, (string) $this->co->id), range(1, 230)), ...array_map(fn ($n) => $row('بلا', $n, null), range(1, 55))], 50) as $some) DB::table('websites')->insert($some);
        $down = $this->site('ي آخرُها اسماً', 'https://last.example.test/');
        $this->goes($down, '2026-07-02 10:00', false);
        $sites = PresenceBook::sites($this->keeper, (string) $this->co->id);
        $this->assertSame([232, (string) $down->id, '«ي آخرُها اسماً» لا يُجيب'], [count($sites), $sites[0]['id'], $this->needs()[0]]);
        $this->assertSame([1, 0, 231], array_values(array_intersect_key(PresenceBook::stand($sites), ['of' => 1, 'up' => 1, 'unknown' => 1])));
        // وما لا شركةَ له يُعرض بعضُه ويُقال كم بقي
        $none = PresenceBook::ownerless($this->owner);
        $this->assertSame([50, 5], [count($none['rows']), $none['more']]);
        $this->assertStringContainsString('وبقي 5 مواقع غير معروض. انسب ما ظهر ليظهر ما بعده.', $this->text($this->owner));
        $this->assertSame(['rows' => [], 'more' => 0], PresenceBook::ownerless($this->keeper));
    }

    public function test_موقعُ_العلامة_في_شركةٍ_أخرى_ليس_بلا_سجلّ(): void
    {
        $other = $this->company('شركة باء');
        $this->site('موقعُ باء', 'https://b.example.test/', ['company_id' => $other->id]);
        foreach (['ب' => 'http://www.b.example.test', 'ص' => 'https://www.instagram.com/taste', 'م' => 'https://shop.example.test'] as $n => $url) Brand::create(['name' => $n, 'company_id' => $this->co->id, 'website' => $url, 'status' => 'نشطة']);
        $b = collect(PresenceBook::of($this->keeper, (string) $this->co->id)['brands'])->keyBy('name');
        $this->assertSame([false, null], [$b['ب']['loose'], $b['ب']['site_id']]);
        $this->assertSame([false, 'instagram.com/taste'], [$b['ص']['loose'], $b['ص']['host']]);
        $this->assertSame([false, $this->site->id], [$b['م']['loose'], $b['م']['site_id']]);
    }

    public function test_مدخلٌ_معطوب_وحالاتٌ_فارغة(): void
    {
        foreach ([['do' => 'nothing', 'site' => $this->site->id], ['do' => ['x'], 'site' => $this->site->id]] as $bad) $this->send($bad)->assertStatus(422);
        foreach ([['site' => ''], ['site' => 'x'], ['site' => ['y']]] as $bad) $this->send($bad + ['do' => 'watch'])->assertSessionHasErrors('site');
        foreach (['', '2026-13-01', 'غداً', ['x']] as $seen) $this->send(['do' => 'cert', 'site' => $this->site->id, 'seen' => $seen])->assertSessionHasErrors('seen');
        $this->send(['do' => 'watch', 'site' => (string) Str::uuid()])->assertNotFound();
        $this->get(route('presence.index', ['company' => ['x']]))->assertOk();
        $xss = $this->site('<script>alert(1)</script>', 'javascript:alert(1)//x.example.test', ['monitor_on' => false]);
        $html = (string) $this->get(route('presence.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('href="javascript:', $html);
        $this->assertNull($this->shown($xss)['url']);
        // رابطٌ بلا مخطط: يُفتح مكمَّلاً ويُقال لماذا لا يُفحص
        $bare = $this->shown($this->site('بلا مخطط', 'bare.example.test/x'));
        $this->assertSame(['https://bare.example.test/x', 'رابطُه لا يبدأ بـhttps://، فلا يُفحص. أكمله في سجلِّه.'], [$bare['url'], $bare['said']]);

        $empty = $this->company('شركة فارغة');
        $this->feature(SectionAccess::PRESENCE, $empty);
        $this->actingAs($this->owner)->get(route('presence.index', ['company' => $empty->id]))->assertOk()->assertSee('لا موقعَ مسجلاً لهذه الشركة ولا حساب')->assertSee('أضف موقعاً');
        $this->feature(SectionAccess::PRESENCE, $empty, false);
        $this->feature(SectionAccess::PRESENCE, null, false);
        $this->actingAs($this->keeper)->get(route('presence.index'))->assertOk()->assertSee('لم يُفعَّل الحضورُ الرقمي');
        $this->actingAs($this->owner)->get(route('presence.index'))->assertOk()->assertSee('مركز القدرات');
    }

    public function test_عددُ_الاستعلامات_لا_يكبر_مع_السجلات(): void
    {
        $count = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            PresenceBook::of($this->keeper, (string) $this->co->id);

            return count(DB::getQueryLog());
        };
        SocialAccount::create(['platform' => 'X', 'handle' => '@0', 'company_id' => $this->co->id]);
        Brand::create(['name' => 'ع0', 'company_id' => $this->co->id, 'website' => 'https://z0.example.test']);
        $count();   // ما يُحفظ في الذاكرة أولَ مرة
        $few = $count();
        for ($i = 1; $i < 9; $i++) {
            $this->goes($this->site("م{$i}", "https://m{$i}.example.test/"), '2026-07-02 10:00', $i % 2 === 0);
            SocialAccount::create(['platform' => 'X', 'handle' => "@{$i}", 'company_id' => $this->co->id]);
            Brand::create(['name' => "ع{$i}", 'company_id' => $this->co->id, 'website' => "https://z{$i}.example.test"]);
        }
        $this->assertSame($few, $count());
        $this->assertSame(4, PresenceCheck::count());
    }
}
