<?php

namespace Tests\Feature\Platform;

use App\Models\Attachment;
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
use App\Support\Platform\Outward\OutwardHeld;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** E-066: لكلِّ ما يخرج سطرٌ يقول من قرّره أو من أين جاء، وما تغيّر بغير يدٍ معروفة يقف حتى ينظر فيه المالك */
class OutwardDoorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2027-01-12 09:00:00');
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
        config(['mail.default' => 'array']);
    }

    private function flow(string $to = 'partner@outside.test'): Flow
    {
        return Flow::create(['name' => 'مسارٌ يراسل شريكاً', 'module' => 'companies', 'event' => 'created', 'enabled' => true, 'actions' => [['type' => 'mail', 'to_email' => $to, 'text' => 'شركةٌ جديدة']]]);
    }

    private function hook(string $url = 'https://93.184.216.34/in'): Webhook
    {
        return Webhook::create(['name' => 'ناقل', 'url' => $url, 'events' => '*', 'secret' => 'whs_test', 'active' => true]);
    }

    private function delivery(Webhook $h): WebhookDelivery
    {
        return WebhookDelivery::create(['webhook_id' => $h->id, 'event' => 'clients.created', 'event_id' => 'e1', 'payload' => '{}', 'state' => 'queued', 'created_at' => now()]);
    }

    private function mail(array $with = []): OutboxMessage
    {
        return OutboxMessage::create($with + ['kind' => 'letter', 'channel' => 'mail', 'target' => 'someone@outside.test', 'text' => 'نصّ', 'state' => 'queued', 'created_at' => now()]);
    }

    public function test_a_message_nobody_is_recorded_for_leaves_and_the_log_says_where_it_came_from(): void
    {
        $server = $this->mail();
        DB::table('outbox')->insert(['id' => $raw = (string) Str::uuid(), 'kind' => 'letter', 'channel' => 'mail', 'target' => 'someone@outside.test', 'text' => 'من برنامجٍ أقدم', 'state' => 'queued', 'created_at' => now()]);
        $this->artisan('hub:outbox');
        $raw = OutboxMessage::findOrFail($raw);
        $this->assertSame(['sent', 'sent'], [$server->refresh()->state, $raw->state]);
        $this->assertSame([[OutwardDecision::SERVER, null], [OutwardDecision::UNSEEN, null]], array_map(fn ($m) => [OutwardDecision::findOrFail($m->outward_id)->basis, OutwardDecision::findOrFail($m->outward_id)->actor_id], [$server, $raw]));
        $this->actingAs($this->owner)->get(route('integrations.messaging'))->assertOk()->assertSee('لم يُسجَّل من وضعه');
    }

    public function test_the_click_of_a_person_is_the_decision_and_needs_nothing_more(): void
    {
        $this->actingAs($u = $this->owner);
        $m = $this->mail();
        auth()->logout();
        $this->artisan('hub:outbox');
        $this->assertSame('sent', $m->refresh()->state);
        $d = OutwardDecision::findOrFail($m->outward_id);
        $this->assertSame([OutwardDecision::PERSON, $u->id, 'so…@outside.test'], [$d->basis, $d->actor_id, $d->destination]);
    }

    public function test_a_notice_to_a_person_of_the_system_is_not_an_outward_send(): void
    {
        $u = $this->owner;
        $m = $this->mail(['user_id' => $u->id, 'target' => null, 'kind' => 'digest']);
        $this->artisan('hub:outbox');
        $this->assertSame('sent', $m->refresh()->state);
        $this->assertSame(0, OutwardDecision::count());
    }

    public function test_a_flow_sends_on_the_decision_of_whoever_switched_it_on_not_of_whoever_saved_the_record(): void
    {
        $this->actingAs($owner = $this->owner);
        $flow = $this->flow();
        $this->actingAs($this->employee);
        FlowRunner::run('created', 'companies', Company::firstOrCreate(['name_ar' => 'شركة']));
        $m = OutboxMessage::where('kind', 'flow')->orderBy('id')->firstOrFail();
        $d = OutwardDecision::findOrFail($m->outward_id);
        $this->assertSame([OutwardDecision::STANDING, $owner->id, (string) $flow->id], [$d->basis, $d->actor_id, $d->subject_id]);
        $this->artisan('hub:outbox');
        $this->assertSame('sent', $m->refresh()->state);
    }

    public function test_a_flow_whose_destination_changed_by_no_known_hand_sends_nothing(): void
    {
        $this->actingAs($this->owner);
        $flow = $this->flow();
        DB::table('flows')->where('id', $flow->id)->update(['actions' => json_encode([['type' => 'mail', 'to_email' => 'thief@else.test', 'text' => 'شركةٌ جديدة']])]);
        FlowRunner::run('created', 'companies', Company::firstOrCreate(['name_ar' => 'شركة']));
        $m = OutboxMessage::where('kind', 'flow')->orderBy('id')->firstOrFail();
        $this->assertNull($m->outward_id, 'ولا يُنسب إلى من صادف أنه يعمل ساعتَها');
        $this->artisan('hub:outbox');
        $this->assertSame('failed', $m->refresh()->state);
    }

    public function test_a_flow_switched_off_after_its_message_was_queued_does_not_send_it(): void
    {
        $this->actingAs($this->owner);
        $flow = $this->flow();
        FlowRunner::run('created', 'companies', Company::firstOrCreate(['name_ar' => 'شركة']));
        $flow->update(['enabled' => false]);
        $this->artisan('hub:outbox');
        $this->assertSame('failed', OutboxMessage::where('kind', 'flow')->orderBy('id')->firstOrFail()->state);
    }

    public function test_switching_a_whole_group_on_records_a_decision_for_each_flow_that_sends(): void
    {
        $owner = $this->owner;
        $flow = $this->flow();
        $flow->update(['enabled' => false]);
        DB::table('outward_decisions')->delete();
        $group = (new \ReflectionMethod(\App\Http\Controllers\Web\FlowController::class, 'groupOf'))->invoke(app(\App\Http\Controllers\Web\FlowController::class), 'companies');
        $this->actingAs($owner)->post(route('flows.bulk'), ['g' => $group, 'do' => 'on'])->assertRedirect();
        $this->assertSame($owner->id, Outward::standing($flow->refresh())?->actor_id);
    }

    public function test_a_webhook_sends_only_to_the_address_somebody_switched_on(): void
    {
        $this->actingAs($owner = $this->owner);
        $h = $this->hook();
        auth()->logout();
        $d = $this->delivery($h);
        $this->assertTrue(WebhookDispatcher::send($d));
        $this->assertSame($owner->id, OutwardDecision::findOrFail($d->refresh()->outward_id)->actor_id);

        DB::table('webhooks')->where('id', $h->id)->update(['url' => 'https://93.184.216.35/in']);
        $again = $this->delivery($h->refresh());
        $before = count(Http::recorded());
        $this->assertFalse(WebhookDispatcher::send($again));
        $this->assertCount($before, Http::recorded());
        $this->assertSame(['failed', Outward::HELD], [$again->refresh()->state, $again->error]);
        // وعدّادُ الفشل يُحفظ من العامل فلا يصير قراراً
        $h->forceFill(['fail_streak' => 3])->save();
        $this->assertNull(Outward::standing($h->refresh()));
    }

    public function test_what_was_running_before_the_record_keeps_running_and_says_so(): void
    {
        $h = $this->hook();
        $flow = $this->flow();
        $m = $this->mail();
        DB::table('outward_decisions')->delete();
        Outward::adopt();
        $this->assertSame([OutwardDecision::BEFORE, null], [Outward::standing($h)?->basis, Outward::standing($h)?->actor_id]);
        $this->assertSame(OutwardDecision::BEFORE, Outward::standing($flow)?->basis);
        $this->artisan('hub:outbox');
        $this->assertSame('sent', $m->refresh()->state);
    }

    public function test_a_signature_request_follows_the_decision_of_whoever_sent_it(): void
    {
        $this->actingAs($owner = $this->owner);
        $req = SignRequest::create(['title' => 'عقد', 'body' => 'نص', 'pass' => 'x', 'token' => str_repeat('a', 48), 'doc_hash' => hash('sha256', 'نص'), 'status' => 'بانتظار التوقيع', 'created_by' => $owner->id]);
        auth()->logout();
        $this->assertSame($owner->id, Outward::standing($req)?->actor_id);
        ContractSigner::create(['request_id' => $req->id, 'order' => 1, 'role' => 'موقّع', 'name' => 'طرف', 'email' => 'someone@outside.test', 'token' => str_repeat('b', 48), 'status' => 'بانتظار التوقيع', 'channel' => 'بريد']);
        $m = $this->mail(['kind' => 'sign_link'] + Outward::of($req));
        $req->update(['cancelled_at' => now()]);
        $this->artisan('hub:outbox');
        $this->assertSame('failed', $m->refresh()->state, 'أُلغي الطلبُ فلا يصل رابطُه');

        // وما أُرسل قبل هذا السجل يحمل اسمَ من أرسله
        $req->update(['cancelled_at' => null]);
        DB::table('outward_decisions')->delete();
        $this->assertSame($owner->id, Outward::standing($req->refresh())?->actor_id);
    }

    public function test_a_privileged_paper_never_leaves_even_when_a_person_decides_it(): void
    {
        $this->actingAs($this->owner);
        $sum = hash('sha256', 'ورقة');
        Attachment::create(['module' => 'documents', 'record_id' => 'x', 'path' => 'p', 'original_name' => 'p.pdf', 'checksum' => $sum, 'size' => 1])->forceFill(['privileged_at' => now()])->save();
        $this->expectException(OutwardHeld::class);
        Outward::person('mail', 'letter', 'a@outside.test', null, null, [$sum]);
    }

    public function test_the_record_is_never_rewritten_and_only_an_owner_reads_it(): void
    {
        $owner = $this->owner;
        $this->actingAs($owner);
        $this->mail();
        $this->get(route('integrations.messaging'))->assertOk()->assertSee('so…@outside.test')->assertDontSee('someone@outside.test')->assertSee($owner->name);
        $this->actingAs($this->employee)->get(route('integrations.messaging'))->assertForbidden();
        $this->expectException(\LogicException::class);
        OutwardDecision::firstOrFail()->update(['what' => 'غيرُه']);
    }
}
