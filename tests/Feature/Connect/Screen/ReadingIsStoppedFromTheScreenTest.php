<?php

namespace Tests\Feature\Connect\Screen;

use App\Models\AuditEntry;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectHost;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectStop;
use App\Models\User;
use App\Support\Connect\Life\EndingRights;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\Stops;
use App\Support\Connect\Shown\StandingStops;
use App\Support\Fabric\Contracts\Taking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\LivesWithAnAccount;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/**
 * إيقافُ القراءة من الشاشة: لشركةٍ من مديرها، وللتنصيب كلِّه من مالكه، وما يُقال قبل أن يُرفع. وخادمٌ كُتب باليد يعتمده شخصٌ ثانٍ.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/{Runs/ReadingAtItsAddressesTest,Life/WhoeverHelpsTest}.php
 */
class ReadingIsStoppedFromTheScreenTest extends TestCase
{
    use LivesWithAnAccount;
    use PlaysReadings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheLife();
        $this->provider($this->shape('shape_shop'));
    }

    #[Test]
    public function reading_is_stopped_for_a_company_by_whoever_connects_and_everywhere_by_the_owner(): void
    {
        [$account, , $stream] = $this->shopThatIsRead();
        $ours = (string) $this->ours->id;
        $stop = fn (array $with): TestResponse => $this->from(route('connect.index', ['company' => $ours]))->post(route('connect.stop'), $with + ['company' => $ours]);
        $this->actingAs($this->insider);

        $stop(['what' => 'account:'.$account->id, 'why' => ' '])->assertSessionHas('err');
        $stop(['what' => 'account:000', 'why' => 'يُنقل'])->assertNotFound();
        $stop(['what' => 'nothing', 'why' => 'يُنقل'])->assertStatus(422);
        $stop(['what' => 'area:weather', 'why' => 'يُنقل'])->assertStatus(422);
        $stop(['what' => 'provider:shape_ads', 'why' => 'يُنقل'])->assertStatus(422);
        $stop(['what' => 'account:'.$account->id, 'why' => 'يُنقل', 'until' => '2020-01-01'])->assertSessionHas('err');
        self::assertSame(0, ConnectStop::query()->count());

        $stop(['what' => 'account:'.$account->id, 'why' => 'يُنقل المتجر', 'until' => '2026-12-24'])->assertSessionHas('ok');
        $one = ConnectStop::query()->sole();
        // حتى آخر ذلك اليوم بتوقيت العمل
        self::assertSame(['2026-12-24T20:59:59Z', (string) $this->insider->id], [$one->until->utc()->format('Y-m-d\TH:i:s\Z'), $one->stopped_by]);
        $this->from(route('connect.source', $stream->connect_source_id))->post(route('connect.source.read', $stream->connect_source_id), ['dataset' => 'orders', 'do' => 'news'])->assertSessionHas('err', fn (string $said): bool => str_contains($said, 'موقوفة'));
        self::assertSame(['halted', 'let_go_on'], [$this->healthOf($account)->state, $this->healthOf($account)->next]);
        $this->get(route('connect.index'))->assertSee('القراءة موقوفة: حساب «'.$account->name.'»')->assertSee('يُنقل المتجر');
        $this->get(route('connect.account', $account->id))->assertOk()->assertSee('القراءة موقوفة');

        $this->post(route('connect.stop.lift', $one->id), ['why' => 'نُقل'])->assertSessionHas('ok');
        self::assertSame(['نُقل', (string) $this->insider->id], [$one->refresh()->lifted_why, $one->lifted_by]);
        // ومرّةٌ ثانيةٌ لا تغيّر من رفعه ولا لماذا
        $this->post(route('connect.stop.lift', $one->id), ['why' => 'ثانية']);
        self::assertSame('نُقل', $one->refresh()->lifted_why);
        $this->get(route('connect.index'))->assertDontSee('القراءة موقوفة');

        // التنصيبُ كلُّه لمالكه، ولا يُقال لغيره لماذا ولا من
        $this->post(route('connect.stop.everywhere'), ['why' => 'عطلٌ عندنا'])->assertForbidden();
        $this->actingAs($this->owner)->withSession(['stepup.ok_until' => now()->addHour()->timestamp]);
        $this->post(route('connect.stop.everywhere'), ['why' => 'عطلٌ عندنا', 'provider' => 'nobody'])->assertStatus(422);
        $this->post(route('connect.stop.everywhere'), ['why' => 'عطلٌ عندنا', 'provider' => 'shape_shop'])->assertSessionHas('ok');
        $this->get(route('connect.index'))->assertSee('عطلٌ عندنا')->assertSee('كل حسابات متجر مُختلق');
        $all = ConnectStop::standing()->sole();
        self::assertNull($all->company_id);
        $this->actingAs($this->insider)->get(route('connect.index'))->assertSee('القراءة موقوفة: كل حسابات متجر مُختلق')->assertDontSee('عطلٌ عندنا')->assertDontSee('ارفع الإيقاف');
        $this->post(route('connect.stop.lift', $all->id))->assertForbidden();
        self::assertNull($all->refresh()->lifted_at);
        $this->actingAs($this->owner)->post(route('connect.stop.lift', $all->id))->assertSessionHas('ok');
        self::assertSame(2, AuditEntry::query()->where('action', Stops::AUDIT_STOP)->count());
        self::assertSame(2, AuditEntry::query()->where('action', Stops::AUDIT_GO_ON)->count());
    }

    /** ما أوقفته شركةٌ لا يُرى عند أخرى ولا يُرفع منها */
    #[Test]
    public function a_stop_of_another_company_is_not_there(): void
    {
        $this->shopThatIsRead($this->theirs);
        $theirs = app(Stops::class)->stop((string) $this->theirs->id, null, 'سرُّهم', null, $this->stranger);
        $this->actingAs($this->insider)->get(route('connect.index'))->assertOk()->assertDontSee('سرُّهم')->assertDontSee('القراءة موقوفة');
        $this->post(route('connect.stop.lift', $theirs->id))->assertNotFound();
        $this->post(route('connect.stop'), ['company' => (string) $this->theirs->id, 'what' => 'company', 'why' => 'x'])->assertNotFound();
        self::assertNull($theirs->refresh()->lifted_at);
    }

    #[Test]
    public function before_a_stop_is_lifted_it_is_told_what_ended_and_what_waits(): void
    {
        [$account, , $stream] = $this->shopThatIsRead();
        app(RunDesk::class)->ask($stream, Taking::INCREMENTAL);
        app(Stops::class)->stop((string) $this->ours->id, null, 'كان فيه خلل', null, $this->owner);
        ConnectSecret::query()->where('connect_account_id', $account->id)->update(['ends_at' => now()->subHour()]);
        $what = $this->before($this->insider);
        self::assertSame([2, 1, true, 1, false], [count($what), $what['rights_over']['count'], $what['rights_over']['look'], $what['readings_that_wait']['count'], $what['readings_that_wait']['look']]);
        $this->actingAs($this->insider)->get(route('connect.index'))->assertSee('انظر أولاً.')->assertSee('حسابات تنتظر صلاحية: 1');
        self::assertSame(ConnectAccount::ACTIVE, $this->again($account)->state, 'النظرُ لا يرفع شيئاً');
        // ومن يقرأ ولا يدير يعرف أنّه موقوف، ولا يُعرض له ما خلفه ولا رفعُه
        $reader = $this->personWith(['v' => 1], [$this->ours]);
        self::assertSame([], $this->before($reader));
        $this->actingAs($reader)->get(route('connect.index'))->assertOk()->assertSee('كان فيه خلل')->assertDontSee('ارفع الإيقاف');
    }

    #[Test]
    public function an_account_that_waits_for_a_right_is_counted_once_before_a_stop_is_lifted(): void
    {
        [$account] = $this->shopThatIsRead();
        ConnectSecret::query()->where('connect_account_id', $account->id)->update(['ends_at' => now()->subHour()]);
        self::assertSame(1, app(EndingRights::class)->work());
        self::assertSame(ConnectAccount::NEEDS_AUTHORITY, $this->again($account)->state);
        app(Stops::class)->stop((string) $this->ours->id, null, 'كان فيه خلل', null, $this->owner);
        self::assertSame(1, $this->before($this->insider)['rights_over']['count']);
        $this->connected($this->shape('shape_ads'), $this->ours, key: 'act-1')[0]->update(['state' => ConnectAccount::NEEDS_AUTHORITY, 'state_why' => 'right_beyond']);
        self::assertSame(2, $this->before($this->insider)['rights_over']['count']);
    }

    /** خادمٌ يكتبه شخصٌ لا يُرسل إليه شيءٌ قبل أن يعتمده آخر، ويُسحب بعدها */
    #[Test]
    public function a_server_somebody_typed_is_allowed_by_somebody_else(): void
    {
        $ask = fn (string $host, string $why): TestResponse => $this->from(route('connect.index'))->post(route('connect.host.ask'), ['company' => (string) $this->ours->id, 'host' => $host, 'why' => $why]);
        $this->actingAs($this->insider)->withSession(['stepup.ok_until' => now()->addHour()->timestamp]);
        foreach (['', '127.0.0.1', 'localhost', 'http://books.example.com', 'books.example.com/admin', 'قاعدة'] as $wrong) $ask($wrong, 'دفاترنا')->assertSessionHas('err');
        $ask('books.example.com', ' ')->assertSessionHas('err');
        self::assertSame(0, ConnectHost::query()->count());
        $ask('Books.Example.com', 'دفاترُ المحاسب')->assertSessionHas('ok');
        $host = ConnectHost::query()->sole();
        self::assertSame(['books.example.com', ConnectHost::ASKED], [$host->host, $host->state]);

        $decide = fn (string $do): TestResponse => $this->from(route('connect.index'))->post(route('connect.host', $host->id), ['do' => $do]);
        $this->get(route('connect.index'))->assertSee('خوادم تنتظر شخصاً ثانياً')->assertSee('يعتمده شخص غير من طلبه.')->assertDontSee('اعتمد الخادم');
        $decide('approve')->assertSessionHas('err');
        $decide('open')->assertStatus(422);
        self::assertSame(ConnectHost::ASKED, $host->refresh()->state);

        $this->actingAs($this->ofOne)->get(route('connect.index'))->assertSee('اعتمد الخادم')->assertSee('دفاترُ المحاسب');
        $decide('approve')->assertSessionHas('ok');
        self::assertSame([ConnectHost::APPROVED, (string) $this->ofOne->id], [$host->refresh()->state, $host->decided_by]);
        $decide('refuse')->assertSessionHas('err');
        $decide('take_back')->assertSessionHas('ok');
        self::assertSame(ConnectHost::TAKEN_BACK, $host->refresh()->state);
    }

    /** @return array<string, array{count: int, look: bool}> */
    private function before(User $reader): array
    {
        return app(StandingStops::class)->of([(string) $this->ours->id], $reader)[0]['before'];
    }
}
