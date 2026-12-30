<?php

namespace Tests\Feature\Platform;

use App\Models\AlertRule;
use App\Models\AuditEntry;
use App\Models\BankAccount;
use App\Models\HubNotification;
use App\Models\OutboxMessage;
use App\Models\PushToken;
use App\Models\Setting;
use App\Models\User;
use App\Support\Collaboration\NotificationChannels;
use App\Support\Collaboration\QuietHours;
use App\Support\Ops\AlertEngine;
use App\Support\Push\PushProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Support\FakePushProvider;
use Tests\TestCase;

/** **قناةُ كلِّ نوعٍ باختيار صاحبه** (D-046) فوق الجرس، على الويب والجوال. ومن لم يختر فعلى حاله. */
class NotificationChannelsTest extends TestCase
{
    use InteractsWithMobileAuth;

    private FakePushProvider $phone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->phone = new FakePushProvider();
        app()->instance(PushProvider::class, $this->phone);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->hubSetting('notify.tg_token', 'T0K');
        $this->hubSetting('notify.tg_chat', '-100777');
        foreach ([$this->employee, $this->viewer, $this->owner] as $i => $u) {
            PushToken::create(['installation_id' => (string) Str::uuid(), 'user_id' => $u->id, 'platform' => 'ios', 'provider' => 'fcm', 'token' => 'tok-' . $i, 'last_confirmed_at' => now()]);
        }
    }

    private function choose(User $u, array $channels): void
    {
        $this->actingAs($u)->post(route('prefs.update'), ['channels' => $channels])->assertSessionHasNoErrors()->assertRedirect();
        $u->refresh();
    }

    /** @return list<string> */
    private function chats(): array
    {
        $out = [];
        foreach (Http::recorded() as [$req]) $out[] = $req['chat_id'] . '|' . $req['text'];

        return $out;
    }

    public function test_who_chose_nothing_gets_what_today_gives(): void
    {
        $this->employee->update(['notify_prefs' => ['tg' => '4242']]);
        foreach (['assign', 'approval', 'dm', 'mention', 'alert', 'flow', 'digest', 'exec_brief', 'نوعٌ جديد'] as $kind) hub_notify($this->employee->id, $kind, 'نصّ');
        $this->assertCount(9, $this->phone->sent);
        $this->assertSame(0, OutboxMessage::count(), 'ولا رسالةَ تلجرام أو بريد لم تكن تُرسل');
    }

    public function test_a_kind_turned_off_stays_in_the_bell_and_the_urgent_ignores_the_choice(): void
    {
        $this->choose($this->employee, ['mention' => [''], 'alert' => [''], 'security' => ['']]);
        hub_notify($this->employee->id, 'mention', 'أشار إليك');
        hub_notify($this->employee->id, 'error', 'عطلٌ عاديّ', more: ['severity' => 'high']);
        $this->assertCount(0, $this->phone->sent);
        $this->assertSame(2, HubNotification::where('user_id', $this->employee->id)->count(), 'والجرسُ يصله كلُّ شيء');
        hub_notify($this->employee->id, 'assign', 'نوعٌ لم يُمسّ');
        hub_notify($this->employee->id, 'error', 'عطلٌ حرج', more: ['severity' => 'critical']);
        hub_notify($this->employee->id, 'sec', 'دخولٌ غريب');
        $this->assertCount(3, $this->phone->sent);
        $this->assertArrayNotHasKey('security', $this->employee->fresh()->prefs['channels'], 'ما لا يُطفأ لا يُكتب مطفأً');
    }

    public function test_a_chosen_telegram_carries_no_content_and_never_falls_to_the_shared_channel(): void
    {
        $this->employee->update(['notify_prefs' => ['tg' => '4242']]);
        $this->choose($this->employee, ['approval' => ['push', 'tg'], 'alert' => ['push', 'tg']]);
        $n = hub_notify($this->employee->id, 'approval', 'طلبُ صرف 918273 لمورّد');
        $f = hub_notify($this->employee->id, 'flow', 'مسارٌ يسمّي عميلاً');
        $this->artisan('hub:outbox')->assertExitCode(0);
        $this->assertCount(2, $this->chats());
        foreach ($this->chats() as $line) {
            $this->assertStringStartsWith('4242|', $line);
            $this->assertStringNotContainsString('918273', $line);
            $this->assertStringNotContainsString('عميلاً', $line);
        }
        $this->assertStringContainsString('/notifications/' . $n->id . '/go', implode(' ', $this->chats()));
        $this->actingAs($this->viewer)->get('/notifications/' . $n->id . '/go')->assertNotFound();

        // صفَّت رسالتُه ثم أزال معرّفَ محادثته: لا تذهب إلى القناة العامة، ولو كان نوعُها ممّا ترسله المسارات
        hub_notify($this->employee->id, 'flow', 'ثانية');
        $this->employee->update(['notify_prefs' => []]);
        $this->artisan('hub:outbox')->assertExitCode(0);
        $this->assertCount(2, $this->chats());
        $this->assertSame(1, OutboxMessage::where('state', 'skipped')->count());
        $this->assertSame('sent', OutboxMessage::where('notification_id', $f->id)->value('state'));
    }

    public function test_a_rule_goes_to_the_first_reader_who_wants_the_channel_and_a_critical_one_ignores_it(): void
    {
        $second = User::create(['name' => 'مالكٌ ثانٍ', 'email' => 'second@example.test', 'password' => 'Secret!2026x', 'role_id' => $this->owner->role_id, 'status' => User::STATUS_ACTIVE]);
        foreach ([[$this->owner, '11'], [$second, '22']] as [$u, $chat]) $u->update(['notify_prefs' => ['tg' => $chat]]);
        BankAccount::create(['name' => 'صندوق', 'balance' => 1, 'min_bal' => 5]);
        $rule = ['mod' => 'banks', 'field' => 'balance', 'op' => 'أصغر من عمود', 'val' => 'minBal', 'chan' => 'تلجرام', 'every' => 7, 'status' => 'مفعّلة'];
        AlertRule::create(['name' => 'قبل'] + $rule);
        (new AlertEngine())->daily();
        $first = (string) OutboxMessage::where('channel', 'tg')->value('user_id');
        $other = $first === $this->owner->id ? $second : $this->owner;

        $this->choose(User::findOrFail($first), ['rule' => ['push', 'mail']]);
        AlertRule::create(['name' => 'بعد'] + $rule);
        AlertRule::create(['name' => 'حرجة', 'severity' => 'critical'] + $rule);
        (new AlertEngine())->daily();
        $to = OutboxMessage::where('channel', 'tg')->orderBy('created_at')->orderBy('id')->get()->mapWithKeys(fn ($m) => [trim(explode('—', $m->text)[0]) => $m->user_id]);
        $this->assertSame($first, $to['قبل']);
        $this->assertSame($other->id, $to['بعد']);
        $this->assertSame($first, $to['حرجة'], 'الحرجُ لا يُطفئه اختيار');
    }

    public function test_the_screen_changes_only_what_it_shows_and_says_why_a_channel_is_closed(): void
    {
        $page = $this->actingAs($this->employee)->get(route('prefs.edit'))->assertOk()->getContent();
        $this->assertStringContainsString('اكتب معرّفَ محادثتك', $page);
        $this->assertStringNotContainsString('name="channels[digest][]"', $page, 'ما لا يصل إلا المالك لا يُعرض على غيره');
        $this->assertStringContainsString('name="channels[digest][]"', $this->actingAs($this->owner)->get(route('prefs.edit'))->getContent());

        // قناةٌ لا تعمل اليوم لا يفتحها نموذجٌ ولا يمحوها
        $this->choose($this->employee, ['approval' => ['push', 'tg'], 'digest' => ['mail'], 'غريب' => ['tg'], 'dm' => ['push']]);
        $this->assertNull($this->employee->prefs['channels'] ?? null);
        $this->employee->update(['notify_prefs' => ['tg' => '4242']]);
        $this->choose($this->employee, ['approval' => ['tg']]);
        $this->assertSame(['approval' => ['tg']], $this->employee->prefs['channels']);
        $this->employee->update(['notify_prefs' => null]);
        $this->choose($this->employee, ['approval' => ['push'], 'dm' => ['']]);
        $this->assertSame(['push', 'tg'], $this->employee->prefs['channels']['approval']);
        $this->assertSame([], $this->employee->prefs['channels']['dm']);

        // وحفظُ الشاشة بلا القسم لا يمسّه، ولا يمسّه حفظُ الكتم
        $this->actingAs($this->employee)->post(route('prefs.update'), ['mute' => ['react']])->assertRedirect();
        $this->assertSame([], $this->employee->fresh()->prefs['channels']['dm']);
        $this->assertSame(['react'], $this->employee->fresh()->prefs['mute']);
    }

    /** عمليّةٌ طويلة (عاملُ الطابور) كانت تحفظ الكتمَ ما بقيت، فلا ترى ما غيّره صاحبُه */
    public function test_a_long_lived_process_sees_a_mute_changed_after_it_first_read_it(): void
    {
        hub_notify($this->employee->id, 'react', 'أوّل');
        $this->employee->update(['prefs' => ['mute' => ['react']]]);
        hub_notify($this->employee->id, 'react', 'بعد الكتم');
        $this->employee->update(['prefs' => null]);
        hub_notify($this->employee->id, 'react', 'بعد رفعه');
        $this->assertSame(['أوّل', 'بعد رفعه'], HubNotification::where('kind', 'react')->orderBy('created_at')->get()->pluck('text')->sort()->values()->all());

        // وما كتبته عمليّةٌ أخرى يُقرأ بعد دقيقة
        User::whereKey($this->employee->id)->update(['prefs' => json_encode(['mute' => ['react']])]);
        $this->travel(61)->seconds();
        hub_notify($this->employee->id, 'react', 'من عمليّةٍ أخرى');
        $this->assertSame(2, HubNotification::where('kind', 'react')->count());
    }

    public function test_preferences_are_read_once_for_many_notifications(): void
    {
        NotificationChannels::forget();
        $reads = 0;
        DB::listen(function ($q) use (&$reads) { if (str_contains($q->sql, 'notify_prefs')) $reads++; });
        foreach (range(1, 12) as $i) hub_notify($this->employee->id, $i % 2 ? 'react' : 'assign', 'نصّ ' . $i);
        $this->assertSame(1, $reads);
    }

    // ── مركزُ المراسلة ───────────────────────────────────────────────────────

    public function test_quiet_hours_are_set_from_the_messaging_center_by_the_owner_alone(): void
    {
        $body = ['on' => '1', 'from' => 21, 'to' => 6];
        $this->actingAs($this->employee)->post(route('integrations.messaging.quiet'), $body)->assertForbidden();
        $this->actingAs($this->owner)->post(route('integrations.messaging.quiet'), ['on' => '1', 'from' => 9, 'to' => 9])->assertSessionHasErrors('to');
        $this->actingAs($this->owner)->post(route('integrations.messaging.quiet'), ['on' => '1', 'from' => 24, 'to' => 6])->assertSessionHasErrors('from');
        $this->assertFalse(QuietHours::window()['on']);

        $this->actingAs($this->owner)->post(route('integrations.messaging.quiet'), $body)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(['on' => true, 'from' => 21, 'to' => 6], QuietHours::window());
        $this->assertStringContainsString('notify.quiet', (string) AuditEntry::orderByDesc('id')->get()->pluck('name')->implode(' '));
        $page = $this->actingAs($this->owner)->get(route('integrations.messaging'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="on" value="1"\s+checked/', $page);
        $this->assertStringContainsString('<option value="21" selected>21:00</option>', preg_replace('/\s+/', ' ', $page));

        $this->actingAs($this->owner)->post(route('integrations.messaging.quiet'), ['from' => 21, 'to' => 6])->assertRedirect();
        $this->assertFalse(QuietHours::window()['on']);
    }

    // ── الجوال ───────────────────────────────────────────────────────────────

    public function test_the_app_reads_and_changes_the_same_choice_and_an_older_app_does_not_touch_it(): void
    {
        $this->employee->update(['notify_prefs' => ['tg' => '4242']]);
        Setting::updateOrCreate(['key' => 'notify.quiet'], ['value' => ['on' => true, 'from' => 22, 'to' => 7]]);
        Cache::forget('settings:all');
        $h = $this->bearer($this->mobileLogin($this->employee, (string) Str::uuid())['access_token']);

        $notify = $this->getJson('/api/mobile/v1/prefs', $h)->assertOk()->json('data.notify');
        $this->assertSame(['push', 'tg', 'mail'], array_column($notify['channels'], 'key'));
        $this->assertNull($notify['channels'][1]['closed']);
        $this->assertNotContains('digest', array_column($notify['types'], 'key'));
        $byKey = array_column($notify['types'], null, 'key');
        $this->assertSame(['push'], $byKey['approval']['on']);
        $this->assertSame(['push'], $byKey['security']['locked']);
        $this->assertTrue($notify['quiet']['on']);
        $this->assertSame(22, $notify['quiet']['from']);

        $this->putJson('/api/mobile/v1/prefs', ['mute' => ['react']], $h)->assertOk();
        $after = $this->putJson('/api/mobile/v1/prefs', ['channels' => ['approval' => ['push', 'tg'], 'dm' => []]], $h)->assertOk()->json('data.notify');
        $this->assertSame(['react'], $after['mute'], 'جسمٌ بلا `mute` لا يمحو الكتم');
        $this->assertSame(['push', 'tg'], array_column($after['types'], null, 'key')['approval']['on']);

        // تطبيقٌ أقدم: يكتب الكتمَ وحدَه كما كان
        $this->putJson('/api/mobile/v1/prefs', ['mute' => []], $h)->assertOk();
        $prefs = $this->employee->fresh()->prefs;
        $this->assertArrayNotHasKey('mute', $prefs);
        $this->assertSame(['push', 'tg'], $prefs['channels']['approval']);
        $this->assertSame([], $prefs['channels']['dm']);
        $this->putJson('/api/mobile/v1/prefs', ['channels' => 'نصّ'], $h)->assertOk();
        $this->assertSame([], $this->employee->fresh()->prefs['channels']['dm'], 'جسمٌ مكسور لا يغيّر شيئاً');
    }
}
