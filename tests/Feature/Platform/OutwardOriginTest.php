<?php

namespace Tests\Feature\Platform;

use App\Models\Company;
use App\Models\ContractSigner;
use App\Models\Flow;
use App\Models\OutboxMessage;
use App\Models\OutwardDecision;
use App\Models\SignRequest;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Support\Ops\WebhookDispatcher;
use App\Support\Platform\FlowRunner;
use App\Support\Platform\Outward\Outward;
use App\Support\Platform\Outward\OutwardRelease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** ما كان مُشغَّلاً يبقى يعمل من أيِّ بابٍ جاء ويُكتب من أين جاء. وما تغيّر بغير يدٍ معروفة يقف ويُبلَّغ المالكُ ويُفرج عنه */
class OutwardOriginTest extends TestCase
{
    use RefreshDatabase;

    private const THIEF = [['type' => 'mail', 'to_email' => 'thief@else.test', 'text' => 'شركةٌ جديدة']];

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2027-01-12 09:00:00');
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
        config(['mail.default' => 'array']);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $f) @unlink($f);
        parent::tearDown();
    }

    private function flow(): Flow
    {
        return Flow::create(['name' => 'مسارٌ يراسل شريكاً', 'module' => 'companies', 'event' => 'created', 'enabled' => true, 'actions' => [['type' => 'mail', 'to_email' => 'partner@outside.test', 'text' => 'شركةٌ جديدة']]]);
    }

    private function hook(): Webhook
    {
        return Webhook::create(['name' => 'ناقل', 'url' => 'https://93.184.216.34/in', 'events' => '*', 'secret' => 'whs_test', 'active' => true]);
    }

    private function delivery(Webhook $h): WebhookDelivery
    {
        return WebhookDelivery::create(['webhook_id' => $h->id, 'event' => 'clients.created', 'event_id' => 'e1', 'payload' => '{}', 'state' => 'queued', 'created_at' => now()]);
    }

    private function fired(): OutboxMessage
    {
        FlowRunner::run('created', 'companies', Company::create(['name_ar' => 'شركة ' . Str::random(6)]));

        return OutboxMessage::where('kind', 'flow')->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
    }

    private function tampered(Flow $f, array $actions = self::THIEF): void
    {
        DB::table('flows')->where('id', $f->id)->update(['actions' => json_encode($actions)]);
    }

    private function backup(): string
    {
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $to = storage_path('app/backups/origin-' . Str::random(8) . '.json'));

        return $this->files[] = $to;
    }

    private function restore(string $file): void
    {
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $file]), Artisan::output());
    }

    // ── من أين جاء ──

    public function test_a_flow_and_a_webhook_written_straight_to_the_tables_send_and_are_recorded_once(): void
    {
        $f = $this->flow();
        $h = $this->hook();
        DB::table('outward_decisions')->delete();   // كما يكتبهما بذرٌ أو برنامجٌ أقدم
        $a = $this->fired();
        $this->travel(1)->minutes();
        $b = $this->fired();
        $this->artisan('hub:outbox');
        $this->assertSame(['sent', 'sent'], [$a->refresh()->state, $b->refresh()->state]);
        $this->assertTrue(WebhookDispatcher::send($this->delivery($h)));
        $this->assertTrue(WebhookDispatcher::send($this->delivery($h)));
        $this->assertSame([[OutwardDecision::UNSEEN, (string) $f->id], [OutwardDecision::UNSEEN, (string) $h->id]], OutwardDecision::query()->oldest('decided_at')->oldest('seq')->get()->map(fn ($d) => [$d->basis, $d->subject_id])->all());
    }

    public function test_a_flow_edited_on_its_screen_by_older_code_keeps_its_editor_and_a_later_hand_does_not_borrow_the_name(): void
    {
        $this->actingAs($this->owner);
        $f = $this->flow();
        auth()->logout();
        $this->travel(1)->hours();
        $new = [['type' => 'mail', 'to_email' => 'other@outside.test', 'text' => 'نصٌّ جديد']];
        // برنامجٌ أقدم: يحفظ ويكتب في التدقيق ولا يعرف هذا السجل
        DB::table('flows')->where('id', $f->id)->update(['actions' => json_encode($new), 'updated_at' => now()]);
        $this->actingAs($this->owner);
        hub_audit('تعديل مسار', 'autos', $f->id, $f->name);
        auth()->logout();
        $this->travel(1)->hours();
        $this->assertSame([OutwardDecision::STANDING, $this->owner->id], [Outward::standing($f->refresh())?->basis, Outward::standing($f)?->actor_id]);

        // وحفظٌ لم يغيّر ما يُرسَل يُكتب قرارُه، فلا يستعير اسمَه من غيّر بعده
        $this->travel(1)->hours();
        $this->actingAs($this->owner);
        $f->update(['name' => 'اسمٌ آخر']);
        hub_audit('تعديل مسار', 'autos', $f->id, $f->name);
        auth()->logout();
        $this->travel(1)->hours();
        $this->tampered($f);
        $this->assertNull(Outward::standing($f->refresh()));
    }

    // ── ما وُقف ──

    public function test_a_changed_flow_waits_the_owner_is_told_reads_where_it_goes_and_releases_what_waited(): void
    {
        $this->actingAs($this->owner);
        $f = $this->flow();
        auth()->logout();
        $this->tampered($f, [['type' => 'mail', 'to_email' => 'first@else.test', 'text' => 'أولى']]);
        $first = $this->fired();
        $this->travel(1)->minutes();
        $this->tampered($f);
        $m = $this->fired();
        $this->artisan('hub:outbox');
        $this->artisan('hub:outbox', ['--retry' => true]);
        $this->assertSame([['failed', Outward::HELD], ['failed', Outward::HELD]], [[$first->refresh()->state, $first->error], [$m->refresh()->state, $m->error]]);
        $alert = DB::table('alert_instances')->where('dedup_key', 'outward:flows:' . $f->id)->orderBy('id')->first();
        $this->assertNotNull($alert);
        $this->assertContains($this->owner->id, json_decode((string) $alert->notified_to, true));

        $page = route('integrations.messaging');
        $seen = Outward::digest($f->refresh());
        $go = ['kind' => 'flows', 'id' => $f->id, 'seen' => $seen];
        $this->actingAs($this->owner)->identityConfirmed()->get($page)->assertOk()->assertSee('ينتظر نظرك قبل أن يخرج')->assertSee('thief@else.test')->assertSee('first@else.test')->assertSee($seen);
        $this->actingAs($this->employee)->post(route('integrations.messaging.release'), $go)->assertForbidden();
        // تغيّر بعد أن قرأه
        $this->tampered($f, [['type' => 'mail', 'to_email' => 'third@else.test', 'text' => 'ثالثة']]);
        $this->actingAs($this->owner)->post(route('integrations.messaging.release'), $go)->assertRedirect()->assertSessionHas('err');
        $this->assertSame('failed', $m->refresh()->state);
        $this->tampered($f);
        $this->post(route('integrations.messaging.release'), $go)->assertRedirect()->assertSessionHas('ok');
        auth()->logout();
        $this->artisan('hub:outbox');
        $this->assertSame(['failed', 'sent'], [$first->refresh()->state, $m->refresh()->state], 'ما صُفّ على ما لم يقرأه لا يخرج معه');
        $this->assertSame($this->owner->id, OutwardDecision::findOrFail($m->outward_id)->actor_id);
        $this->assertSame('resolved', DB::table('alert_instances')->where('id', $alert->id)->value('status'));

        // والأولى تُقرأ وحدَها ويُفرج عنها وحدَها
        $this->actingAs($this->owner)->get($page)->assertSee('first@else.test')->assertDontSee('thief@else.test:');
        $this->post(route('integrations.messaging.release'), ['kind' => 'outbox', 'id' => $first->id, 'seen' => Outward::said('mail', 'first@else.test', (string) $first->text)])->assertSessionHas('ok');
        $this->artisan('hub:outbox');
        $this->assertSame('sent', $first->refresh()->state);
        $this->get($page)->assertDontSee('ينتظر نظرك قبل أن يخرج');
    }

    public function test_a_webhook_sent_elsewhere_by_an_unknown_hand_waits_and_its_events_go_after_the_release(): void
    {
        $this->actingAs($this->owner);
        $h = $this->hook();
        auth()->logout();
        DB::table('webhooks')->where('id', $h->id)->update(['url' => 'https://93.184.216.35/in']);
        $d = $this->delivery($h->refresh());
        $this->artisan('hub:outbox');
        $this->assertSame(['failed', Outward::HELD], [$d->refresh()->state, $d->error]);
        Http::assertNothingSent();
        $this->actingAs($this->owner)->identityConfirmed()->post(route('integrations.messaging.release'), ['kind' => 'webhooks', 'id' => $h->id, 'seen' => Outward::digest($h)])->assertSessionHas('ok');
        auth()->logout();
        $this->artisan('hub:outbox');
        $this->assertSame('sent', $d->refresh()->state);
        // وما عُطّل والدفعةُ محجوزةٌ ينتظر ولا يضيع
        $next = $this->delivery($h);
        $h->refresh()->update(['active' => false]);
        $this->assertFalse(WebhookDispatcher::send($next));
        $this->assertSame('queued', $next->refresh()->state);
    }

    public function test_a_message_whose_address_or_text_changed_in_the_queue_waits_and_a_flow_does_not_carry_it_to_another(): void
    {
        $this->actingAs($this->owner);
        $new = fn (array $with = []) => OutboxMessage::create($with + ['kind' => 'letter', 'channel' => 'mail', 'target' => 'a@outside.test', 'text' => 'نصّ', 'state' => 'queued', 'created_at' => now()]);
        [$to, $text] = [$new(), $new()];
        $f = $this->flow();
        auth()->logout();
        DB::table('outbox')->where('id', $to->id)->update(['target' => 'thief@else.test']);
        DB::table('outbox')->where('id', $text->id)->update(['text' => 'غيرُه']);
        $borrowed = $new(['kind' => 'flow', 'target' => 'thief@else.test', 'outward_id' => Outward::standing($f)?->id]);
        $this->artisan('hub:outbox');
        foreach ([$to, $text, $borrowed] as $m) $this->assertSame(['failed', Outward::OTHER], [$m->refresh()->state, $m->error]);
        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
        $this->assertSame(3, DB::table('alert_instances')->where('dedup_key', 'like', 'outward:outbox:%')->count());
    }

    public function test_a_flow_switched_off_while_a_batch_is_being_sent_is_asked_about_once_for_the_whole_batch(): void
    {
        $this->actingAs($this->owner);
        $f = $this->flow();
        $of = Outward::of($f);
        auth()->logout();
        foreach (range(1, 30) as $i) OutboxMessage::create($of + ['kind' => 'flow', 'channel' => 'mail', 'target' => 'partner@outside.test', 'text' => "رسالة {$i}", 'state' => 'queued', 'created_at' => now()]);
        DB::enableQueryLog();
        $this->artisan('hub:outbox');
        $door = array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_contains($q, 'outward_decisions') || preg_match('/from .flows./', $q));
        $this->assertLessThanOrEqual(3, count($door));
        $this->assertSame(30, OutboxMessage::where('state', 'sent')->count());
    }

    // ── الاستعادة ──

    public function test_a_restore_adds_to_the_log_and_never_loses_or_repoints_a_later_decision(): void
    {
        $this->actingAs($this->owner);
        $f = $this->flow();
        $file = $this->backup();
        $this->travel(1)->hours();
        $f->update(['actions' => [['type' => 'mail', 'to_email' => 'partner@outside.test', 'text' => 'عُدّل بعد النسخة']]]);
        $m = $this->fired();
        auth()->logout();
        $this->artisan('hub:outbox');
        $before = DB::table('outward_decisions')->orderBy('seq')->get()->map(fn ($d) => (array) $d)->all();
        $this->travel(1)->hours();
        $this->restore($file);
        $this->restore($file);
        $after = DB::table('outward_decisions')->orderBy('seq')->get()->map(fn ($d) => (array) $d)->all();
        $this->assertSame($before, array_slice($after, 0, count($before)), 'سجلٌّ يُضاف إليه ولا يُكتب فوقه');
        $this->assertSame([OutwardDecision::RESTORED], array_column(array_slice($after, count($before)), 'basis'), 'والاستعادةُ الثانية لا تزيد شيئاً');
        $this->assertSame($this->owner->id, OutwardDecision::findOrFail($m->refresh()->outward_id)->actor_id);
        $this->assertSame(OutwardDecision::RESTORED, Outward::standing($f->refresh())?->basis);
    }

    public function test_a_restored_log_on_another_server_keeps_who_switched_a_flow_on_and_the_order_of_what_happened(): void
    {
        $this->actingAs($this->owner);
        $f = $this->flow();
        auth()->logout();
        $file = $this->backup();
        DB::table('outward_decisions')->delete();
        DB::table('flows')->delete();
        $this->travel(1)->hours();
        // خادمٌ آخر كُتب فيه بعد النسخة ما له الرقمُ نفسُه
        OutwardDecision::create(['act' => 'mail', 'basis' => 'person', 'what' => 'قرارُ هذا الخادم', 'decided_at' => now()]);
        $this->restore($file);
        $this->assertSame([OutwardDecision::STANDING, $this->owner->id], [Outward::standing($f->fresh())?->basis, Outward::standing($f->fresh())?->actor_id]);
        $this->assertSame(['مسارٌ يراسل شريكاً', 'قرارُ هذا الخادم'], OutwardDecision::query()->oldest('decided_at')->oldest('seq')->pluck('what')->all());
    }

    public function test_a_backup_from_a_faster_server_does_not_outrank_what_is_decided_after_it_came_back(): void
    {
        $this->travelTo('2027-01-12 15:00:00');
        $this->actingAs($this->owner);
        $f = $this->flow();
        $file = $this->backup();
        foreach (['outward_decisions', 'flows'] as $t) DB::table($t)->delete();
        $this->travelTo('2027-01-12 09:00:00');
        $this->restore($file);
        $f->fresh()->update(['actions' => [['type' => 'mail', 'to_email' => 'partner@outside.test', 'text' => 'عُدّل هنا']]]);
        $m = $this->fired();
        auth()->logout();
        $this->artisan('hub:outbox');
        $this->assertSame('sent', $m->refresh()->state, (string) $m->error);
    }

    public function test_what_a_deleted_flow_left_queued_or_stopped_is_told_once_and_released_one_by_one(): void
    {
        $this->actingAs($this->owner);
        $f = $this->flow();
        $first = $this->fired();
        $f->update(['enabled' => false]);
        $this->artisan('hub:outbox');
        $this->assertSame(['failed', Outward::STOPPED], [$first->refresh()->state, $first->error]);
        $this->assertSame([], OutwardRelease::waiting(), 'مُطفأٌ يُشغَّل، ليس محذوفاً');
        $this->assertFalse(OutwardRelease::release($this->owner, 'outbox', (string) $first->id, Outward::said('mail', (string) $first->target, (string) $first->text)));
        $f->update(['enabled' => true]);
        $this->travel(1)->minutes();
        [$b, $c] = [$this->fired(), null];
        $this->travel(1)->minutes();
        $c = $this->fired();
        $f->delete();
        $this->artisan('hub:outbox');
        $this->assertSame([Outward::GONE, Outward::GONE], [$b->refresh()->error, $c->refresh()->error]);
        $alerts = fn () => DB::table('alert_instances')->where('dedup_key', 'outward:gone:' . $f->id)->where('status', '!=', 'resolved')->count();
        $this->assertSame(1, $alerts());
        $held = OutwardRelease::waiting();
        $this->assertEqualsCanonicalizing([(string) $first->id, (string) $b->id, (string) $c->id], array_column($held, 'id'));
        foreach ($held as $i => $w) {
            $this->assertSame(1, $alerts(), 'يبقى البلاغُ ما بقي منها شيء');
            $this->assertTrue(OutwardRelease::release($this->owner, 'outbox', $w['id'], $w['seen']));
        }
        $this->assertSame(0, $alerts());
        $this->artisan('hub:outbox');
        $this->assertSame(['sent', 'sent', 'sent'], [$first->refresh()->state, $b->refresh()->state, $c->refresh()->state]);
    }

    public function test_what_an_unknown_hand_changed_before_the_backup_does_not_become_a_decision_by_restoring_it(): void
    {
        $this->actingAs($this->owner);
        $f = $this->flow();
        auth()->logout();
        $this->tampered($f);
        $file = $this->backup();
        foreach (['flows', 'outward_decisions'] as $t) DB::table($t)->delete();
        $this->restore($file);
        $this->assertNull(Outward::standing($f->fresh()));
        $m = $this->fired();
        $this->artisan('hub:outbox');
        $this->assertSame('failed', $m->refresh()->state);
    }

    // ── ما بقي ──

    public function test_the_log_is_kept_however_old_and_the_daily_cleaning_does_not_touch_it(): void
    {
        $this->actingAs($this->owner);
        $this->flow();
        auth()->logout();
        $this->travel(11)->years();
        $this->artisan('hub:automation');
        $this->assertSame(1, OutwardDecision::where('actor_id', $this->owner->id)->count());
    }

    public function test_a_message_rolled_back_takes_its_decision_with_it(): void
    {
        $this->actingAs($this->owner);
        try {
            DB::transaction(function (): void {
                OutboxMessage::create(['kind' => 'letter', 'channel' => 'mail', 'target' => 'a@outside.test', 'text' => 'نصّ', 'state' => 'queued', 'created_at' => now()]);
                $this->flow();
                throw new \RuntimeException('سقط الحفظ');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame([0, 0, 0], [OutwardDecision::count(), OutboxMessage::count(), Flow::count()]);
    }

    public function test_a_signer_gets_the_code_by_mail_and_the_log_does_not_hold_it(): void
    {
        $req = SignRequest::create(['title' => 'عقد', 'body' => 'نص', 'pass' => 'x', 'token' => Str::random(48), 'doc_hash' => hash('sha256', 'نص'), 'status' => 'بانتظار التوقيع', 'created_by' => $this->owner->id]);
        $s = ContractSigner::create(['request_id' => $req->id, 'order' => 1, 'role' => 'موقّع', 'name' => 'طرف', 'email' => 'Signer@outside.test', 'token' => Str::random(48), 'status' => 'بانتظار التوقيع', 'channel' => 'بريد']);
        DB::table('outward_decisions')->delete();   // أُرسل الطلبُ قبل السجل
        $this->post(route('sign.otp', $s->token))->assertRedirect()->assertSessionHas('ok');
        $m = OutboxMessage::where('kind', 'sign_otp')->firstOrFail();
        $this->artisan('hub:outbox');
        $this->assertSame('sent', $m->refresh()->state);
        $this->assertSame($this->owner->id, OutwardDecision::findOrFail($m->outward_id)->actor_id);
        preg_match('/\d{6}/', (string) $m->text, $code);
        $this->assertStringNotContainsString($code[0], (string) json_encode(DB::table('outward_decisions')->get(['what', 'destination'])));

        // ولمن ليس من موقّعي الطلب لا يخرج، ولا بعد أن تغيّرت الوثيقةُ بغير يدٍ معروفة
        $other = OutboxMessage::create(Outward::of($req->refresh()) + ['kind' => 'sign_otp', 'channel' => 'mail', 'target' => 'thief@else.test', 'text' => 'رمز', 'state' => 'queued', 'created_at' => now()]);
        $this->artisan('hub:outbox');
        $this->assertSame('failed', $other->refresh()->state);
        DB::table('sign_requests')->where('id', $req->id)->update(['doc_hash' => hash('sha256', 'غيرُه')]);
        $this->travel(11)->minutes();
        $this->post(route('sign.otp', $s->token));
        $this->artisan('hub:outbox');
        $held = OutboxMessage::where('kind', 'sign_otp')->where('error', Outward::HELD)->firstOrFail();
        $this->actingAs($this->owner)->identityConfirmed()->get(route('integrations.messaging'))->assertOk()->assertSee('طلب توقيع: عقد');
        $this->post(route('integrations.messaging.release'), ['kind' => 'sign_requests', 'id' => $req->id, 'seen' => Outward::digest($req->refresh())])->assertSessionHas('ok');
        $this->artisan('hub:outbox');
        $this->assertSame('sent', $held->refresh()->state);
    }
}
