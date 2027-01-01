<?php

namespace Tests\Feature\Review34;

use App\Models\Company;
use App\Models\Flow;
use App\Models\OutboxMessage;
use App\Models\OutwardDecision;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Support\Platform\FlowRunner;
use App\Support\Platform\Outward\Outward;
use App\Support\Platform\Outward\OutwardRelease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** النظرةُ الثانية: لا يقف إرسالٌ عاديٌّ إلى الأبد، وما وُقف يُرى ويُفرج عنه */
class SecondLookOutwardTest extends TestCase
{
    use RefreshDatabase;

    private const MAIL = ['type' => 'mail', 'to_email' => 'partner@outside.test', 'text' => 'شركةٌ جديدة'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2027-01-12 09:00:00');
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
        config(['mail.default' => 'array']);
    }

    private function flow(): Flow
    {
        return Flow::create(['name' => 'مسار', 'module' => 'companies', 'event' => 'created', 'enabled' => true, 'actions' => [self::MAIL]]);
    }

    private function hook(): Webhook
    {
        return Webhook::create(['name' => 'ناقل', 'url' => 'https://93.184.216.34/in', 'events' => '*', 'secret' => 's', 'active' => true]);
    }

    private function queued(): OutboxMessage
    {
        $was = OutboxMessage::pluck('id')->all();
        FlowRunner::run('created', 'companies', Company::create(['name_ar' => 'شركة ' . Str::random(6)]));

        return OutboxMessage::where('kind', 'flow')->whereNotIn('id', $was)->firstOrFail();
    }

    private function backup(): string
    {
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $to = storage_path('app/backups/r34-' . Str::random(8) . '.json'));

        return $to;
    }

    public function test_a_clock_set_back_or_a_backup_from_a_faster_clock_does_not_hold_the_owners_edit(): void
    {
        $this->travelTo('2027-01-12 10:00:00');   // ساعةُ الخادم (أو خادمُ النسخة) سابقةٌ بساعة، ثم صُحّحت
        $this->actingAs($this->owner);
        $h = $this->hook();
        $this->travelTo('2027-01-12 09:05:00');
        $h->update(['url' => 'https://93.184.216.35/in']);
        auth()->logout();
        $d = WebhookDelivery::create(['webhook_id' => $h->id, 'event' => 'clients.created', 'event_id' => 'e', 'payload' => '{}', 'state' => 'queued', 'created_at' => now()]);
        $this->artisan('hub:outbox');
        $before = $d->refresh()->state;
        if ($before !== 'sent') {
            OutwardRelease::release($this->owner, 'webhooks', (string) $h->id, Outward::digest($h->fresh()));
            $this->artisan('hub:outbox');
        }
        $this->assertSame(['قبل الإفراج' => 'sent', 'بعد الإفراج' => 'sent'], ['قبل الإفراج' => $before, 'بعد الإفراج' => $d->refresh()->state], (string) $d->error);
    }

    public function test_a_message_of_a_flow_deleted_after_it_was_queued_can_be_seen_and_released(): void
    {
        $this->actingAs($this->owner);
        $f = $this->flow();
        $m = $this->queued();
        $f->delete();
        $this->artisan('hub:outbox');
        $this->artisan('hub:outbox', ['--retry' => true]);
        $this->assertTrue($m->refresh()->state === 'sent' || in_array((string) $m->id, array_column(OutwardRelease::waiting(), 'id'), true), (string) $m->error);
    }

    public function test_every_way_a_flow_and_a_webhook_come_in_keeps_sending(): void
    {
        $said = [];
        $row = fn (string $id) => ['id' => $id, 'name' => "م{$id}", 'module' => 'companies', 'event' => 'created', 'enabled' => 1, 'actions' => json_encode([self::MAIL]), 'created_at' => now(), 'updated_at' => now()];
        $ways = [
            'console' => fn () => $this->flow(),
            'raw' => function () use ($row) { DB::table('flows')->insert($row($id = (string) Str::uuid())); return Flow::find($id); },
            'defaults' => fn () => Flow::create(['name' => 'بلا مفتاح', 'module' => 'companies', 'event' => 'created', 'actions' => [self::MAIL]])->fresh(),
            'off then on by mass update' => function () { $f = $this->flow(); Flow::whereKey($f->id)->update(['enabled' => false]); Flow::whereKey($f->id)->update(['enabled' => true]); return $f->fresh(); },
            'edited twice in a second' => function () { $f = $this->flow(); $f->update(['actions' => [['text' => 'ب'] + self::MAIL]]); $f->update(['actions' => [self::MAIL]]); return $f->fresh(); },
        ];
        foreach ($ways as $k => $make) {
            $f = $make();
            if ($k === 'defaults' && ! $f->enabled) { $f->delete(); continue; }
            $m = $this->queued();
            $this->artisan('hub:outbox');
            $said[$k] = $m->refresh()->state;
            DB::table('flows')->where('id', $f->id)->delete();
        }
        $this->assertSame(['sent'], array_values(array_unique($said)), json_encode($said));

        $h = $this->hook();
        DB::table('outward_decisions')->delete();
        $d = WebhookDelivery::create(['webhook_id' => $h->id, 'event' => 'clients.created', 'event_id' => 'e', 'payload' => '{}', 'state' => 'queued', 'created_at' => now()]);
        $this->artisan('hub:outbox');
        $this->assertSame('sent', $d->refresh()->state);
    }

    public function test_the_release_rolled_back_and_put_again_keeps_sending(): void
    {
        $this->actingAs($this->owner);
        $f = $this->flow();
        auth()->logout();
        $m = $this->queued();
        $this->travel(1)->hours();
        // الشيفرةُ القديمةُ والجداولُ باقية: تعدّل ولا تعرف السجل، وتصفّ بلا قرار
        DB::table('flows')->where('id', $f->id)->update(['name' => 'اسم', 'updated_at' => now()]);
        DB::table('outbox')->insert(['id' => $old = (string) Str::uuid(), 'kind' => 'flow', 'channel' => 'mail', 'target' => 'partner@outside.test', 'text' => 'من القديمة', 'state' => 'queued', 'created_at' => now()]);
        $this->artisan('hub:outbox');
        $this->assertSame(['sent', 'sent'], [$m->refresh()->state, OutboxMessage::find($old)->state]);
    }

    public function test_a_full_restore_with_truncate_keeps_the_log_and_the_references(): void
    {
        $this->actingAs($this->owner);
        $f = $this->flow();
        $file = $this->backup();
        $this->travel(1)->hours();
        $f->update(['actions' => [['text' => 'بعدها'] + self::MAIL]]);
        $m = $this->queued();
        auth()->logout();
        $this->artisan('hub:outbox');
        $ref = (string) $m->refresh()->outward_id;
        $n = OutwardDecision::count();
        $code = Artisan::call('hub:import', ['file' => $file, '--truncate' => true]);
        @unlink($file);
        $this->assertSame(0, $code, Artisan::output());
        $this->assertNotNull(OutwardDecision::find($ref), 'رسالةٌ خرجت وضاع قرارُها');
        $this->assertGreaterThanOrEqual($n, OutwardDecision::count());
        $new = $this->queued();
        $this->artisan('hub:outbox');
        $this->assertSame('sent', $new->refresh()->state);
    }

    public function test_the_tables_taken_down_and_up_again_keep_sending_what_was_edited_between(): void
    {
        if (DB::getDriverName() !== 'sqlite') $this->markTestSkipped('تغييرُ الجداول في MySQL يحفظ المعاملة');
        $this->actingAs($this->owner);
        $f = $this->flow();
        auth()->logout();
        $m = $this->queued();
        $it = require database_path('migrations/2027_01_13_000102_record_what_leaves.php');
        $it->down();
        \App\Support\Platform\SchemaCache::flush();
        $f->fresh()->update(['actions' => [['text' => 'بلا سجلّ'] + self::MAIL]]);
        $between = $this->queued();
        $it->up();
        $after = $this->queued();
        $this->artisan('hub:outbox');
        $this->assertSame(['sent', 'sent', 'sent'], [$m->refresh()->state, $between->refresh()->state, $after->refresh()->state]);
    }
}
