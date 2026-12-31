<?php

namespace Tests\Feature\Strategy;

use App\Models\Brand;
use App\Models\Domain;
use App\Models\SocialAccount;
use App\Support\Insights\Strategy\SectionAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** الحضورُ الرقمي من الهاتف: ما في الشاشة نفسِها، وما لا يقرؤه الحسابُ يُقال إنه لا يُقرأ */
class PresenceMobileTest extends TestCase
{
    use DeclaredShape, PresenceFixture;

    private const B = '/api/mobile/v1/ops/strategy/presence';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPresence();
    }

    public function test_ما_يحتاج_نظراً_ثم_المواقعُ_بحالها(): void
    {
        $down = $this->site('موقع الحجز', 'https://booking.example.test/');
        $this->cert($this->site, '2026-07-02', '2026-07-09');
        $domain = Domain::create(['name' => 'example.test', 'company_id' => $this->co->id, 'expiry' => '2026-07-20']);
        Brand::create(['name' => 'مذاق', 'company_id' => $this->co->id, 'website' => 'https://www.shop.example.test', 'tm_status' => 'مسجّلة', 'tm_expiry' => '2026-06-30', 'status' => 'نشطة']);
        $account = SocialAccount::create(['platform' => 'Instagram', 'handle' => '@mathaq', 'url' => 'https://instagram.example.test/mathaq', 'company_id' => $this->co->id, 'status' => 'نشط', 'followers' => 1200]);
        DB::table('websites')->insert(['id' => (string) Str::uuid(), 'name' => 'نسخةٌ قديمة', 'url' => 'https://www.shop.example.test/old', 'site_host' => 'shop.example.test', 'company_id' => $this->co->id, 'version' => 1, 'created_at' => '2025-01-05 10:00:00', 'updated_at' => '2025-01-05 10:00:00']);
        $this->site('بلا شركة', 'https://lost.example.test/', ['company_id' => null]);
        $this->read($this->site, '2026-07-02 09:55', true);
        $this->goes($down, '2026-07-02 10:00', false, ['code' => 502]);
        $h = $this->phone($this->keeper);
        $h->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.presence', true)->assertJsonPath('data.access.value', false);
        $x = $this->declared($h->getJson(self::B), 'mobile.ops.strategy.presence');
        $this->assertSame([['down', 'websites', (string) $down->id], ['cert', 'websites', (string) $this->site->id], ['domain', 'websites', (string) $down->id], ['twice', null, null]], array_map(fn ($n) => [$n['kind'], $n['module'], $n['id']], array_slice($x['needs'], 0, 4)));
        $site = collect($x['sites'])->keyBy('id');
        $this->assertSame(['down', '2026-07-02T09:50:00+03:00', 'up', '2026-07-09', (string) $domain->id], [$site[$down->id]['state'], $site[$down->id]['since'], $site[$this->site->id]['state'], $site[$this->site->id]['cert']['to'], $site[$this->site->id]['domain']['id']]);
        $this->assertSame([2, 1], [$x['stand']['of'], $x['stand']['up']]);
        $this->assertSame([(string) $account->id, 1200, 'التسجيل: مسجّلة، وانتهى في 2026-06-30.', 'shop.example.test', 2, []], [$x['accounts'][0]['id'], $x['accounts'][0]['followers']['n'], $x['brands'][0]['tm'], $x['twice'][0]['host'], count($x['twice'][0]['rows']), $x['ownerless']]);
        // وما لا شركةَ له يراه من يقرأ الشركاتِ كلَّها
        $x = $this->declared($this->phone($this->owner)->getJson(self::B . '?company=' . $this->co->id), 'mobile.ops.strategy.presence');
        $this->assertSame([['lost.example.test'], 0], [array_column($x['ownerless'], 'host'), $x['ownerless_more']]);
    }

    public function test_ما_لا_يقرؤه_يُقال_ولا_يصير_خلاءً(): void
    {
        $this->read($this->site, '2026-07-02 09:55', true);
        SocialAccount::create(['platform' => 'Instagram', 'handle' => '@mathaq', 'company_id' => $this->co->id, 'status' => 'نشط', 'followers' => 1200]);
        $u = $this->reader([$this->co->id], ['websites' => ['v' => 1]], ['field_rules' => ['websites' => ['monitorOn' => 'hide', 'url' => 'hide']]]);
        $res = $this->phone($u)->getJson(self::B);
        $x = $this->declared($res, 'mobile.ops.strategy.presence');
        $this->assertSame([null, null, 'hidden', null, null, []], [$x['accounts'], $x['brands'], $x['sites'][0]['state'], $x['sites'][0]['url'], $x['sites'][0]['percent'], $x['twice']]);
        foreach (['shop.example.test', '1200', 'mathaq'] as $no) $this->assertStringNotContainsString($no, static::withoutOpaqueIds((string) $res->getContent()), $no);
    }

    public function test_شركةٌ_أخرى_ودورٌ_بلا_الوحدة_وقدرةٌ_مطفأة(): void
    {
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::PRESENCE, $other);
        $h = $this->phone($this->reader([$other->id], self::presenceMatrix()));
        $this->assertSame([[], []], [$h->getJson(self::B)->assertOk()->json('data.sites'), $h->getJson(self::B)->json('data.needs')]);
        $h->getJson(self::B . '?company=' . $this->co->id)->assertNotFound();
        foreach ([$this->reader([$this->co->id], ['social' => ['v' => 1]]), $this->reader([$this->co->id], self::presenceMatrix(), ['scope' => 'proj'])] as $u) $this->phone($u)->getJson(self::B)->assertForbidden();
        $this->feature(SectionAccess::PRESENCE, null, false);
        $h = $this->phone($this->keeper);
        $h->getJson(self::B)->assertForbidden()->assertJsonPath('message', 'هذا القسم خارج صلاحيتك');
        $h->getJson('/api/mobile/v1/ops/overview')->assertJsonPath('data.access.presence', false);
    }
}
