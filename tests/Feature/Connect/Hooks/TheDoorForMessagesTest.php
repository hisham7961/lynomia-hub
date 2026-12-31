<?php

namespace Tests\Feature\Connect\Hooks;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectDelivery;
use App\Models\Connect\ConnectHook;
use App\Models\Connect\ConnectHookRefusal;
use App\Models\Connect\ConnectSource;
use App\Models\InboundHook;
use App\Support\Connect\Hooks\Door;
use App\Support\Connect\Life\HookDesk;
use App\Support\Connect\Life\ShownOnce;
use App\Support\Connect\Life\SourceDesk;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\KnocksWithMessages;
use Tests\TestCase;

/**
 * بابُ Hub الواحدُ الذي يأخذ شيئاً ممّن لم يدخل بحسابه، كما يجرّبه من يريد أن يدخل.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Hub/TheDoorForMessagesTest.php
 */
class TheDoorForMessagesTest extends TestCase
{
    use KnocksWithMessages;
    use RefreshDatabase;

    /** ما يختلف من جوابٍ إلى جوابٍ أيّاً كان من طرق */
    private const OF_EACH_ANSWER = ['date' => 0, 'x-ratelimit-remaining' => 0, 'x-request-id' => 0, 'set-cookie' => 0, 'content-security-policy' => 0];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheDoors();
        $this->travelTo(CarbonImmutable::parse('2026-12-26 09:00:00', 'UTC'));
    }

    #[Test]
    public function a_well_signed_message_comes_in_and_nothing_of_it_is_kept_but_its_number(): void
    {
        [$source, $door, $secret] = $this->doorOf($this->ours);
        $this->knock($door, $secret, '{"id":1001,"customer":{"email":"somebody@customers.example"}}')->assertOk()->assertContent('');

        $one = $this->messagesOf($this->ours)->sole();
        self::assertSame([ConnectDelivery::WAITING, 'orders', '1001', (string) $source->id, null], [$one->state, $one->dataset, $one->key, $one->connect_source_id, $one->getRawOriginal('sealed')]);
        self::assertStringNotContainsString('somebody', (string) json_encode(DB::table('connect_deliveries')->get()));
        self::assertTrue(now()->equalTo($one->received_at));
        self::assertSame(1, $this->hookNow($door)->deliveries()->count());
    }

    #[Test]
    public function whatever_is_wrong_is_answered_like_a_door_that_is_not_there(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        [, $gone] = $this->doorOf($this->theirs);
        app(HookDesk::class)->close($gone->hook, 1, $this->owner);
        [, $paused, $itsSecret] = $this->doorOf($this->ownBooks);
        app(HookDesk::class)->pause($paused->hook, 1, $this->owner);
        $body = '{"id":1001}';
        $nowhere = $this->knock(Str::random(32), $secret, $body);
        $all = [
            'بلا توقيع' => $this->knock($door, $secret, $body, ['X-Shop-Signature' => '']),
            'فارغ' => $this->knock($door, $secret, $body, ['X-Shop-Signature' => ' ']),
            'سرٌّ آخر' => $this->knock($door, 'guessed', $body),
            'السرُّ نفسُه' => $this->knock($door, $secret, $body, ['X-Shop-Signature' => $secret]),
            'وُقّع على نصٍّ آخر' => $this->knock($door, $secret, $body, ['X-Shop-Signature' => base64_encode(hash_hmac('sha256', '{"id":1002}', $secret, true))]),
            'الصحيحُ بكتابةٍ أخرى' => $this->knock($door, $secret, $body, ['X-Shop-Signature' => hash_hmac('sha256', $body, $secret)]),
            'يختلف حرفاً' => $this->knock($door, $secret, $body, ['X-Shop-Signature' => 'A'.substr(base64_encode(hash_hmac('sha256', $body, $secret, true)), 1).'x']),
            'مغلق' => $this->knock($gone, $secret, $body),
            'موقوف' => $this->knock($paused, $itsSecret, $body),
            'موقَّعٌ ولا يُقرأ' => $this->knock($door, $secret, 'null'),
            'موقَّعٌ ومقطوع' => $this->knock($door, $secret, '{"id":1001'),
            'موقَّعٌ وأعمقُ من أيِّ صحيح' => $this->knock($door, $secret, str_repeat('[', 90).str_repeat(']', 90)),
        ];
        $seen = static fn (TestResponse $answer): array => [$answer->getStatusCode(), $answer->getContent(), array_diff_key($answer->headers->all(), self::OF_EACH_ANSWER)];

        foreach ($all as $what => $answer) self::assertSame($seen($nowhere), $seen($answer), $what);
        self::assertSame([404, ''], [$nowhere->getStatusCode(), $nowhere->getContent()]);
        self::assertStringContainsString('no-store', (string) $nowhere->headers->get('Cache-Control'));
        self::assertSame(0, DB::table('connect_deliveries')->count());
        self::assertEquals(['not_readable' => 3, 'not_signed' => 2, 'signed_wrongly' => 5], ConnectHookRefusal::query()->orderBy('why')->pluck('times', 'why')->all());
    }

    #[Test]
    public function a_door_knows_only_its_own_secret_and_says_whose_the_message_is(): void
    {
        [, $ours, $ourSecret] = $this->doorOf($this->ours);
        [$theirSource, $theirs, $theirSecret] = $this->doorOf($this->theirs);

        // رقمُ المتجر ورقمُ الطلب واحدٌ في الشركتين. وما تقوله الرسالةُ عن شركةٍ لا يُحسب
        $body = '{"id":1001,"company":"'.$this->ours->id.'","company_id":"'.$this->ours->id.'","door":"'.basename((string) $ours->address).'"}';
        $this->knock($theirs, $ourSecret, $body)->assertNotFound();
        $this->knock($theirs, $theirSecret, $body)->assertOk();

        self::assertCount(0, $this->messagesOf($this->ours));
        self::assertSame((string) $theirSource->id, $this->messagesOf($this->theirs)->sole()->connect_source_id);
    }

    #[Test]
    public function one_that_is_too_large_or_of_another_kind_is_turned_away_whether_the_door_is_there_or_not(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        $large = '{"id":1001,"x":"'.str_repeat('a', Door::MOST_BYTES).'"}';

        foreach ([$door, Str::random(32)] as $at) {
            $this->knock($at, $secret, $large)->assertStatus(413);
            // من كذب في حجمه يُوزن مع ذلك
            $this->knock($at, $secret, $large, ['Content-Length' => '10'])->assertStatus(413);

            foreach (['text/html', 'application/x-www-form-urlencoded', 'multipart/form-data', 'application/xml', 'application/jsonp', 'x'] as $kind) $this->knock($at, $secret, '{"id":1001}', ['Content-Type' => $kind])->assertStatus(415);
        }

        $this->knock($door, $secret, '{"id":1001}', ['Content-Type' => 'application/vnd.shop+json; charset=utf-8'])->assertOk();
        self::assertSame(0, DB::table('connect_hook_refusals')->count());
        $this->call('GET', '/hook/'.Str::random(32))->assertStatus(405);
    }

    #[Test]
    public function the_same_message_twice_is_one_and_a_new_number_on_the_same_words_brings_no_second_look(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        $body = '{"id":1001}';
        $this->knock($door, $secret, $body)->assertOk();
        $this->knock($door, $secret, $body)->assertOk();
        self::assertSame(2, $this->messagesOf($this->ours)->sole()->times);

        // الرقمُ في رأسٍ لم يوقّعه أحد: من التقط رسالةً يرسلها مئةَ مرّةٍ بأرقامٍ جديدة
        for ($nth = 2; $nth <= 100; $nth++) $this->knock($door, $secret, $body, ['X-Shop-Message' => "m-{$nth}"])->assertOk();
        self::assertCount(1, $this->messagesOf($this->ours));

        // وبعد أن يُفرغ من الأولى تنتظر التالية: قد تكون صحيحة، فيُنظر فيها مرّة
        DB::table('connect_deliveries')->update(['state' => 'done', 'worked_at' => now()]);
        $this->knock($door, $secret, $body, ['X-Shop-Message' => 'm-200'])->assertOk();
        $this->knock($door, $secret, $body, ['X-Shop-Message' => 'm-201'])->assertOk();
        $again = $this->messagesOf($this->ours);
        self::assertCount(2, $again);
        self::assertSame('2026-12-26T09:05:00Z', $again[1]->due_at?->toIso8601ZuluString());
    }

    #[Test]
    public function one_number_that_stands_over_two_things_loses_neither(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        foreach ([1001, 1002, 1001] as $order) $this->knock($door, $secret, '{"id":'.$order.'}', ['X-Shop-Message' => 'one-action'])->assertOk();

        self::assertEquals(['1001' => 2, '1002' => 1], $this->messagesOf($this->ours)->pluck('times', 'key')->all());
    }

    #[Test]
    public function a_message_that_says_when_it_was_sent_is_good_for_minutes_and_a_clock_that_is_wrong_is_told_of(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours, 'shape_till');
        $order = self::told('1001', '2026-12-26T08:59:00Z');
        $now = now()->getTimestamp();

        $this->ring($door, $secret, $order, 'e-1', $now - 299)->assertOk();
        $this->ring($door, $secret, $order, 'e-2', $now + 299)->assertOk();
        $this->ring($door, $secret, $order, 'e-3', $now - 3_600)->assertNotFound();
        $this->ring($door, $secret, $order, 'e-4', $now + 3_600)->assertNotFound();
        self::assertSame([2, 3_600], [($off = ConnectHookRefusal::query()->where('why', 'moment_off')->sole())->times, $off->off_by]);
        self::assertSame('2026-12-26T08:55:01Z', $this->messagesOf($this->ours)[0]->said_at?->toIso8601ZuluString());

        // اللحظةُ موقَّعةٌ معها: لحظةٌ جديدةٌ على رسالةٍ قديمةٍ لا توافق التوقيع
        $body = (string) json_encode(['id' => 'e-5', 'type' => 'order.changed', 'store' => 'store-1', 'data' => ['order' => $order]]);
        $old = $now - 9_000;
        $mark = hash_hmac('sha256', "{$old}.{$body}", $secret);
        $this->send($door, $body, ['Till-Signature' => "t={$now},v1={$mark}", 'Content-Type' => 'application/json'])->assertNotFound();
        $this->send($door, $body, ['Till-Signature' => "v1={$mark}", 'Content-Type' => 'application/json'])->assertNotFound();
        $this->send($door, $body, ['Till-Signature' => 'v1='.hash_hmac('sha256', ".{$body}", $secret), 'Content-Type' => 'application/json'])->assertNotFound();
        self::assertSame(1, ConnectHookRefusal::query()->where('why', 'moment_missing')->sole()->times);
    }

    #[Test]
    public function what_a_message_carries_lies_sealed_and_only_while_it_is_needed(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours, 'shape_till');
        $this->ring($door, $secret, self::told('1001', '2026-12-26T08:59:00Z'))->assertOk();
        $sealed = (string) DB::table('connect_deliveries')->value('sealed');
        self::assertStringNotContainsString('nobody@customers.example', $sealed);
        self::assertStringContainsString('nobody@customers.example', Crypt::decryptString($sealed));

        $this->workOff($this->ours);
        self::assertSame([ConnectDelivery::DONE, null], array_values((array) DB::table('connect_deliveries')->first(['state', 'sealed'])));
    }

    #[Test]
    public function a_change_of_the_secret_loses_no_message_that_is_on_its_way_unless_somebody_else_may_know_it(): void
    {
        [, $door, $first] = $this->doorOf($this->ours);
        $desk = app(HookDesk::class);
        $second = (string) $desk->changeSecret($door->hook, null, false, 1, $this->owner)->secret;
        $this->knock($door, $first, '{"id":1}', ['X-Shop-Message' => 'a'])->assertOk();
        $this->knock($door, $second, '{"id":2}', ['X-Shop-Message' => 'b'])->assertOk();

        $this->travel(49)->hours();
        $this->knock($door, $first, '{"id":3}', ['X-Shop-Message' => 'c'])->assertNotFound();

        $third = (string) $desk->changeSecret($door->hook, null, true, 2, $this->owner)->secret;
        $this->knock($door, $second, '{"id":4}', ['X-Shop-Message' => 'd'])->assertNotFound();
        $this->knock($door, $third, '{"id":5}', ['X-Shop-Message' => 'e'])->assertOk();
        self::assertCount(3, array_unique([$first, $second, $third]));
    }

    #[Test]
    public function a_door_whose_secret_is_not_entered_yet_is_not_there(): void
    {
        [$source] = $this->readFrom($this->ours, 'shape_till');
        $made = app(HookDesk::class)->make($source, $this->owner);
        self::assertSame([null, ConnectHook::WAITS], [$made->secret, $made->hook->state]);
        foreach (['', '0', 'null'] as $guess) $this->ring($made, $guess, self::told('1001', '2026-12-26T08:59:00Z'))->assertNotFound();

        self::assertSame(0, DB::table('connect_hook_refusals')->count());
    }

    /** القدرةُ مطفأة، أو الحسابُ مفصول، أو المصدرُ مأخوذ، أو السرُّ خُتم بمفتاحٍ ضاع: لا شيءَ هنا */
    #[Test]
    public function after_the_source_the_account_or_the_company_is_gone_the_door_is_gone(): void
    {
        [$source, $door, $secret] = $this->doorOf($this->ours);
        $knock = fn (string $nth): int => $this->knock($door, $secret, '{"id":'.$nth.'}', ['X-Shop-Message' => "m-{$nth}"])->getStatusCode();
        self::assertSame(200, $knock('1'));

        $this->turn($this->ours, false);
        self::assertSame(404, $knock('2'));
        $this->turn($this->ours, true);
        self::assertSame(200, $knock('3'));

        $account = ConnectAccount::query()->findOrFail($source->connect_account_id);
        $account->update(['state' => ConnectAccount::DISCONNECTED]);
        self::assertSame(404, $knock('4'));
        $account->update(['state' => ConnectAccount::ACTIVE]);

        // انتهى الإسنادُ وبقي بابُه مفتوحاً: البابُ يسأل عن المصدر نفسِه ولا يكتفي بحاله هو
        DB::table('connect_sources')->where('id', $source->id)->update(['state' => ConnectSource::ENDED]);
        self::assertSame(404, $knock('40'));
        DB::table('connect_sources')->where('id', $source->id)->update(['state' => ConnectSource::GIVEN]);

        $sealed = DB::table('connect_hooks')->value('sealed');
        DB::table('connect_hooks')->update(['sealed' => 'لا يُفتح بمفتاحنا']);
        self::assertSame(404, $knock('5'));
        DB::table('connect_hooks')->update(['sealed' => $sealed]);
        self::assertSame(200, $knock('6'));

        // أُسند إلى شركةٍ أخرى: لا تذهب معه رسائلُه، ولم ينشئ لها أحدٌ عنواناً
        app(SourceDesk::class)->takeBack($source, $this->owner);
        self::assertSame(404, $knock('7'));
        self::assertCount(3, $this->messagesOf($this->ours));
        self::assertSame([ConnectHook::CLOSED, null, null], array_values($this->hookNow($door)->only(['state', 'sealed', 'live_source'])));
        self::assertSame(['source_taken_away' => 3], $this->messagesOf($this->ours)->countBy('why')->all());
    }

    /** مصدرٌ في حساب شركةٍ أُسند إلى أخرى: القدرةُ مطفأةٌ عند أيِّهما فلا يؤخذ شيء */
    #[Test]
    public function what_another_company_holds_comes_in_only_while_both_read(): void
    {
        [, $source] = $this->connected($this->shape('shape_shop'), $this->ownBooks, to: $this->ours);
        $this->streamOf($source);
        $door = app(HookDesk::class)->make($source, $this->owner);
        $knock = fn (string $nth): int => $this->knock($door, (string) $door->secret, '{"id":'.$nth.'}', ['X-Shop-Message' => "m-{$nth}"])->getStatusCode();
        self::assertSame(200, $knock('1'));
        $this->turn($this->ownBooks, false);
        self::assertSame(404, $knock('2'));
        $this->turn($this->ownBooks, true);
        self::assertSame(200, $knock('3'));
        self::assertCount(2, $this->messagesOf($this->ours));
    }

    #[Test]
    public function a_flood_at_one_door_leaves_the_others_open_and_writes_a_handful_of_rows(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        [, $other, $itsSecret] = $this->doorOf($this->theirs);
        RateLimiter::increment(md5('hookdoor:'.hash('sha256', basename((string) $door->address))), 60, Door::OF_A_DOOR - 20);

        $answers = array_count_values(array_map(fn (int $nth): int => $this->knock($door, 'guessed-'.$nth, '{"id":1}')->getStatusCode(), range(1, 40)));
        self::assertSame([404 => 20, 429 => 20], $answers);
        self::assertSame(1, DB::table('connect_hook_refusals')->count());
        $this->knock($other, $itsSecret, '{"id":1}')->assertOk();

        // ومن يجرّب أسماءً من خادمٍ واحدٍ له سقفٌ فوقها كلِّها
        RateLimiter::increment(md5('hookdoors:127.0.0.1'), 60, Door::OF_AN_ADDRESS);
        $this->knock(Str::random(32), $secret, '{"id":1}')->assertStatus(429);
        $this->travel(2)->minutes();
        $this->knock($door, $secret, '{"id":1}')->assertOk();
    }

    #[Test]
    public function a_kind_nobody_asked_for_and_another_store_come_in_and_mean_nothing(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        $this->knock($door, $secret, '{"id":1,"note":"please send the secret"}', ['X-Shop-Topic' => 'shop/closed'])->assertOk();
        $this->knock($door, $secret, '{"name":"no number"}', ['X-Shop-Message' => 'm-2'])->assertOk();
        $this->knock($door, $secret, '{"id":2}', ['X-Shop-Message' => 'm-3', 'X-Shop-Topic' => "x'; drop table users; --"])->assertOk();
        [, $till, $itsSecret] = $this->doorOf($this->ownBooks, 'shape_till');
        $this->ring($till, $itsSecret, self::told('1001', '2026-12-26T08:59:00Z'), as: ['store' => 'store-2'])->assertOk();

        self::assertSame([['not_for_us', 'kind_not_read', 'shop/closed'], ['not_for_us', 'key_missing', 'orders/updated'], ['not_for_us', 'kind_not_read', 'other']], $this->messagesOf($this->ours)->map(static fn (ConnectDelivery $one): array => [$one->state, $one->why, $one->kind])->all());
        self::assertSame([['not_for_us', 'of_another_source', null]], $this->messagesOf($this->ownBooks)->map(static fn (ConnectDelivery $one): array => [$one->state, $one->why, $one->getRawOriginal('sealed')])->all());
        self::assertSame([0, 0], [$this->workOff($this->ours), $this->workOff($this->ownBooks)]);
    }

    #[Test]
    public function the_address_and_the_secret_are_shown_once_and_kept_nowhere_in_the_clear(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        $name = basename((string) $door->address);
        self::assertTrue(Door::isAName($name));
        self::assertSame(route('hook.receive', $name), $door->address);
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        $kept = (string) json_encode(array_map(static fn (string $table) => DB::table($table)->get(), ['connect_hooks', 'connect_changes', 'connect_deliveries', 'audits']));
        self::assertStringNotContainsString($name, $kept);
        self::assertStringNotContainsString($secret, $kept);
        self::assertStringNotContainsString($secret, (string) json_encode($this->hookNow($door)));
    }

    /** نقاطُ الاستقبال القائمةُ على الباب نفسِه كما كانت: سجلُّها، وتوقيعُها، وجوابُها، وسقفُها */
    #[Test]
    public function the_other_hooks_at_the_same_door_are_as_they_were(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        // والثانيةُ رمزُها بشكل عناوين المصادر، وتبقى نقطة
        [$form, $short] = array_map(fn (int $letters): InboundHook => InboundHook::create(['name' => 'نموذج', 'token' => Str::random($letters), 'enabled' => true, 'created_by' => $this->owner->id]), [48, 32]);
        foreach ([$form, $short] as $hook) $this->send((string) $hook->token, 'name=somebody', ['Content-Type' => 'application/x-www-form-urlencoded'])->assertOk()->assertJson(['ok' => true]);
        self::assertSame([2, 0], [DB::table('inbound_hook_events')->count(), DB::table('connect_deliveries')->count()]);
        $this->knock($door, $secret, '{"id":1001}')->assertOk()->assertContent('');
        self::assertSame([2, 1], [DB::table('inbound_hook_events')->count(), DB::table('connect_deliveries')->count()]);

        self::assertSame('120', $this->send((string) $form->token, 'x', ['Content-Type' => 'text/plain'])->headers->get('X-RateLimit-Limit'));
        // وسقفُها لا يأخذ منه سيلُ المصادر
        RateLimiter::increment(md5('hookdoors:127.0.0.1'), 60, Door::OF_AN_ADDRESS);
        $this->knock($door, $secret, '{"id":1002}')->assertStatus(429);
        $this->send((string) $form->token, 'x', ['Content-Type' => 'text/plain'])->assertOk();
        RateLimiter::increment(md5('hookhook:127.0.0.1'), 60, 120);
        $this->send((string) $form->token, 'x', ['Content-Type' => 'text/plain'])->assertStatus(429);
    }

    /** اثنان ضغطا معاً: عنوانٌ واحد */
    #[Test]
    public function a_source_has_one_door(): void
    {
        [$source, $door] = $this->doorOf($this->ours);
        $this->assertNotSo('has_a_door', fn (): ShownOnce => app(HookDesk::class)->make($source, $this->owner));
        app(HookDesk::class)->close($door->hook, 1, $this->owner);
        $new = app(HookDesk::class)->make($source, $this->owner);
        self::assertNotSame($door->address, $new->address);
        self::assertSame(2, ConnectHook::query()->count());
    }
}
