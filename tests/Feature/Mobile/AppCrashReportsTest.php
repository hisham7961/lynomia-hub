<?php

namespace Tests\Feature\Mobile;

use App\Models\ErrorEvent;
use App\Models\MobileInstallation;
use App\Support\Ops\AppCrash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** F-026: عطلٌ أغلق التطبيق يصل بعد إعادة الفتح: للجهاز لا لمن أرسله، ومرّةً، وبما في القائمة وحدَه */
class AppCrashReportsTest extends TestCase
{
    use InteractsWithMobileAuth, RefreshDatabase;

    private string $token;

    private const NATIVE = ['reason' => 'crash_native', 'at' => '2026-06-14T21:30:00Z', 'release' => '1.4.2', 'os' => 'android 14', 'device_model' => 'SM-G991B', 'signal' => 'SIGSEGV', 'foreground' => true, 'rss_kb' => 412000,
        'frames' => [['module' => '/data/app/~~Zm9v==/com.example-1/lib/arm64/libflutter.so', 'build_id' => 'ab12cd34ef567890', 'offset' => '0x1a2b3c', 'symbol' => null], ['module' => 'libc.so', 'build_id' => null, 'offset' => 4096, 'symbol' => 'abort']]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
        $this->seedCore();
        $this->token = $this->mobileLogin($this->employee, 'inst-crash-1')['access_token'];
    }

    private function send(array $native, array $headers = [])
    {
        return $this->postJson('/api/mobile/v1/client-errors', ['native' => $native], $this->bearer($this->token) + $headers);
    }

    public function test_it_is_kept_against_the_device_and_not_the_sender_and_read_in_the_error_centre(): void
    {
        $this->send(self::NATIVE)->assertOk()->assertJsonPath('data', ['kept' => true, 'stop' => false]);
        $e = ErrorEvent::query()->where('kind', 'app')->sole();
        $this->assertSame(['توقّف في شيفرةٍ أصليّة: SIGSEGV في libflutter.so+0x1a2b3c', '1.4.2', 'libflutter.so'], [$e->message, $e->release, $e->file]);
        $this->assertSame([null, 0, null], [$e->user_id, (int) $e->users, $e->meta['users'] ?? null], 'لا يُنسب إلى من أرسله');
        $this->assertNull(DB::table('error_occurrences')->where('error_event_id', $e->id)->value('user_id'));

        $c = DB::table(AppCrash::TABLE)->sole();
        $this->assertSame(MobileInstallation::query()->sole()->id, $c->installation_id);
        $this->assertSame([$e->id, '2026-06-15 00:30:00', 412000], [$c->error_event_id, $c->at, (int) $c->rss_kb], 'بساعة النظام');

        $this->actingAs($this->owner)->get(route('errors.show', $e->id))->assertOk()->assertSee('على أيِّ جهازٍ أُغلق')->assertSee('SM-G991B android 14')->assertSee('وهو مفتوحٌ أمامه')
            ->assertSee('build ab12cd34ef567890')->assertSee('لا يُنسب إلى أحد');
        $this->actingAs($this->viewer)->get(route('errors.show', $e->id))->assertForbidden();
        // وقوعُه ثانيةً من الجهاز نفسِه لا ينسبه إليه كذلك
        $this->send(['at' => '2026-06-14T22:30:00Z'] + self::NATIVE)->assertOk();
        $this->assertSame([2, null, 0], [(int) $e->fresh()->count, $e->fresh()->user_id, (int) $e->fresh()->users]);
    }

    public function test_the_name_apple_gives_its_system_is_read(): void
    {
        foreach (['iPhone OS 17.0 (21A329)', 'iOS 17.0', 'ios 17.0'] as $i => $os) $this->assertSame('ios 17.0', strtolower((string) AppCrash::from(['os' => $os] + self::NATIVE)['os']), $os);
    }

    public function test_what_is_not_on_the_list_or_not_of_its_shape_falls(): void
    {
        $this->send(['reason' => 'anr', 'message' => 'شركة النخبة', 'heap' => 'secret-heap', 'device_model' => 'هاتف سارة', 'release' => 'v1 سارة', 'signal' => 'rm -rf', 'exception_type' => 'Acme said 12500 KWD', 'exception_code' => 'Bearer abc', 'at' => 'أمس', 'at_from' => '1999-01-01T00:00:00Z',
            'hang_ms' => -5, 'rss_kb' => '12', 'foreground' => 'yes', 'frames' => ['شركة النخبة', ['module' => 'سارة.so', 'path' => '/secret'], ['module' => '../../etc/libx.so', 'offset' => '0x1', 'note' => 'النخبة']]])->assertOk();
        $c = (array) DB::table(AppCrash::TABLE)->sole();
        foreach (['at', 'at_from', 'at_to', 'release', 'os', 'device_model', 'signal', 'exception_type', 'exception_code', 'hang_ms', 'rss_kb', 'foreground'] as $k) $this->assertNull($c[$k], $k);
        $f = json_decode((string) $c['frames'], true);
        $this->assertCount(1, $f);
        $this->assertSame(['libx.so', '0x1', null, null], [$f[0]['module'], $f[0]['offset'], $f[0]['symbol'], $f[0]['build_id']]);
        $all = json_encode([$c, ErrorEvent::query()->get()->map->getAttributes(), DB::table('error_occurrences')->get()], JSON_UNESCAPED_UNICODE);
        foreach (['النخبة', 'سارة', 'secret', 'Acme', '12500', 'Bearer', 'etc'] as $said) $this->assertStringNotContainsString($said, $all);
    }

    public function test_the_same_crash_is_counted_once_with_a_key_or_without(): void
    {
        foreach ([1, 2] as $_) $this->send(self::NATIVE)->assertOk()->assertJsonPath('data.kept', true);
        $this->assertSame(1, (int) ErrorEvent::query()->sole()->count);
        // مفتاحٌ واحدٌ لعطلٍ واحدٍ وإن زادت تفاصيلُه في الإعادة
        $this->send(['reason' => 'memory'], ['Idempotency-Key' => 'k-1'])->assertOk();
        $this->send(['reason' => 'memory', 'rss_kb' => 9], ['Idempotency-Key' => 'k-1'])->assertOk();
        $this->send(['reason' => 'memory'], ['Idempotency-Key' => 'k-2'])->assertOk();
        $this->assertSame(3, DB::table(AppCrash::TABLE)->count());
        // والمفتاحُ للجهاز: جهازٌ آخرُ بالمفتاح نفسِه عطلٌ آخر
        $this->token = $this->mobileLogin($this->employee, 'inst-crash-2')['access_token'];
        $this->send(['reason' => 'memory'], ['Idempotency-Key' => 'k-1'])->assertOk();
        $this->assertSame(4, DB::table(AppCrash::TABLE)->count());
    }

    public function test_a_wrong_reason_a_huge_body_and_a_flood_are_refused(): void
    {
        $this->send(['reason' => 'other'])->assertStatus(422);
        $this->send(['at' => '2026-06-14T21:30:00Z'])->assertStatus(422);
        $this->send(self::NATIVE + ['x' => str_repeat('a', AppCrash::BYTES)])->assertStatus(413);
        $this->postJson('/api/mobile/v1/client-errors', ['native' => self::NATIVE])->assertStatus(401);
        $this->assertSame(0, DB::table(AppCrash::TABLE)->count());
        $this->hubSetting('ops.jslog_daily_cap', '2');
        foreach ([[true, false], [true, true], [false, true]] as $i => [$kept, $stop]) $this->send(['reason' => 'memory', 'rss_kb' => $i])->assertOk()->assertJsonPath('data', ['kept' => $kept, 'stop' => $stop]);
        $this->assertSame(2, DB::table(AppCrash::TABLE)->count());
        // وسقفُ أعطال الشاشة لصاحبه لا يأكله ما وقع على الجهاز
        $this->postJson('/api/mobile/v1/client-errors', ['kind' => 'StateError'], $this->bearer($this->token))->assertOk()->assertJsonPath('data.kept', true);
    }

    public function test_it_reaches_the_centre_before_the_table_and_leaves_with_age(): void
    {
        $this->send(self::NATIVE)->assertOk();
        DB::table(AppCrash::TABLE)->update(['created_at' => '2026-04-01 00:00:00']);
        $this->send(['reason' => 'memory'])->assertOk();
        $this->assertSame(1, AppCrash::forget(30));
        $this->assertSame('memory', DB::table(AppCrash::TABLE)->sole()->reason);
        DB::table(AppCrash::TABLE)->update(['created_at' => '2026-04-01 00:00:00']);
        Artisan::call('hub:automation');
        $this->assertSame(0, DB::table(AppCrash::TABLE)->count(), 'المقصُّ اليوميّ');

        Schema::drop(AppCrash::TABLE);
        Cache::flush();
        ErrorEvent::query()->delete();
        foreach ([1, 2] as $_) $this->send(self::NATIVE)->assertOk()->assertJsonPath('data.kept', true);
        $e = ErrorEvent::query()->sole();
        $this->assertSame(1, (int) $e->count);
        $this->actingAs($this->owner)->get(route('errors.show', $e->id))->assertOk()->assertDontSee('على أيِّ جهازٍ أُغلق');
    }
}
