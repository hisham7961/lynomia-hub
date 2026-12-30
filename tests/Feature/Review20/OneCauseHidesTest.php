<?php

namespace Tests\Feature\Review20;

use App\Models\AlertRule;
use App\Support\Insights\ActionCenter;
use App\Support\Insights\OneCause;
use App\Support\Ops\AlertEngine;
use App\Support\Ops\Health;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** مراجعةٌ مستقلّة للدفعة ٢٠ — «سببٌ واحدٌ يُروى مرّةً». كلُّ اختبارٍ هنا عيبٌ قائم، ويفشل حتى يُصلَح. */
class OneCauseHidesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->actingAs($this->owner);
    }

    /** @return list<string> كلُّ سببٍ يُقال الآن في القائمة، تصدّر أو جاء تابعاً */
    private function said(): array
    {
        return array_merge([], ...array_map(fn ($m) => array_merge(...array_map(OneCause::causes(...), [$m, ...$m['also']])), ActionCenter::signals(true)['visible']));
    }

    private function stop(string $job): void
    {
        $this->hubSetting('heartbeat.' . $job, now()->subDays(40)->toDateTimeString());
        (new AlertEngine())->evaluate(Health::check());
    }

    public function test_من_اجل_مجدولة_واقفة_لا_يقال_له_ان_مجدولة_اخرى_وقفت_بعدها(): void
    {
        AlertRule::create(['name' => 'المجدولات', 'mod' => '', 'field' => 'x', 'op' => 'يساوي', 'val' => '1', 'status' => 'مفعّلة', 'source' => 'health.scheduler', 'window_min' => 240, 'cooldown_min' => 60]);
        $this->stop('digest');
        $this->assertContains('scheduler.job:digest', $this->said(), 'التمهيد: وقف الموجزُ فقيل');
        $this->assertTrue(ActionCenter::disposition('health.scheduler', 'snooze', now()->addDays(7)->toDateString()));
        $this->assertNotContains('scheduler.job:digest', $this->said(), 'التمهيد: أُجِّل فسكت');

        $this->travel(1)->days();
        $this->stop('alerts');
        $this->assertSame(1, DB::table('alert_instances')->where('subject', 'alerts')->where('status', 'triggered')->count(), 'التمهيد: والتنبيهُ عن الثانية أُطلق');
        $this->assertContains('scheduler.job:alerts', $this->said(), 'أجّل المالكُ «الموجز وقف»، ثم وقفت مجدولةُ التنبيهات: لا سطرَ يقول ذلك أسبوعاً. وقبل هذا الفرع كان تنبيهُها سطراً قائماً بنفسه');
    }

    public function test_من_اجل_كسر_سلسلة_التدقيق_لا_تقال_له_حادثة_امنية_فتحت_بعد_اصلاحها(): void
    {
        foreach (['أوّل', 'ثانٍ', 'ثالث'] as $a) hub_audit($a);
        $was = DB::table('audits')->where('action', 'ثانٍ')->value('action');
        DB::table('audits')->where('action', 'ثانٍ')->update(['action' => 'عُبث به']);
        $this->assertContains('audit.chain', $this->said(), 'التمهيد: السلسلةُ مكسورة');
        $this->assertTrue(ActionCenter::disposition('audit.chain', 'snooze', now()->addDays(7)->toDateString()));

        DB::table('audits')->where('action', 'عُبث به')->update(['action' => $was]);
        $this->travel(1)->days();
        hub_open_incident('دخولٌ غريبٌ إلى حساب المالك', 'حرج', 'security', 'review20');
        $security = Health::check()['components']['security'];
        $this->assertSame([Health::DEGRADED, 'ok', 1], [$security['status'], $security['data']['chain_state'], $security['data']['open_security_incidents']], 'التمهيد: السلسلةُ سليمةٌ والحادثةُ مفتوحة');
        $this->assertContains('health.security', $this->said(), 'أجّل المالكُ «السلسلة مكسورة» فأُصلحت، ثم فُتحت حادثةٌ أمنية: «حادثةٌ أمنية مفتوحة» لا تُقال أسبوعاً، لأن التأجيلَ أُلصق بمفتاحِ «الأمن» كلِّه');
    }
}
