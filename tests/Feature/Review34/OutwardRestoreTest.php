<?php

namespace Tests\Feature\Review34;

use App\Models\Company;
use App\Models\Flow;
use App\Models\OutboxMessage;
use App\Models\OutwardDecision;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Support\Ops\WebhookDispatcher;
use App\Support\Platform\FlowRunner;
use App\Support\Platform\Outward\Outward;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** مراجعة الدفعة ٣٢: إرسالٌ كان يعمل يجب أن يبقى يعمل */
class OutwardRestoreTest extends TestCase
{
    use RefreshDatabase;

    private string $file = '';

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
        if ($this->file !== '') @unlink($this->file);
        parent::tearDown();
    }

    private function flow(string $to = 'partner@outside.test'): Flow
    {
        return Flow::create(['name' => 'مسارٌ يراسل شريكاً', 'module' => 'companies', 'event' => 'created', 'enabled' => true, 'actions' => [['type' => 'mail', 'to_email' => $to, 'text' => 'شركةٌ جديدة']]]);
    }

    private function hook(): Webhook
    {
        return Webhook::create(['name' => 'ناقل', 'url' => 'https://93.184.216.34/in', 'events' => '*', 'secret' => 'whs_test', 'active' => true]);
    }

    private function delivery(Webhook $h): WebhookDelivery
    {
        return WebhookDelivery::create(['webhook_id' => $h->id, 'event' => 'clients.created', 'event_id' => 'e1', 'payload' => '{}', 'state' => 'queued', 'created_at' => now()]);
    }

    /** @param bool $before نسخةٌ أُخذت قبل هذه الدفعة: لا جدولَ قراراتٍ فيها */
    private function backup(bool $before): void
    {
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        $db = json_decode((string) file_get_contents($files[0]), true);
        @unlink($files[0]);
        if ($before) {
            unset($db['_tables']['outward_decisions']);
            if (isset($db['_meta']['tables'])) $db['_meta']['tables'] = array_values(array_diff($db['_meta']['tables'], ['outward_decisions']));
        }
        file_put_contents($this->file = storage_path('app/backups/r34-' . Str::random(8) . '.json'), json_encode($db, JSON_UNESCAPED_UNICODE));
    }

    private function restore(): void
    {
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $this->file]), Artisan::output());
    }

    private function sends(Flow $f): string
    {
        FlowRunner::run('created', 'companies', Company::create(['name_ar' => 'شركة ' . Str::random(5)]));
        $this->artisan('hub:outbox');

        return (string) OutboxMessage::where('kind', 'flow')->orderByDesc('id')->firstOrFail()->state;
    }

    public function test_a_backup_from_before_the_upgrade_on_a_new_server_keeps_flows_and_webhooks_sending(): void
    {
        $f = $this->flow();
        $h = $this->hook();
        $this->assertSame('sent', $this->sends($f));
        $this->backup(true);
        // خادمٌ جديد: الهجرةُ جرت على قاعدةٍ فارغة ثم أُعيدت النسخة
        foreach (['flows', 'webhooks', 'outward_decisions', 'outbox'] as $t) DB::table($t)->delete();
        $this->restore();
        $this->assertTrue((bool) $f->fresh()->enabled);
        $got = ['flow' => $this->sends($f->fresh()), 'webhook' => WebhookDispatcher::send($this->delivery($h->fresh()))];
        $this->assertSame(['flow' => 'sent', 'webhook' => true], $got, 'سببُه: ' . OutboxMessage::where('kind', 'flow')->orderByDesc('id')->value('error') . ' | ' . WebhookDelivery::orderByDesc('created_at')->value('error'));
    }

    public function test_a_new_backup_restored_after_a_flow_and_a_webhook_were_edited_keeps_them_sending(): void
    {
        $this->actingAs($this->owner);
        $f = $this->flow();
        $h = $this->hook();
        $this->backup(false);
        $f->update(['actions' => [['type' => 'mail', 'to_email' => 'partner@outside.test', 'text' => 'نصٌّ عُدّل بعد النسخة']]]);
        $h->update(['events' => 'clients.*']);
        auth()->logout();
        $this->restore();
        $this->assertSame('شركةٌ جديدة', $f->fresh()->actions[0]['text']);
        $got = ['flow' => $this->sends($f->fresh()), 'webhook' => WebhookDispatcher::send($this->delivery($h->fresh()))];
        $this->assertSame(['flow' => 'sent', 'webhook' => true], $got, 'سببُه: ' . OutboxMessage::where('kind', 'flow')->orderByDesc('id')->value('error') . ' | ' . WebhookDelivery::orderByDesc('created_at')->value('error'));
    }

    public function test_a_webhook_edited_by_its_owner_while_the_worker_holds_the_batch_does_not_lose_the_delivery(): void
    {
        $this->actingAs($this->owner);
        $h = $this->hook();
        $d = WebhookDelivery::with('webhook')->findOrFail($this->delivery($h)->id);   // كما يحمله العاملُ دفعةً واحدة
        $h->update(['events' => 'clients.*']);
        auth()->logout();
        WebhookDispatcher::send($d);
        $this->assertNotSame('failed', $d->refresh()->state, (string) $d->error);
    }

    public function test_whoever_switches_a_flow_back_on_is_the_one_recorded(): void
    {
        $f = $this->flow();
        DB::table('outward_decisions')->delete();
        Outward::adopt();
        $this->actingAs($this->owner);
        $f->refresh()->update(['enabled' => false]);
        $f->update(['enabled' => true]);
        $this->assertSame($this->owner->id, Outward::standing($f->refresh())?->actor_id);
    }

    public function test_a_decision_for_one_address_does_not_carry_a_message_to_another(): void
    {
        $this->actingAs($this->owner);
        $m = OutboxMessage::create(['kind' => 'letter', 'channel' => 'mail', 'target' => 'a@outside.test', 'text' => 'نصّ', 'state' => 'queued', 'created_at' => now()]);
        auth()->logout();
        $other = OutboxMessage::create(['kind' => 'letter', 'channel' => 'mail', 'target' => 'thief@else.test', 'text' => 'غيرُه', 'state' => 'queued', 'created_at' => now(), 'outward_id' => $m->outward_id]);
        $this->artisan('hub:outbox');
        $this->assertSame(['sent', 'failed'], [$m->refresh()->state, $other->refresh()->state]);
    }

    public function test_a_restored_log_of_another_server_does_not_rewrite_the_decisions_written_here(): void
    {
        $this->actingAs($this->owner);
        $this->flow();
        $this->backup(false);
        $id = (int) DB::table('outward_decisions')->min('id');
        DB::table('outward_decisions')->delete();
        DB::table('flows')->delete();
        DB::table('outward_decisions')->insert(['id' => $id, 'act' => 'mail', 'basis' => 'person', 'what' => 'قرارُ هذا الخادم', 'decided_at' => now()]);
        $this->restore();
        $this->assertSame(1, OutwardDecision::where('what', 'قرارُ هذا الخادم')->count());
    }
}
