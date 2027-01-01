<?php

namespace Tests\Feature\Review34;

use App\Models\AccountActivation;
use App\Models\Company;
use App\Models\ContractSigner;
use App\Models\Flow;
use App\Models\OutboxMessage;
use App\Models\OutwardDecision;
use App\Models\SignRequest;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Support\Platform\FlowRunner;
use App\Support\Platform\SchemaCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** ما فُحص ووُجد سليماً: إرسالٌ عاديٌّ من أبوابه الحقيقية */
class OutwardStillSendsTest extends TestCase
{
    use RefreshDatabase;

    private int $code = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2027-01-12 09:00:00');
        Http::fake(fn () => Http::response(['ok' => true], $this->code));
        config(['mail.default' => 'array']);
    }

    private function flow(): Flow
    {
        return Flow::create(['name' => 'مسار', 'module' => 'companies', 'event' => 'created', 'enabled' => true, 'actions' => [['type' => 'mail', 'to_email' => 'partner@outside.test', 'text' => 'شركة'], ['type' => 'tg', 'text' => 'شركة']]]);
    }

    private function states(string $kind): array
    {
        $this->artisan('hub:outbox');

        return OutboxMessage::where('kind', $kind)->orderBy('id')->pluck('state')->all();
    }

    public function test_reset_activation_reminder_and_otp_leave(): void
    {
        $u = User::create(['name' => 'س', 'email' => 'reset@example.test', 'password' => 'Secret!2026x', 'role_id' => $this->employee->role_id, 'status' => 'نشط']);
        $this->post(route('password.email'), ['email' => $u->email]);
        $this->assertSame(['sent'], $this->states('password_reset'));
        $this->actingAs($this->owner);
        AccountActivation::issue($u);
        $this->assertSame(['sent'], $this->states('account_activation'));

        $by = User::create(['name' => 'مغادر', 'email' => 'left@example.test', 'password' => 'Secret!2026x', 'role_id' => $this->employee->role_id, 'status' => 'نشط']);
        $req = SignRequest::create(['title' => 'عقد', 'body' => 'نص', 'pass' => 'x', 'token' => Str::random(48), 'doc_hash' => hash('sha256', 'نص'), 'status' => 'بانتظار التوقيع', 'created_by' => $by->id]);
        $s = ContractSigner::create(['request_id' => $req->id, 'order' => 1, 'role' => 'موقّع', 'name' => 'طرف', 'email' => 'signer@outside.test', 'token' => Str::random(48), 'status' => 'بانتظار التوقيع', 'channel' => 'بريد']);
        auth()->logout();
        DB::table('outward_decisions')->where('subject_type', 'sign_requests')->delete();   // أُرسل قبل السجلّ
        $by->forceFill(['status' => 'موقوف'])->save();
        $by->delete();
        $this->travel(4)->days();
        $this->artisan('hub:automation');
        $this->assertSame(['sent'], $this->states('sign_reminder'));
        $this->assertSame('signer@outside.test', $s->email);
    }

    public function test_a_flow_outlives_its_creator_and_works_before_the_migration(): void
    {
        \App\Support\Platform\Settings::put('notify.tg_token', 'T', 'messaging');
        \App\Support\Platform\Settings::put('notify.tg_chat', '-100', 'messaging');
        $this->actingAs($u = User::create(['name' => 'مالكٌ غادر', 'email' => 'o2@example.test', 'password' => 'Secret!2026x', 'role_id' => $this->owner->role_id, 'status' => 'نشط']));
        $this->flow();
        auth()->logout();
        $u->delete();
        FlowRunner::run('created', 'companies', Company::create(['name_ar' => 'أ']));
        $this->assertSame(['sent', 'sent'], $this->states('flow'));

        Schema::dropColumns('outbox', ['outward_id']);
        Schema::dropColumns('webhook_deliveries', ['outward_id']);
        Schema::drop('outward_decisions');
        SchemaCache::flush();
        FlowRunner::run('created', 'companies', Company::create(['name_ar' => 'ب']));
        $this->assertSame(['sent', 'sent', 'sent', 'sent'], $this->states('flow'));
        $this->actingAs($this->owner)->get(route('integrations.messaging'))->assertOk();
    }

    public function test_a_webhook_retry_leaves_and_the_queries_do_not_explode(): void
    {
        $this->actingAs($this->owner);
        $h = Webhook::create(['name' => 'ن', 'url' => 'https://93.184.216.34/in', 'events' => '*', 'secret' => 's', 'active' => true]);
        auth()->logout();
        $d = WebhookDelivery::create(['webhook_id' => $h->id, 'event' => 'clients.created', 'event_id' => 'e1', 'payload' => '{}', 'state' => 'queued', 'created_at' => now()]);
        $this->code = 503;
        $this->artisan('hub:outbox');
        $this->assertSame('queued', $d->refresh()->state);
        $this->code = 200;
        $this->travel(10)->minutes();
        $this->artisan('hub:outbox');
        $this->assertSame('sent', $d->refresh()->state);

        $f = Flow::create(['name' => 'م', 'module' => 'companies', 'event' => 'created', 'enabled' => true, 'actions' => [['type' => 'mail', 'to_email' => 'p@outside.test', 'text' => 'ش']]]);
        $id = OutwardDecision::where('subject_id', $f->id)->value('id');
        for ($i = 0; $i < 40; $i++) OutboxMessage::create(['kind' => 'flow', 'channel' => 'mail', 'target' => 'p@outside.test', 'text' => 'ش', 'state' => 'queued', 'created_at' => now(), 'outward_id' => $id]);
        DB::enableQueryLog();
        $this->artisan('hub:outbox');
        $q = array_column(DB::getQueryLog(), 'query');
        $mine = count(array_filter($q, fn ($s) => str_contains($s, 'outward_decisions') || str_contains($s, 'from "flows"') || str_contains($s, 'from `flows`')));
        fwrite(STDERR, "\nqueries for 40 messages: " . count($q) . ", of the door: {$mine}\n");
        $this->assertLessThanOrEqual(40 * 3, $mine);
    }
}
