<?php

namespace Tests\Feature\Review37;

use App\Models\Company;
use App\Models\ErrorEvent;
use App\Support\Ops\AppCrash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** مراجعةُ الدفعة ٣٧ — بابُ أعطال الجهاز */
class CrashIntakeTest extends TestCase
{
    use InteractsWithMobileAuth, RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
        $this->seedCore();
        $this->token = $this->mobileLogin($this->employee, 'inst-r37')['access_token'];
    }

    private function send(array $native, array $headers = [])
    {
        return $this->postJson('/api/mobile/v1/client-errors', ['native' => $native], $this->bearer($this->token) + $headers);
    }

    public function test_a_token_in_a_frame_is_not_stored_in_the_crash_table(): void
    {
        $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.abcdefghijklmnop';
        $this->send(['reason' => 'crash', 'exception_type' => $jwt, 'frames' => [['module' => 'libapp.so', 'offset' => '0x10', 'symbol' => 'Authorization: Bearer ' . $jwt], ['module' => 'libapp.so', 'symbol' => 'password=Secret2026']]])->assertOk();
        $row = json_encode(DB::table(AppCrash::TABLE)->sole());
        $said = json_encode(ErrorEvent::query()->sole()->getAttributes());
        foreach ([$jwt, 'Secret2026'] as $secret) {
            $this->assertStringNotContainsString($secret, $said, 'مركزُ الأخطاء يطمسه');
            $this->assertStringNotContainsString($secret, $row, 'والجدولُ الجديد يحفظه بنصّه');
        }
    }

    public function test_two_crashes_at_two_addresses_written_as_numbers_are_two_faults(): void
    {
        foreach ([1715004, 9921188] as $i => $at) {
            $this->send(['reason' => 'crash_native', 'at' => "2026-06-14T21:3{$i}:00Z", 'signal' => 'SIGSEGV', 'frames' => [['module' => 'App', 'build_id' => 'ab12cd34ef567890', 'offset' => $at]]])->assertOk();
        }
        $this->assertSame(2, ErrorEvent::query()->where('kind', 'app')->count());
    }

    public function test_a_repeat_with_its_key_is_answered_kept_and_does_not_use_the_day(): void
    {
        $this->hubSetting('ops.jslog_daily_cap', '2');
        foreach ([1, 2, 3] as $n) $this->send(['reason' => 'memory'], ['Idempotency-Key' => 'k-1'])->assertOk()->assertJsonPath('data.kept', true);
        $this->send(['reason' => 'anr'], ['Idempotency-Key' => 'k-2'])->assertOk()->assertJsonPath('data.kept', true);
    }

    public function test_no_text_field_carries_a_secret_past_the_door(): void
    {
        $key = 'lyn_' . str_repeat('Ab1', 8);
        $frame = ['module' => $key, 'offset' => '0x10', 'symbol' => $key];
        foreach (['release' => '1-lyn_' . str_repeat('Ab', 7), 'device_model' => $key, 'exception_type' => $key, 'frames' => [$frame]] as $k => $v) {
            $this->send(['reason' => 'crash', $k => $v])->assertOk();
        }
        $all = json_encode([DB::table(AppCrash::TABLE)->get(), DB::table('error_events')->get(), DB::table('error_occurrences')->get()]);
        $this->assertStringNotContainsString($key, $all);
        $this->assertStringContainsString('lyn_***', $all);
    }

    public function test_the_place_and_the_code_tell_faults_apart_and_one_place_is_one_fault_however_it_is_written(): void
    {
        $at = fn (int|string $o) => ['reason' => 'crash_native', 'signal' => 'SIGSEGV', 'frames' => [['module' => 'App', 'offset' => $o]]];
        foreach ([1715004, '1715004', '0x1A2B3C', '0x001a2b3c'] as $i => $o) $this->send($at($o), ['Idempotency-Key' => "o{$i}"])->assertOk();
        $this->assertSame(1, ErrorEvent::query()->where('kind', 'app')->count());
        foreach ([1073741819, 1073741571] as $code) $this->send(['reason' => 'crash', 'exception_code' => $code])->assertOk();
        $this->assertSame(3, ErrorEvent::query()->where('kind', 'app')->count());
    }

    public function test_what_was_kept_is_kept_after_the_day_is_used_up(): void
    {
        $this->hubSetting('ops.jslog_daily_cap', '1');
        $this->send(['reason' => 'memory'], ['Idempotency-Key' => 'k-1'])->assertOk()->assertJsonPath('data.kept', true);
        $this->send(['reason' => 'anr'], ['Idempotency-Key' => 'k-2'])->assertOk()->assertJsonPath('data', ['kept' => false, 'stop' => true]);
        $this->send(['reason' => 'memory'], ['Idempotency-Key' => 'k-1'])->assertOk()->assertJsonPath('data', ['kept' => true, 'stop' => true]);
        $this->assertSame(1, DB::table(AppCrash::TABLE)->count());
    }

    public function test_stored_text_is_escaped_on_the_screen(): void
    {
        $this->send(['reason' => 'crash', 'frames' => [['module' => 'libapp.so', 'symbol' => '<script>alert(1)<']]])->assertOk();
        $e = ErrorEvent::query()->sole();
        $this->assertStringContainsString('<script>alert(1)', $e->message);
        $page = $this->actingAs($this->owner)->get(route('errors.show', $e->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)', $page);
        $this->assertStringNotContainsString('<script>alert(1)', $this->actingAs($this->owner)->get(route('errors.index'))->assertOk()->getContent());
    }

    public function test_a_backup_comes_back_around_the_crashes_and_leaves_them_where_they_are(): void
    {
        $this->actingAs($this->owner);
        $firm = Company::create(['name_ar' => 'قبل النسخة']);
        $this->send(['reason' => 'memory'], ['Idempotency-Key' => 'k-1'])->assertOk();
        $dir = storage_path('app/backups');
        $had = glob("{$dir}/hub-*.json") ?: [];
        $this->artisan('hub:backup', ['--verify' => true])->assertExitCode(0);
        $file = array_values(array_diff(glob("{$dir}/hub-*.json") ?: [], $had))[0];
        try {
            $this->assertStringNotContainsString(AppCrash::TABLE, (string) file_get_contents($file));
            $firm->update(['name_ar' => 'بعد النسخة']);
            $this->send(['reason' => 'anr'], ['Idempotency-Key' => 'k-2'])->assertOk();
            $this->artisan('hub:import', ['file' => $file])->assertExitCode(0);
        } finally {
            @unlink($file);
        }
        $this->assertSame('قبل النسخة', $firm->fresh()->name_ar);
        $this->assertSame(2, DB::table(AppCrash::TABLE . ' as c')->join('error_events as e', 'e.id', '=', 'c.error_event_id')->count());
        $this->send(['reason' => 'memory'], ['Idempotency-Key' => 'k-1'])->assertOk()->assertJsonPath('data.kept', true);
        $this->assertSame(2, DB::table(AppCrash::TABLE)->count());
    }
}
