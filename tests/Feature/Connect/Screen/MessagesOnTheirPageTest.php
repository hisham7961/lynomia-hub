<?php

namespace Tests\Feature\Connect\Screen;

use App\Models\AuditEntry;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectDelivery;
use App\Models\Connect\ConnectHook;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\HubNotification;
use App\Models\User;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Hooks\Door;
use App\Support\Connect\Hooks\MessageWork;
use App\Support\Connect\Life\HookDesk;
use App\Support\Connect\Life\Moves;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Said;
use App\Support\Connect\Shown\Alerts;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\KnocksWithMessages;
use Tests\TestCase;

/**
 * رسائلُ مصدرٍ على صفحته: عنوانٌ يُنشأ ويُعرض مرّة، وسرٌّ يُبدَّل أو يُدخَل ولا يعود، ورسالةٌ وُضعت جانباً يُعاد العملُ بها.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Hub/HubAddressesTest.php (ما يخصّ العناوينَ والرسائل)
 */
class MessagesOnTheirPageTest extends TestCase
{
    use KnocksWithMessages;
    use RefreshDatabase;

    private ConnectSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheDoors();
        $this->travelTo(CarbonImmutable::parse('2026-12-26 09:00:00', 'UTC'));
        [$this->source] = $this->readFrom($this->ours);
    }

    #[Test]
    public function an_address_is_made_changed_paused_and_closed_and_its_secret_stands_in_one_answer(): void
    {
        $this->screen()->assertSee('يستطيع هذا المصدر أن يرسل رسالة عند كل جديد في: طلبات المتجر')->assertSee('أنشئ عنوان الرسائل');
        $made = $this->does('door')->assertOk()->assertSee('الإعدادات، الرسائل: أدخل العنوان الظاهر هنا.');
        self::assertStringContainsString('no-store', (string) $made->headers->get('Cache-Control'));
        [$address, $secret] = self::shown($made);
        $name = basename($address);
        self::assertSame([route('hook.receive', $name), true, 48], [$address, Door::isAName($name), strlen($secret)]);
        $this->isNowhere($name, $secret);
        $this->does('door')->assertSessionHas('err', Said::problem('has_a_door'));
        // ومن سُئل من هو يعود بعدها إلى صفحة المصدر، لا إلى بابٍ لا يُفتح بالقراءة
        foreach (['door', 'door.secret'] as $what) {
            $asked = $this->actingAs($this->insider)->withSession(['stepup.ok_until' => 0])->from(route('connect.source.door', $this->source->id))->post(route("connect.source.{$what}", $this->source->id));
            $asked->assertRedirect(route('stepup.show', ['next' => route('connect.source', $this->source->id, false).'#messages']));
        }

        $this->knock($name, 'wrong', '{"id":1}')->assertNotFound();
        $this->knock($name, $secret, '{"id":1}')->assertOk();
        $hook = ConnectHook::query()->sole();
        $this->screen()->assertSee('يستقبل')->assertSee('ينتهي بـ')->assertSee(substr($name, -4))->assertSee('أنشأه '.$this->insider->name)->assertSee('رُدّت عند الباب مرة')->assertSee(Said::why('signed_wrongly'))
            ->assertSee('2026-12-26 12:00')->assertSee('تنتظر الآن: رسالة')->assertSee('أوقف الرسائل مؤقتاً')->assertDontSee('أنشئ عنوان الرسائل')->assertDontSee('استقبل الرسائل من جديد');

        $this->does('door.secret', ['door' => $hook->id, 'seen' => 1, 'secrets' => ['door' => 'typed-by-hand-1234']])->assertSessionHas('err', Said::problem('secret_is_made_here'));
        [$second] = self::shown($this->does('door.secret', ['door' => $hook->id, 'seen' => 1])->assertOk()->assertDontSee('/hook/')->assertSee('مقبولاً مدة يومين'));
        self::assertNotSame($secret, $second);
        $this->isNowhere($second);
        $this->screen()->assertSeeText('والسابق مقبول حتى 2026-12-28 12:00');

        // صفحةٌ قديمةٌ بين يدي آخر
        $this->does('door.act', ['door' => $hook->id, 'seen' => 1, 'do' => 'pause'])->assertSessionHas('err', Said::problem('changed_meanwhile'));
        $this->does('door.act', ['door' => $hook->id, 'seen' => 2, 'do' => 'pause'])->assertSessionHas('ok');
        $this->screen()->assertSee('موقوف مؤقتاً')->assertSee('استقبل الرسائل من جديد')->assertDontSee('أوقف الرسائل مؤقتاً');
        $this->knock($name, $second, '{"id":2}', ['X-Shop-Message' => 'm-2'])->assertNotFound();
        $this->does('door.act', ['door' => $hook->id, 'seen' => 3, 'do' => 'pause'])->assertSessionHas('err', Said::problem('door_is_not_open'));
        $this->does('door.act', ['door' => $hook->id, 'seen' => 3, 'do' => 'open'])->assertSessionHas('ok');
        $this->knock($name, $second, '{"id":2}', ['X-Shop-Message' => 'm-2'])->assertOk();
        $this->does('door.act', ['door' => $hook->id, 'seen' => 4, 'do' => 'lose'])->assertStatus(422);
        $this->does('door.act', ['door' => $hook->id, 'seen' => 4, 'do' => 'close'])->assertSessionHas('ok');

        self::assertSame(['dropped', 'dropped'], $this->messagesOf($this->ours)->pluck('state')->all());
        $this->screen()->assertSee('أنشئ عنوان الرسائل')->assertSee(Said::why('door_is_closed'))->assertDontSee('ينتهي بـ');
        $this->does('door.act', ['door' => $hook->id, 'seen' => 5, 'do' => 'open'])->assertSessionHas('err', Said::problem('door_is_closed'));

        self::assertSame(['أُنشئ عنوان للرسائل', 'تغيّر سر الرسائل', 'أُوقفت الرسائل مؤقتاً', 'عاد استقبال الرسائل', 'أُغلق عنوان الرسائل'],
            AuditEntry::query()->where('action', HookDesk::AUDIT)->where('company_id', $this->ours->id)->where('user_id', $this->insider->id)->orderBy('id')->get()->map(static fn (AuditEntry $one): string => $one->after['what'])->all());
        $this->isNowhere($name, $secret, $second);
    }

    /** السرُّ الذي يعطيه المزوّد: لا تُقبل رسالةٌ قبله، ولا يعود إلى حقلٍ ولا جلسةٍ ولو رُفض */
    #[Test]
    public function a_secret_the_provider_gives_is_entered_here_and_never_comes_back(): void
    {
        [$this->source] = $this->readFrom($this->ours, 'shape_till', key: 'store-2');
        $made = $this->does('door')->assertOk()->assertSee('ثم أدخل السر الذي يعطيه المزود');
        self::assertCount(1, self::shown($made), 'العنوانُ وحدَه: السرُّ عنده');
        $hook = ConnectHook::query()->sole();
        $this->screen()->assertSee('ينتظر سر المزود')->assertSee('لم يُدخل بعد')->assertSee('أدخل سر المزود');

        // الصفحةُ التي عُرض فيها العنوانُ جوابٌ لطلب: من أرسل منها لا يُعاد إليها، نجح أم لم ينجح
        $itsPage = route('connect.source', $this->source->id).'#messages';
        foreach (['', 'short', "two\nlines-of-a-secret", ['a', 'list']] as $unfit) {
            $this->does('door.secret', ['door' => $hook->id, 'seen' => 1, 'secrets' => ['door' => $unfit]], from: route('connect.source.door', $this->source->id))->assertRedirect($itsPage)->assertSessionHas('err', Said::problem('door_secret_unfit'))->assertSessionMissing('_old_input.secrets');
        }
        $this->does('door.secret', ['door' => $hook->id, 'seen' => 1, 'secrets' => ['door' => ' whsec-invented-of-the-till ']], from: route('connect.source.door', $this->source->id))->assertRedirect($itsPage)->assertSessionHas('ok');
        $this->isNowhere('whsec-invented-of-the-till');
        $this->screen()->assertSee('محفوظ مشفراً')->assertSee('غيّر السر');
        $this->ring(basename(self::shown($made)[0]), 'whsec-invented-of-the-till', self::told('1001', '2026-12-26T08:59:00Z'), as: ['store' => 'store-2'])->assertOk();
    }

    #[Test]
    public function a_message_that_was_set_aside_is_told_and_worked_off_once_more(): void
    {
        [$name, $secret] = $this->withADoor();
        $this->knock($name, $secret, '{"id":1001}')->assertOk();
        $this->knock($name, $secret, '{"id":1}', ['X-Shop-Message' => 'm-2', 'X-Shop-Topic' => 'shop/closed'])->assertOk();
        DB::table('connect_deliveries')->where('state', 'waiting')->update(['state' => 'set_aside', 'why' => Refused::THEIR_FAULT, 'worked_at' => now(), 'tries' => 7]);
        [$aside, $other] = $this->messagesOf($this->ours)->all();

        $this->screen()->assertSee('تنتظر من ينظر فيها')->assertSee(Said::why(Refused::THEIR_FAULT))->assertSee(route('connect.source.message.again', [$this->source->id, $aside->id]))->assertDontSee(route('connect.source.message.again', [$this->source->id, $other->id]));
        $this->does('message.again', ['why' => ''], $aside->id)->assertSessionHas('err');
        $this->does('message.again', ['why' => 'عاد المتجر.'], $aside->id)->assertSessionHas('ok');
        $this->does('message.again', ['why' => 'عاد المتجر.'], $aside->id)->assertSessionHas('err', Said::problem('message_is_not_set_aside'));
        foreach (['x', '0', '999999'] as $nobodys) $this->does('message.again', ['why' => 'عاد المتجر.'], $nobodys)->assertNotFound();
        $line = AuditEntry::query()->where('action', MessageWork::AUDIT_AGAIN)->sole();
        self::assertSame([(string) $this->insider->id, (string) $this->ours->id, 'عاد المتجر.'], [(string) $line->user_id, (string) $line->company_id, $line->after['why']]);
        $this->screen()->assertSee('أعادها '.$this->insider->name)->assertSee('تنتظر دورها');
        self::assertSame([ConnectDelivery::WAITING, ConnectDelivery::NOT_FOR_US], $this->messagesOf($this->ours)->pluck('state')->all());
    }

    /** ما ينتظر شخصاً يبقى ظاهراً ولو جاءت بعده مئة */
    #[Test]
    public function what_waits_for_a_person_is_not_pushed_out_by_what_came_after_it(): void
    {
        [$name, $secret] = $this->withADoor();
        $this->knock($name, $secret, '{"id":777}')->assertOk();
        DB::table('connect_deliveries')->update(['state' => 'set_aside', 'why' => Refused::THEIR_FAULT, 'worked_at' => now()]);
        $this->travel(1)->minutes();
        for ($nth = 1; $nth <= 12; $nth++) $this->knock($name, $secret, '{"id":'.(1_000 + $nth).'}', ['X-Shop-Message' => "m-{$nth}"])->assertOk();
        $this->screen()->assertSee('777')->assertSee('1012')->assertSee('1003')->assertDontSee('>1002<', false)->assertSee('تنتظر الآن: 12 رسالة');
    }

    #[Test]
    public function what_belongs_to_another_company_is_not_there(): void
    {
        [$source, $door, $secret] = $this->doorOf($this->theirs);
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        DB::table('connect_deliveries')->update(['state' => 'set_aside']);
        $message = $this->messagesOf($this->theirs)->sole()->id;
        $before = json_encode([DB::table('connect_hooks')->get(), DB::table('connect_deliveries')->get()]);
        $all = ['door' => [], 'door.secret' => ['door' => $door->hook->id, 'seen' => 1], 'door.act' => ['door' => $door->hook->id, 'seen' => 1, 'do' => 'close']];

        foreach ($all as $what => $with) $this->does($what, $with, of: $source)->assertNotFound();
        $this->does('message.again', ['why' => 'لأنه'], $message, $source)->assertNotFound();
        // ورقمُ ما ليس لي مع مصدرٍ هو لي
        $this->does('message.again', ['why' => 'لأنه'], $message)->assertNotFound();
        foreach (['door.secret', 'door.act'] as $what) $this->does($what, $all[$what])->assertSessionHas('err', Said::problem('door_is_closed'));
        self::assertSame($before, json_encode([DB::table('connect_hooks')->get(), DB::table('connect_deliveries')->get()]));

        $this->actingAs($this->insider)->get(route('connect.source', $source->id))->assertNotFound();
        $this->screen()->assertDontSee(substr(basename((string) $door->address), -4));
    }

    #[Test]
    public function whoever_only_reads_sees_what_came_and_changes_nothing(): void
    {
        [$name, $secret] = $this->withADoor();
        $this->knock($name, $secret, '{"id":1001}')->assertOk();
        DB::table('connect_deliveries')->update(['state' => 'set_aside', 'why' => Refused::THEIR_FAULT]);
        $reads = $this->personWith(['v' => 1], [$this->ours]);
        $this->screen($reads)->assertSee('رسائل المزود')->assertSee('1001')->assertDontSee('أغلق العنوان')->assertDontSee('غيّر السر')->assertDontSee('أعد العمل بها');
        app(HookDesk::class)->close(ConnectHook::query()->sole(), 1, $this->owner);
        $this->screen($reads)->assertSee('لا عنوان لرسائل هذا المصدر')->assertDontSee('أنشئ عنوان الرسائل');
    }

    /** لا يرسل هذا المزوّدُ شيئاً: لا قسمَ ولا زرّ. ومن طلبه مع ذلك يُقال له */
    #[Test]
    public function where_a_provider_sends_no_messages_nothing_is_offered(): void
    {
        [, $this->source] = $this->connected($this->shape('shape_ads'), $this->ours, key: 'ads-1');
        $this->screen()->assertDontSee('رسائل المزود');
        $this->does('door')->assertSessionHas('err', Said::problem('no_messages_from_there'));
        self::assertSame(0, ConnectHook::query()->count());
    }

    #[Test]
    public function the_messages_of_an_account_that_is_over_are_read_no_more(): void
    {
        [$name, $secret] = $this->withADoor();
        $this->knock($name, $secret, '{"id":1001}')->assertOk();
        $account = ConnectAccount::query()->findOrFail($this->source->connect_account_id);
        app(Moves::class)->disconnect($account, 'أُغلق المتجر', $account->lock_version, $this->owner);

        self::assertSame([ConnectHook::CLOSED, null, null], array_values(ConnectHook::query()->sole()->only(['state', 'sealed', 'live_source'])));
        self::assertSame([[ConnectDelivery::DROPPED, 'source_taken_away']], $this->messagesOf($this->ours)->map(static fn (ConnectDelivery $one): array => [$one->state, $one->why])->all());
        $this->knock($name, $secret, '{"id":1002}', ['X-Shop-Message' => 'm-2'])->assertNotFound();
    }

    /** سكت العنوانُ والقراءةُ تجد جديداً: يُقال على الصفحة، وتنبيهٌ واحدٌ خفيفٌ لمن يدير، ويُغلق حين تأتي رسالة */
    #[Test]
    public function an_address_that_went_quiet_is_told_of_once_and_no_more_when_a_message_comes(): void
    {
        [$name, $secret] = $this->withADoor();
        $hook = ConnectHook::query()->sole()->id;
        $this->theProviderGives(static fn (): iterable => [self::page([self::order('1', now()->toIso8601ZuluString(), placedAt: now()->toIso8601ZuluString())])]);
        $stream = ConnectStream::query()->where('connect_source_id', $this->source->id)->sole();
        $read = fn (): mixed => $this->carry(app(RunDesk::class)->ask($stream, Taking::INCREMENTAL));
        $open = static fn (): array => DB::table('alert_instances')->where('domain', Alerts::DOMAIN)->where('status', '<>', 'resolved')->pluck('severity', 'dedup_key')->all();
        $bells = static fn (User $who): array => HubNotification::query()->where('user_id', $who->id)->where('kind', 'alert')->orderBy('id')->pluck('text')->all();
        $this->travel(7)->hours();
        $read();
        $this->travel(1)->minutes();
        $read();
        foreach ([1, 2] as $time) app(Alerts::class)->tell();

        self::assertSame(["connect.quiet:{$hook}" => 'low'], $open());
        self::assertSame(["🔔 توقفت رسائل «{$this->source->name}» — ظهر جديد في موعد القراءة ولم تصل عنه رسالة. تأكد أن العنوان ما زال مضافاً عند المزود. القراءة مستمرة في مواعيدها."], $bells($this->insider));
        self::assertSame([], $bells($this->stranger));
        $this->screen()->assertSeeText('ظهر جديد في طلبات المتجر في موعد القراءة ولم تصل عنه رسالة منذ 2026-12-26 12:00');

        // طرق ورُدّ: السببُ عندنا، ولا يُرسَل أحدٌ إلى المزوّد
        $this->knock($name, 'wrong', '{"id":1}')->assertNotFound();
        DB::table('alert_instances')->delete();
        HubNotification::query()->delete();
        app(Alerts::class)->tell();
        self::assertStringContainsString('وصلت رسائل ورُدّت: '.Said::why('signed_wrongly'), $bells($this->insider)[0]);

        $this->knock($name, $secret, '{"id":1}')->assertOk();
        self::assertSame([0, []], [app(Alerts::class)->tell(), $open()]);

        // وما أوقفه شخصٌ لا يُنبَّه عنه
        app(HookDesk::class)->pause(ConnectHook::query()->sole(), 1, $this->owner);
        $this->travel(9)->hours();
        $read();
        self::assertSame(0, app(Alerts::class)->tell());
    }

    /** @return array{0: string, 1: string} اسمُ عنوانٍ جديدٍ لهذا المصدر وسرُّه */
    private function withADoor(): array
    {
        $made = app(HookDesk::class)->make($this->source, $this->owner);

        return [basename((string) $made->address), (string) $made->secret];
    }

    private function screen(?User $who = null): TestResponse
    {
        return $this->actingAs($who ?? $this->insider)->get(route('connect.source', $this->source->id))->assertOk();
    }

    /** @param  array<string, mixed>  $with */
    private function does(string $what, array $with = [], int|string|null $message = null, ?ConnectSource $of = null, ?string $from = null): TestResponse
    {
        $id = (string) ($of ?? $this->source)->id;

        return $this->actingAs($this->insider)->withSession(['stepup.ok_until' => now()->addHours(2)->timestamp])->from($from ?? route('connect.source', $id))->post(route("connect.source.{$what}", $message === null ? $id : [$id, $message]), $with);
    }

    /** @return list<string> ما عُرض ليُنسخ */
    private static function shown(TestResponse $answer): array
    {
        preg_match_all('/data-copy="([^"]+)"/', (string) $answer->getContent(), $found);

        return $found[1];
    }

    /** لا في جلسة، ولا في صفحةٍ بعدها، ولا في جدولٍ أو سجلٍّ بلا ختم */
    private function isNowhere(string ...$hidden): void
    {
        $kept = json_encode([session()->all(), array_map(static fn (string $table) => DB::table($table)->get(), ['connect_hooks', 'connect_changes', 'audits'])], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $page = (string) $this->screen()->getContent();
        foreach ($hidden as $one) {
            self::assertStringNotContainsString($one, (string) $kept);
            self::assertStringNotContainsString($one, $page);
        }
    }
}
