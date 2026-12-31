<?php

namespace Tests\Feature\Strategy;

use App\Models\Brand;
use App\Models\Domain;
use App\Models\SocialAccount;
use App\Support\Ai\Ask\AskTools;
use App\Support\Insights\Strategy\SectionAccess;
use Tests\Feature\AskHub\AskReadyCase;

/** «ما حالُ مواقعنا وحساباتنا؟»: ما في صفحة الحضور، وما لا نراقبه لا يُقال إنه يعمل */
class PresenceAskTest extends AskReadyCase
{
    use AsksOfSections, PresenceFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPresence();
        $this->read($this->site, '2026-07-02 09:55', true);
        SocialAccount::create(['platform' => 'Instagram', 'handle' => '@mathaq', 'company_id' => $this->co->id, 'status' => 'نشط', 'followers' => 1200]);
        Brand::create(['name' => 'مذاق', 'company_id' => $this->co->id, 'tm_status' => 'مسجّلة', 'tm_expiry' => '2026-06-30', 'status' => 'نشطة']);
        Domain::create(['name' => 'example.test', 'company_id' => $this->co->id, 'expiry' => '2026-07-20']);
    }

    public function test_المواقعُ_ثم_الحساباتُ_ثم_العلامات(): void
    {
        $down = $this->site('موقع الحجز', 'https://booking.example.test/', ['status' => 'يعمل']);
        $this->goes($down, '2026-07-02 10:00', false, ['code' => 502]);
        $this->site('مدونة', 'https://blog.example.test/', ['monitor_on' => false]);
        $r = $this->reads('hub_presence', $this->asks(array_keys(self::presenceMatrix())));
        $this->assertSame(['موقع الحجز', 'مدونة', 'مذاق', 'متجر الشركة', 'Instagram @mathaq'], array_column($r['rows'], 'name'));
        $by = array_column($r['rows'], null, 'name');
        $this->assertStringContainsString('لا يُجيب', $by['موقع الحجز']['state']);
        $this->assertSame(['2026-07-02 09:50', null], [$by['موقع الحجز']['down_since'], $by['متجر الشركة']['down_since']], 'يومٌ مكتوبٌ لا «اليوم»: يُقرأ الجوابُ غداً');
        $this->assertStringContainsString('«موقع الحجز» لا يُجيب', $by['موقع الحجز']['needs']);
        $this->assertSame('لا نراقبه، فلا نعرف إن كان يُجيب.', $by['مدونة']['state']);
        $this->assertSame([1200, 'التسجيل: مسجّلة، وانتهى في 2026-06-30.', 'ينتهي في 2026-07-20، كما كُتب في سجله.'], [$by['Instagram @mathaq']['followers'], $by['مذاق']['registration'], $by['متجر الشركة']['domain']]);
        $this->assertSame(['1', '2', '1'], array_slice(array_values(self::figures($r)), 0, 3));
    }

    public function test_ما_لا_يقرؤه_يُقال(): void
    {
        $u = $this->asks(['websites'], role: ['field_rules' => ['websites' => ['monitorOn' => 'hide']]]);
        $r = $this->reads('hub_presence', $u);
        $this->assertSame([['متجر الشركة', 'حالُ مراقبته محجوبٌ عن دورك.', null, null]], array_map(fn ($x) => [$x['name'], $x['state'], $x['answered_percent_30_days'], $x['outages_90_days']], $r['rows']));
        $this->assertStringContainsString('لا يرى حساباتِ المنصات ولا العلامات', $r['note']);
        foreach (['1200', 'mathaq', 'مذاق', '2026-07-20'] as $no) $this->assertStringNotContainsString($no, self::raw($r), $no);
    }

    public function test_لمن_يقرأ_القسمَ_الآن_وحدَه(): void
    {
        $all = array_keys(self::presenceMatrix());
        $u = $this->asks($all);
        $this->assertTrue($this->offers('hub_presence', $u));
        $far = $this->company('شركة باء');
        foreach ([$this->asks(['social', 'brands']), $this->asks($all, [$far->id]), $this->asks($all, role: ['scope' => 'proj'])] as $no) $this->assertFalse($this->offers('hub_presence', $no));
        $old = $this->saved($u, $this->says('hub_presence', $u, 'للشركة 1200 متابع على Instagram.'));
        $this->assertTrue($this->kept($u, $old));
        // النطاقاتُ والمنشوراتُ قُرئت ولا صفَّ لها: حجبُ إحداهما يُسقط الجواب
        foreach ([['domains', 'expiry'], ['posts', 'pubAt'], ['social', 'followers'], ['websites', 'monitorOn']] as [$m, $f]) {
            $this->hides($u, $m, $f);
            $this->assertFalse($this->kept($u, $old), "{$m}.{$f}");
        }
        $u->role->update(['field_rules' => []]);
        $this->assertTrue($this->kept($u, $old));
        foreach ([$this->site, SocialAccount::query()->firstOrFail(), Brand::query()->firstOrFail()] as $m) {
            $m->update(['company_id' => $far->id]);
            $this->assertFalse($this->kept($u, $old), $m->getTable() . ' صار لشركةٍ أخرى');
            $m->update(['company_id' => $this->co->id]);
            $this->assertTrue($this->kept($u, $old));
        }
        $this->feature(SectionAccess::PRESENCE, null, false);
        $this->assertFalse($this->kept($u, $old));
        $this->assertFalse(AskTools::run('hub_presence', [], $u)['ok']);
    }
}
