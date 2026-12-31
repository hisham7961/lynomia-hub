<?php

namespace Tests\Feature\Strategy;

use App\Models\Task;
use App\Support\Collaboration\NotificationLink;
use App\Support\Insights\Strategy\Market\MarketWatch;
use App\Support\Insights\Strategy\Market\RivalDesk;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Ops\AlertFindings;
use App\Support\Ops\Health;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** تحرّكُ السعر تنبيهٌ واحد، والأسعارُ القديمة تنبيهٌ واحدٌ للشركة، ولا خبرَ لمن لا يقرأ */
class MarketWatchTest extends TestCase
{
    use MarketFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMarket();
    }

    /** @param array<string, mixed> $x */
    private function saw(\App\Models\Strategy\CompetitorItem $i, string $amount, string $day, array $x = [], ?\App\Models\User $u = null): void
    {
        RivalDesk::price($u ?? $this->rep, $i->refresh(), $x + ['amount' => $amount, 'currency' => 'KWD', 'seen_on' => $day, 'price_url' => 'https://rival.example.test/plans']);
    }

    /** @return list<string> */
    private function open(string $like = 'market:%'): array
    {
        return DB::table('alert_instances')->where('dedup_key', 'like', $like)->where('status', '!=', 'resolved')->orderBy('id')->pluck('title')->all();
    }

    public function test_كلُّ_تحرّكٍ_تنبيهٌ_واحد_وما_بعده_يُغلقه(): void
    {
        $scout = $this->reader([$this->co->id], self::marketMatrix());
        $i = $this->link($this->item());
        $this->assertSame([], $this->open(), 'أوّلُ سعرٍ ليس تحرّكاً');
        $this->travelTo('2026-07-05 09:00');
        $this->saw($i, '40.5', '2026-07-04', [], $scout);
        $this->saw($i, '40.5', '2026-07-04', [], $scout);
        $this->assertSame(['نزل سعرُ «باقة النمو» عند متاجر الخليج'], $this->open());
        $a = DB::table('alert_instances')->where('dedup_key', 'like', 'market:moved:%')->first();
        $this->assertSame(['تغيّر بـ10٪ منذ 2026-07-01. رُئي في 2026-07-04.', 'medium', 1], [$a->body, $a->severity, (int) $a->count]);
        // إلى صاحب خدمتنا، لا إلى من سجّل
        $this->assertSame(1, DB::table('notifications_hub')->where('user_id', $this->rep->id)->where('text', 'like', '%باقة النمو%')->count());
        $this->assertSame(0, DB::table('notifications_hub')->where('user_id', $scout->id)->count());

        // السعرُ نفسُه في يومٍ آخر ليس خبراً، ويبقى ما قبله مفتوحاً
        $this->travelTo('2026-07-06 09:00');
        $this->saw($i, '40.5', '2026-07-06', [], $scout);
        $this->assertSame([1, 1], [count($this->open()), DB::table('alert_instances')->where('dedup_key', 'like', 'market:moved:%')->count()]);
        $this->saw($i, '55', '2026-07-06', ['kind' => 'list', 'price_url' => 'https://rival.example.test/new'], $scout);
        $this->assertSame(['ارتفع سعرُ «باقة النمو» عند متاجر الخليج'], $this->open());
        // والعرضُ خبرٌ: يُقارن بما كان يُطلب
        $this->travelTo('2026-07-07 09:00');
        $this->saw($i, '44', '2026-07-07', ['kind' => 'offer', 'ends_on' => '2026-07-20'], $scout);
        $this->assertSame(['نزل سعرُ «باقة النمو» عند متاجر الخليج'], $this->open());
        $this->assertStringContainsString('تغيّر بـ20٪ منذ 2026-07-06. رُئي في 2026-07-07. عرضٌ حتى 2026-07-20.', DB::table('alert_instances')->where('dedup_key', 'like', 'market:moved:%')->where('status', '!=', 'resolved')->value('body'));
        // ومن سجّل سعراً قديماً لم يأتِ بخبر
        $this->saw($i, '10', '2026-06-01', [], $scout);
        $this->assertCount(1, $this->open());
        RivalDesk::state($this->rep, $i, 'dropped');
        $this->assertSame([], $this->open());
    }

    public function test_صنفٌ_غيرُ_مربوطٍ_لا_يُنبَّه_عليه(): void
    {
        $i = $this->item();
        $this->travelTo('2026-07-05 09:00');
        $this->saw($i, '40', '2026-07-04');
        $this->assertSame([], $this->open());
    }

    public function test_الأسعارُ_القديمة_تنبيهٌ_واحدٌ_للشركة(): void
    {
        $this->link($this->item());
        $this->item(['name' => 'باقة البداية']);
        $gone = $this->item(['name' => 'باقة أوقفوها']);
        RivalDesk::state($this->rep, $gone, 'gone');
        $this->artisan('hub:strategy-watch')->assertExitCode(0);
        $this->assertSame([], $this->open());
        $this->travelTo('2026-08-20 09:00');
        $this->artisan('hub:strategy-watch');
        $this->travelTo('2026-08-21 09:00');
        $this->artisan('hub:strategy-watch');
        $a = DB::table('alert_instances')->where('dedup_key', 'market:old:' . $this->co->id)->first();
        $this->assertStringStartsWith('سعران جاوز', $a->body);
        $this->assertSame(1, DB::table('notifications_hub')->where('user_id', $this->rep->id)->count());
        $this->assertNotSame('dead', Health::scheduler()['items']['strategy-watch']['state'] ?? 'ok');
        foreach (\App\Models\Strategy\CompetitorItem::query()->where('state', 'shown')->orderBy('id')->get() as $i) $this->saw($i, '45', '2026-08-21');
        $this->artisan('hub:strategy-watch');
        $this->assertSame([], $this->open());
    }

    public function test_من_يقرأ_التنبيهَ_والإشعار(): void
    {
        $i = $this->link($this->item());
        $this->travelTo('2026-07-05 09:00');
        $this->saw($i, '40', '2026-07-04', [], $this->owner);
        $see = fn ($u) => AlertFindings::visible(DB::table('alert_instances'), $u)->where('dedup_key', 'like', 'market:%')->count();
        $read = fn ($u) => AlertFindings::redact(clone DB::table('alert_instances')->where('dedup_key', 'like', 'market:%')->first(), $u);
        $masked = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => ['priceTo' => 'hide']]]);
        $far = $this->reader([$this->company('شركة باء')->id], self::marketMatrix());
        $this->assertSame([1, 0], [$see($this->rep), $see($far)]);
        $this->assertStringContainsString('11.1٪', $read($this->rep)->body);
        $this->assertStringNotContainsString('باقة النمو', $read($masked)->title);
        $this->assertNull($read($masked)->body);
        $n = \App\Models\HubNotification::query()->where('user_id', $this->rep->id)->sole();
        $this->assertSame(['rival', $this->rival->id, $this->co->id], [NotificationLink::screen($n)['name'], NotificationLink::screen($n)['params']['id'], NotificationLink::screen($n)['params']['company']]);
        $this->assertSame([false, true, true], [NotificationLink::withheld($this->rep, $n), NotificationLink::withheld($masked, $n), NotificationLink::withheld($far, $n)]);
        $this->actingAs($this->rep)->get($n->link)->assertOk()->assertSee('باقة النمو');
        $this->feature(SectionAccess::MARKET, null, false);
        $this->assertTrue(NotificationLink::withheld($this->rep, $n));
        $this->assertSame(0, $see($this->rep));
        $this->artisan('hub:strategy-watch');
        $this->assertSame([], $this->open(), 'أُطفئت القدرةُ فأُغلق ما بقي');
    }

    public function test_الخبرُ_يصير_تاريخاً_بعد_أسبوعين(): void
    {
        $i = $this->link($this->item());
        $this->travelTo('2026-07-05 09:00');
        $this->saw($i, '40', '2026-07-04');
        $this->travelTo('2026-07-18 09:00');
        MarketWatch::sweep();
        $this->assertCount(1, $this->open());
        $this->travelTo('2026-07-20 09:00');
        MarketWatch::sweep();
        $this->assertSame([], $this->open());
    }

    public function test_مهمةٌ_واحدة_لصنفٍ_قدُم_سعرُه(): void
    {
        $i = $this->link($this->item());
        $this->travelTo('2026-09-01 09:00');
        $page = route('market.rival', $this->rival->id);
        $this->actingAs($this->rep)->get($page)->assertOk()->assertSee('افتح مهمة');
        foreach ([1, 2] as $_) $this->post(route('market.act'), ['do' => 'task', 'item' => $i->id])->assertSessionHasNoErrors()->assertRedirect();
        $t = Task::sole();
        $this->assertSame([(string) $this->co->id, 'market', 'متوسطة'], [(string) $t->company_id, $t->meta['origin']['kind'], $t->priority]);
        $this->assertStringContainsString('باقة النمو', $t->title);
        $eyes = $this->reader([$this->co->id], ['competitors' => ['v' => 1, 'e' => 1]]);
        $this->actingAs($eyes)->post(route('market.act'), ['do' => 'task', 'item' => $i->id])->assertForbidden();
    }
}
