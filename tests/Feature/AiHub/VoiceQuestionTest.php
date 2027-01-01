<?php

namespace Tests\Feature\AiHub;

use App\Models\AiModel;
use App\Models\AiProfile;
use App\Models\AiProvider;
use App\Models\AiUsageEvent;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Routing\AiProfiles;
use App\Support\Ai\Voice\SoundLength;
use App\Support\Ai\Voice\VoiceQuestion;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\FeatureRegistry;
use App\Support\Platform\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/**
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Ai/VoiceTest.php
 *
 * (C-027 · F-025) السؤالُ بالصوت: مُطفأٌ ابتداءً، ولا يُرسَل ما طال ولا ما لا ثمنَ له، ويُمحى التسجيلُ في كلِّ حال، ولا يُسأل به شيء.
 */
class VoiceQuestionTest extends AiGuardCase
{
    use InteractsWithMobileAuth;

    private const HEARD = 'كم فاتورة متأخرة على شركة الخليج QVOICE';

    private Company $co;

    private AiModel $ear;

    protected function setUp(): void
    {
        parent::setUp();
        $this->co = Company::create(['name_ar' => 'ألِف']);
        $p = AiProvider::create(['catalog_key' => 'openai', 'label' => 'مزوّد صوت', 'enabled' => true, 'credential_name' => 'hub-ear', 'credential_state' => 'configured']);
        $this->ear = AiModel::create(['provider_id' => $p->id, 'litellm_model_name' => 'hub-ear', 'upstream_model' => 'fake/hub-ear', 'display_name' => 'hub-ear',
            'enabled' => true, 'health' => 'UNKNOWN', 'params' => [], 'limits' => [], 'capabilities' => ['speech_to_text' => ['v' => true, 'src' => 'litellm']],
            'pricing' => ['audio_per_second' => ['v' => 0.0001, 'src' => 'litellm'], 'currency' => 'USD', 'unit' => 'per_1k_tokens']]);
        AiProfiles::attach(AiProfile::query()->where('key', VoiceQuestion::PROFILE)->sole(), $this->ear);
        Settings::put('ask.voice_monthly', '1', 'test');
        FeatureRegistry::flush();
        CompanyFeatures::set($this->owner, VoiceQuestion::FEATURE, $this->co->id, true, 'تجربة الصوت');
        $this->hears();
    }

    private function hears(?\Closure $reply = null): void
    {
        $this->answers($reply ?? fn () => Http::response(['text' => self::HEARD, 'duration' => 3.0, 'language' => 'arabic']));
    }

    private function person(array $flags = [AskPolicy::FLAG => 1, VoiceQuestion::FLAG => 1], ?Company $co = null): User
    {
        $role = Role::create(['name' => 'سائل ' . Str::random(6), 'scope' => 'all', 'flags' => $flags, 'matrix' => ['projects' => ['v' => 1]]]);

        return User::create(['name' => 'سائل', 'email' => Str::random(9) . '@voice.local', 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [($co ?? $this->co)->id]]);
    }

    /** نسخةٌ من تسجيلٍ حقيقيٍّ صغير في مكان الرفع المؤقّت */
    private function sound(string $which = 'short.webm', ?string $as = null): UploadedFile
    {
        $at = (string) tempnam(sys_get_temp_dir(), 'voice');
        copy(base_path('tests/Fixtures/voice/' . $which), $at);

        return new UploadedFile($at, $as ?? $which, null, null, true);
    }

    private function speak(User $u, ?UploadedFile $f = null, array $more = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($u)->post(route('ask.voice'), ['recording' => $f ?? $this->sound()] + $more, ['Accept' => 'application/json']);
    }

    private function assertGone(UploadedFile $f): void
    {
        clearstatcache();
        $this->assertFileDoesNotExist($f->getPathname());
    }

    public function test_كلامُه_يعود_نصّاً_ويُمحى_التسجيل_ولا_يُسأل_به_شيء(): void
    {
        $f = $this->sound('short.webm', 'صوت سري عن شركة الخليج.webm');
        $body = '';
        $this->hears(function ($req) use (&$body) {
            $body = $req->body();
            $this->assertStringEndsWith('/v1/audio/transcriptions', $req->url());

            return Http::response(['text' => "  كم\nفاتورة متأخرة؟ ", 'duration' => 3.0]);
        });

        $this->speak($this->person(), $f)->assertOk()->assertExactJson(['ok' => true, 'text' => 'كم فاتورة متأخرة؟', 'cut' => false]);
        $this->assertGone($f);
        $this->assertCount(1, $this->sent, 'نداءُ التحويل وحدَه، ولا سؤال');
        $this->assertStringContainsString('filename="question.webm"', $body);
        $this->assertStringNotContainsString('الخليج', $body, 'اسمُ الملف لا يخرج');
        $this->assertSame(0, DB::table('ask_threads')->count());

        // ٣ ثوانٍ × ٠٫٠٠٠١ دولار
        $e = AiUsageEvent::query()->where('feature', 'transcribe')->sole();
        $this->assertSame([300, 12000, 6000, 'calculated'], [(int) $e->cost_micro, (int) $e->reserved_micro, (int) $e->estimate_micro, $e->cost_source]);
        $this->assertSame([300, 0], array_map('intval', [DB::table('ai_budget_periods')->sum('spent_micro'), DB::table('ai_budget_periods')->sum('reserved_micro')]));
    }

    public function test_لا_يُكتب_النصُّ_في_سجلٍّ_ولا_جدول(): void
    {
        $lines = [];
        Log::listen(function ($m) use (&$lines) { $lines[] = $m->message . json_encode($m->context, JSON_UNESCAPED_UNICODE); });
        $u = $this->person();
        $this->speak($u)->assertOk()->assertSee('QVOICE');
        $this->hears(fn () => Http::response(['error' => 'QVOICE لا يُقرأ'], 500));
        $this->speak($u)->assertStatus(422)->assertDontSee('QVOICE');

        $this->assertStringNotContainsString('QVOICE', implode("\n", $lines));
        foreach (['ai_usage_events', 'audits', 'ask_threads', 'ask_turns', 'error_events'] as $t) {
            if (\Illuminate\Support\Facades\Schema::hasTable($t)) $this->assertStringNotContainsString('QVOICE', json_encode(DB::table($t)->orderBy('id')->get(), JSON_UNESCAPED_UNICODE), $t);
        }
    }

    public function test_يُمحى_التسجيل_مهما_كان_الجواب(): void
    {
        $u = $this->person();
        $replies = [
            'خطأُ مزوّد' => fn () => Http::response(['error' => 'x'], 500),
            'انقطاع' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
            'صمت' => fn () => Http::response(['text' => '  ']),
            'ردٌّ لا يُفهم' => fn () => Http::response('<html>', 200),
        ];
        foreach ($replies as $name => $reply) {
            $this->hears($reply);
            $f = $this->sound();
            $this->speak($u, $f)->assertStatus(422)->assertJsonPath('ok', false);
            $this->assertGone($f);
            \Illuminate\Support\Facades\Cache::flush();
        }
        // ومن رُدّ قبل ذلك كلِّه: بلا صلاحيةٍ، وبعطلٍ لم نحسبه
        $f = $this->sound();
        $this->speak($this->person([AskPolicy::FLAG => 1]), $f)->assertForbidden();
        $this->assertGone($f);
        $f = $this->sound();
        $this->speak($u, $f, ['seconds' => 'كثير'])->assertStatus(422);
        $this->assertGone($f);
    }

    public function test_ما_جاوز_دقيقتين_لا_يُرسَل_ولو_قال_العميلُ_غير_ذلك(): void
    {
        $u = $this->person();
        foreach (['long.webm', 'long.ogg', 'long.m4a'] as $i => $which) {
            $f = $this->sound($which);
            $this->assertGreaterThan(120, SoundLength::of($f->getPathname()));
            $this->assertSame(VoiceQuestion::TOO_LONG, VoiceQuestion::hear($f, $u, 5.0)['code'], $which);
            $this->assertGone($f);
        }
        $this->assertSame(VoiceQuestion::TOO_LONG, VoiceQuestion::hear($this->sound(), $u, 121.0)['code']);
        $this->assertSame([], $this->sent);
        $this->assertSame(0, AiUsageEvent::query()->count(), 'ولا حجزَ له');
    }

    public function test_ما_لا_يُقرأ_طولُه_أو_ليس_تسجيلاً_لا_يُرسَل(): void
    {
        $u = $this->person();
        $made = function (string $bytes, string $name): UploadedFile {
            file_put_contents($at = (string) tempnam(sys_get_temp_dir(), 'voice'), $bytes);

            return new UploadedFile($at, $name, null, null, true);
        };
        $this->assertSame(VoiceQuestion::KIND, VoiceQuestion::hear($made(str_repeat('<?php echo 1;', 60), 'a.webm'), $u)['code']);
        $this->assertSame(VoiceQuestion::KIND, VoiceQuestion::hear($made("\x1a\x45\xdf\xa3" . str_repeat("\x81\x00", 400), 'a.webm'), $u)['code'], 'رأسٌ صحيحٌ بلا مقاطع');
        $this->assertSame(VoiceQuestion::KIND, VoiceQuestion::hear($this->sound('short.webm', 'a.exe'), $u)['code']);
        $this->assertSame(VoiceQuestion::NO_SOUND, VoiceQuestion::hear($made('x', 'a.webm'), $u)['code']);
        $this->assertSame([], $this->sent);

        // دقيقتان وثانيةٌ من WAV، ثم عشرٌ
        $wav = fn (int $s) => 'RIFF' . pack('V', 0) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8) . 'data' . pack('V', 0) . str_repeat("\x80", 8000 * $s);
        $this->assertSame(VoiceQuestion::TOO_LONG, VoiceQuestion::hear($made($wav(121), 'a.wav'), $u)['code']);
        $this->assertTrue(VoiceQuestion::hear($made($wav(10), 'a.wav'), $u)['ok']);
        $this->assertTrue(VoiceQuestion::hear($this->sound('short.m4a'), $u)['ok']);
    }

    public function test_ميزانيةُ_الشهر_تُحجز_قبل_الإرسال_وتوقفه(): void
    {
        // تسع تسجيلاً واحداً محجوزاً بدقيقتيه، لا اثنين أُنفق أوّلُهما
        Settings::put('ask.voice_monthly', '0.0121', 'test');
        $u = $this->person();
        $this->assertTrue(VoiceQuestion::hear($this->sound(), $u)['ok']);
        $f = $this->sound();
        $r = VoiceQuestion::hear($f, $u);
        $this->assertSame('BUDGET_EXCEEDED', $r['code']);
        $this->assertStringContainsString('ميزانيته لهذا الشهر', $r['message']);
        $this->assertCount(1, $this->sent);
        $this->assertGone($f);

        $this->travelTo(now()->addMonthNoOverflow()->startOfMonth()->addDays(3));
        $this->assertTrue(VoiceQuestion::hear($this->sound(), $u)['ok'], 'وشهرٌ جديدٌ بميزانيته');
    }

    public function test_لا_زرَّ_ولا_إرسالَ_حتى_يكتمل_كلُّ_شرط(): void
    {
        $u = $this->person();
        $this->assertTrue(VoiceQuestion::ready($u));
        $page = $this->actingAs($u)->get(route('ask.index'))->assertOk()->assertSee('data-ask-voice=', false);
        $this->assertStringContainsString('microphone=(self)', (string) $page->headers->get('Permissions-Policy'));
        $this->assertStringContainsString('microphone=()', (string) $this->actingAs($u)->get(route('dashboard'))->headers->get('Permissions-Policy'));

        $off = [
            'بلا ميزانية' => fn () => Settings::put('ask.voice_monthly', '0', 'test'),
            'ميزانيةٌ لا تُقرأ' => fn () => Settings::put('ask.voice_monthly', 'كثير', 'test'),
            'الأسماءُ تُخفى' => fn () => Settings::put('ai.hide_names', 'names', 'test'),
            'سعرٌ مجهول' => fn () => $this->ear->forceFill(['pricing' => ['audio_per_second' => ['v' => null, 'src' => 'unknown']]])->save(),
            'سقفُ المزوّد دون «مقيد»' => fn () => $this->ear->provider->forceFill(['max_classification' => 'confidential'])->save(),
            'لا نموذج' => fn () => $this->ear->forceFill(['enabled' => false])->save(),
            'القدرةُ مطفأة' => fn () => CompanyFeatures::set($this->owner, VoiceQuestion::FEATURE, $this->co->id, false, 'أوقفناه'),
        ];
        foreach ($off as $name => $turn) {
            DB::beginTransaction();
            $turn();
            $this->assertNotNull(VoiceQuestion::whyNot($u), $name);
            $this->actingAs($u)->get(route('ask.index'))->assertOk()->assertDontSee('data-ask-voice=', false)->assertDontSee('السؤال بالصوت');
            $f = $this->sound();
            $this->assertSame(VoiceQuestion::NOT_AVAILABLE, VoiceQuestion::hear($f, $u)['code'], $name);
            $this->assertGone($f);
            DB::rollBack();
            \App\Support\Platform\SchemaCache::flush();
            \Illuminate\Support\Facades\Cache::flush();
            $this->ear->refresh();
        }
        $this->assertSame([], $this->sent);
    }

    public function test_صلاحيتُه_وحدَها_وشركتُه_وحدَها(): void
    {
        $other = Company::create(['name_ar' => 'باء']);
        $this->speak($this->person([AskPolicy::FLAG => 1]))->assertForbidden();
        $this->speak($only = $this->person([VoiceQuestion::FLAG => 1]))->assertForbidden();
        $this->assertFalse(VoiceQuestion::may($only), 'الصوتُ بابُه «اسأل Hub»');
        $this->speak($this->person(co: $other))->assertStatus(422)->assertJsonPath('code', VoiceQuestion::NOT_AVAILABLE);
        $this->assertSame([], $this->sent);

        // سُحبت الصلاحيةُ والنداءُ الأوّلُ في الطريق: لا إعادة
        $u = $this->person();
        $this->hears(function () use ($u) {
            $u->role->forceFill(['flags' => [AskPolicy::FLAG => 1]])->save();

            return Http::response(['error' => 'litellm. busy'], 503);
        });
        $this->assertFalse(VoiceQuestion::hear($this->sound(), $u)['ok']);
        $this->assertCount(1, $this->sent);
    }

    public function test_حدُّ_المعدّل(): void
    {
        $u = $this->person();
        for ($i = 0; $i < 6; $i++) $this->speak($u)->assertOk();
        $this->speak($u)->assertStatus(429);
    }

    public function test_التطبيقُ_يقرأ_أيعمل_ثم_يرسل(): void
    {
        $h = fn (User $u) => $this->bearer($this->mobileLogin($u)['access_token']) + ['Accept' => 'application/json'];
        $u = $this->person();
        $mine = $h($u);
        $this->getJson('/api/mobile/v1/ask/voice', $mine)->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.max_seconds', 120);
        $f = $this->sound('short.m4a');
        $this->post('/api/mobile/v1/ask/voice', ['recording' => $f, 'seconds' => 3], $mine)->assertOk()->assertJsonPath('data.text', self::HEARD);
        $this->assertGone($f);
        $this->post('/api/mobile/v1/ask/voice', ['recording' => $this->sound('long.m4a')], $mine)->assertStatus(422)->assertJsonPath('details.reason', VoiceQuestion::TOO_LONG);
        $this->assertCount(1, $this->sent);

        $this->app['auth']->forgetGuards();
        $none = $h($this->person([AskPolicy::FLAG => 1]));
        $this->getJson('/api/mobile/v1/ask/voice', $none)->assertOk()->assertJsonPath('data.available', false);
        $this->post('/api/mobile/v1/ask/voice', ['recording' => $f = $this->sound('short.m4a')], $none)->assertForbidden();
        $this->assertGone($f);
    }

    /** ملفُّ WAV بطوله، ورأسُه كما نقول */
    private static function wav(int $seconds, int $rate = 16000, ?int $said = null, int $tag = 1, int $bits = 16): string
    {
        $bytes = $rate * intdiv($bits, 8) * $seconds;

        return 'RIFF' . pack('V', 36 + $bytes) . 'WAVEfmt ' . pack('VvvVVvv', 16, $tag, 1, $rate, $said ?? $rate * intdiv($bits, 8), intdiv($bits, 8), $bits) . 'data' . pack('V', $bytes) . str_repeat("\x01", $bytes);
    }

    /**
     * عمليّةٌ تُقتل حقّاً والنداءُ في وسطه: لا تسجيلَ على القرص، لا ملفُّ الرفع ولا نسخةٌ منه كتبتها مكتبة. والثانيةُ فوق ٢ ميغابايت:
     * ما فوقها كانت المكتبةُ تكتبه في ملفٍّ مؤقّت، وحدُّ الرفع في سطر الأوامر دونها، فتُنادى البوّابةُ نفسُها.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([60, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([110, false])]
    public function test_a_process_killed_in_the_middle_of_the_call_leaves_no_recording(int $seconds, bool $whole): void
    {
        if (! function_exists('pcntl_fork')) $this->markTestSkipped('لا pcntl هنا');
        $door = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($door);
        \App\Support\Platform\Settings::put('ai.gateway_url', 'http://' . stream_socket_get_name($door, false), 'test');
        foreach (['ai.probe_fp', 'ai.generation_fp'] as $k) Settings::put($k, \App\Support\Ai\Gateway\AiGateway::fingerprint(), 'test');
        $u = $this->person();
        file_put_contents($at = (string) tempnam(sys_get_temp_dir(), 'voice'), $sound = self::wav($seconds));
        $enough = intdiv(strlen($sound) * 3, 4);
        $f = new UploadedFile($at, 'q.wav', null, null, true);
        $temp = fn (): array => array_values(array_filter(glob(sys_get_temp_dir() . '/php??????') ?: [], fn ($x) => str_contains((string) @file_get_contents($x, false, null, 0, 64), 'WAVEfmt')));
        $had = $temp();
        $child = pcntl_fork();
        if ($child === 0) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            try { $whole ? VoiceQuestion::hear($f, $u) : \App\Support\Ai\Gateway\AiChat::transcribe(['model' => 'hub-ear', 'sound' => $sound, 'name' => 'question.wav', 'language' => 'ar']); } finally { posix_kill(posix_getpid(), SIGKILL); }
        }
        $got = 0;
        try {
            $c = @stream_socket_accept($door, 20);
            $this->assertNotFalse($c, 'لم يخرج النداء');
            stream_set_timeout($c, 10);
            while ($got < $enough && ($x = fread($c, 65536)) !== false && $x !== '') $got += strlen($x);
            $this->assertGreaterThanOrEqual($enough, $got, 'لم يبلغ وسطَ الإرسال');
        } finally {
            posix_kill($child, SIGKILL);
            pcntl_waitpid($child, $status);
        }
        $this->assertTrue(pcntl_wifsignaled($status));
        if ($whole) $this->assertGone($f);
        else unlink($at);
        $this->assertSame([], array_values(array_diff($temp(), $had)));
    }

    /** ومن مات قبل أن يقرأه: يُمحى في الساعة التالية، ولا يُمسّ غيرُه */
    public function test_a_recording_left_by_a_dead_request_is_swept(): void
    {
        $dir = sys_get_temp_dir() . '/voice-sweep-' . Str::random(8);
        mkdir($dir);
        $sound = (string) file_get_contents(base_path('tests/Fixtures/voice/short.webm'));
        $put = function (string $name, string $what, int $ago) use ($dir): void { file_put_contents("$dir/$name", $what); touch("$dir/$name", time() - $ago); };
        $put('phpAbC123', $sound, 7200);
        $put('phpM4a111', (string) file_get_contents(base_path('tests/Fixtures/voice/short.m4a')), 7200);
        $put('phpNow111', $sound, 60);
        $put('phpTxt111', 'جدولٌ يُرفع', 7200);
        $put('mine.webm', $sound, 7200);
        symlink("$dir/mine.webm", "$dir/phpLnk111");
        try {
            $this->assertSame(2, \App\Support\Ai\Voice\VoiceLeftovers::sweep($dir));
            $this->assertSame(['mine.webm', 'phpLnk111', 'phpNow111', 'phpTxt111'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
            $this->artisan('hub:voice-sweep')->assertExitCode(0);
            $this->assertStringContainsString('hub:voice-sweep', implode(' ', array_map(fn ($e) => $e->command, app(\Illuminate\Console\Scheduling\Schedule::class)->events())));
        } finally {
            array_map('unlink', array_map(fn ($x) => "$dir/$x", array_diff((array) scandir($dir), ['.', '..'])));
            rmdir($dir);
        }
    }

    /** M4A من عيّناتٍ نكتبها. `$at` أين تقول جداولُه إن المقطعَ يبدأ @param list<string> $samples */
    private static function m4a(array $samples, int $delta = 1024, string $more = '', string $codec = 'aac', ?int $at = null): string
    {
        $box = static fn (string $t, string $b) => pack('N', 8 + strlen($b)) . $t . $b;
        $n = count($samples);
        // mp4a بقناةٍ واحدة و١٦ كيلوهرتز
        $desc = $codec === 'aac' ? hex2bin('0000005a6d7034610000000000000001000000000000000000010010000000003e80000000000036657364730000000003808080250001000480808017401500000000010d88000001fd0580808005140856e500068080800102') : $box('Opus', str_repeat("\0", 28));
        $stbl = $box('stsd', pack('NN', 0, 1) . $desc) . $box('stts', pack('NNNN', 0, 1, $n, $delta)) . $box('stsc', pack('NNNNN', 0, 1, 1, $n, 1)) . $box('stsz', pack('NNN', 0, 0, $n) . pack('N*', ...array_map('strlen', $samples))) . $box('stco', pack('NNN', 0, 1, $at ?? 20));
        $mdhd = $box('mdhd', pack('NNNNNN', 0, 0, 0, 16000, $n * $delta, 0));

        return $box('ftyp', 'M4A ') . $box('mdat', implode('', $samples) . $more) . $box('moov', $box('trak', $box('tkhd', pack('NNNN', 0, 0, 0, 1) . str_repeat("\0", 68)) . $box('mdia', $mdhd . $box('minf', $box('stbl', $stbl)))));
    }

    /** أطولُ ممّا تقول جداولُه بأيِّ وجه: يُردّ. وما يبقى ممكناً يُحجز ثمنُه قبل الإرسال */
    public function test_an_mp4_holds_what_its_tables_say_or_is_paid_for_at_its_most(): void
    {
        $quiet = hex2bin('01182007');
        $loud = "\x01\x40\x22\x80" . str_repeat("\x5a", 696);   // فيه نطاقاتٌ مرمّزة: لا يُعرف آخرُه
        $of = fn (array $s, mixed ...$x) => SoundLength::in(self::m4a($s, ...$x));
        $this->assertEqualsWithDelta(6.4, $of(array_fill(0, 100, $loud)), 0.01);
        $this->assertEqualsWithDelta(6.4, $of(array_fill(0, 100, $quiet)), 0.01, 'صمتٌ حقيقيّ: إطارٌ في كلِّ عيّنة');
        $this->assertEqualsWithDelta(6.4, $of(array_fill(0, 100, $quiet . "\0\0")), 0.01, 'حشوٌ بأصفار');
        $this->assertNull($of(array_fill(0, 100, $quiet . $quiet)), 'إطاران في عيّنة');
        $this->assertNull($of([...array_fill(0, 99, $loud), str_repeat($quiet, 100)]), 'عيّنةٌ واحدةٌ فيها مئة');
        $this->assertNull($of(array_fill(0, 100, $loud), delta: 512), 'الزمنُ المكتوبُ نصفُ الإطارات');
        $this->assertNull($of(array_fill(0, 100, $loud), more: str_repeat('x', 5000)), 'صوتٌ خارج الجداول');
        // Opus: الجدولُ يشير إلى غير أوّل الصوت، فيُقرأ طولُ ما يشير إليه
        $op = fn (int $at) => $of([...array_fill(0, 100, "\x80\x01"), "\x80"], delta: 40, codec: 'opus', more: "\x1B\x02", at: $at);
        $this->assertEqualsWithDelta(0.25, $op(20), 0.01);
        $this->assertNotEqualsWithDelta(0.25, $op(21) ?? 0.0, 0.01);

        // ٧٠ ألف بايت: أقصى ما يتّسع لها ١٧٥٠٠ إطارٍ صامت، أي ١١٢٠ ثانية
        $f = self::m4a(array_fill(0, 100, $loud));
        $this->assertSame([1120, 3.0], [(int) round((float) SoundLength::most($f)), (float) round((float) SoundLength::most((string) file_get_contents(base_path('tests/Fixtures/voice/short.webm'))))]);
        $this->hears();
        $u = $this->person();
        $send = fn () => $this->speak($u, UploadedFile::fake()->createWithContent('q.m4a', $f));
        Settings::put('ask.voice_monthly', '0.1', 'test');
        $send()->assertJson(['ok' => false, 'code' => \App\Support\Ai\Ask\AskFailures::BUDGET_EXCEEDED]);
        $this->assertCount(0, $this->sent, 'خرج نداءٌ قد يتجاوز السقف');
        Settings::put('ask.voice_monthly', '5', 'test');
        $send()->assertOk();
        $this->assertSame(112000, (int) AiUsageEvent::query()->where('feature', 'transcribe')->orderByDesc('reserved_micro')->value('reserved_micro'));
    }

    /** يُحجز أقصاه والنداءُ في الطريق. وما لم يُعرف ما كلّف يُحسب طولُه كما قسناه إلى الدقيقة، لا أقصاه */
    public function test_an_unknown_outcome_costs_what_was_measured_not_the_reserve(): void
    {
        $f = self::m4a(array_fill(0, 1000, "\x01\x40\x22\x80" . str_repeat("\x5a", 696)));   // ٦٤ ثانية
        $open = [];
        $sum = fn () => array_map('intval', [DB::table('ai_budget_periods')->sum('reserved_micro'), DB::table('ai_budget_periods')->sum('spent_micro')]);
        $this->hears(function () use (&$open, $sum) { $open[] = $sum(); throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: timed out'); });
        $u = $this->person();
        Settings::put('ask.voice_monthly', '5', 'test');
        $this->speak($u, UploadedFile::fake()->createWithContent('q.m4a', $f))->assertJson(['ok' => false]);
        $this->assertSame([1120000, 0], $open[0], 'المحجوزُ والنداءُ في الطريق');
        $this->assertSame([0, 12000 * count($open)], $sum());
    }

    /** طال حتى انتهى حجزُه: يُحسب بالطول نفسِه، ولا يُحسب مرّتين حين يصل جوابُه بلا كلفة، ويُصحَّح بفاتورته */
    public function test_a_call_whose_hold_ended_is_counted_at_what_was_measured(): void
    {
        $sum = fn () => array_map('intval', [DB::table('ai_budget_periods')->sum('reserved_micro'), DB::table('ai_budget_periods')->sum('spent_micro')]);
        $then = [];
        $this->hears(function () use (&$then, $sum) {
            $this->travel(2)->hours();
            \App\Support\Ai\Governance\AiLedger::expireStale();
            $then = $sum();

            return Http::response(['text' => 'كم']);
        });
        Settings::put('ask.voice_monthly', '5', 'test');
        $this->speak($this->person(), UploadedFile::fake()->createWithContent('q.m4a', self::m4a(array_fill(0, 1000, "\x01\x40\x22\x80" . str_repeat("\x5a", 696)))))->assertOk();
        $this->assertSame([[0, 12000], [0, 12000]], [$then, $sum()]);
        $this->assertTrue(\App\Support\Ai\Governance\AiGovernance::billed(AiUsageEvent::query()->sole(), 6400));
        $this->assertSame([0, 6400], $sum());
    }

    public function test_a_recording_the_budget_cannot_hold_is_told_how_long_would_fit(): void
    {
        $file = fn (int $n) => UploadedFile::fake()->createWithContent('q.m4a', self::m4a(array_fill(0, $n, "\x01\x40\x22\x80" . str_repeat("\x5a", 696))));
        $u = $this->person();
        $say = function (string $purse, int $n = 100) use ($u, $file): string { Settings::put('ask.voice_monthly', $purse, 'test'); return (string) (VoiceQuestion::hear($file($n), $u)['message'] ?? 'سُمع'); };
        $this->hears();
        $this->assertSame('تسجيلك أطول مما تسمح به ميزانية الصوت لهذا الشهر. يسع مثلُه نحو ثانيتين. لم يُرسل التسجيل. يمكنك كتابة سؤالك.', $say('0.05'));
        $this->assertStringContainsString('أقلُّ من ثمن سؤالٍ واحد', $say('0.011'));
        $this->assertCount(0, $this->sent);
        // وما قيل إنه يسعه يسعه
        $this->assertSame('سُمع', $say('0.05', 31));
        $this->assertStringContainsString('أطول مما بقي من ميزانية الصوت', $say('0.05'));
        $this->assertStringContainsString('بلغ السؤال بالصوت ميزانيته لهذا الشهر', $say('0.0115'));
        // وسقفٌ غيرُ سقف الصوت لا يُنسب إليه
        \App\Models\AiBudget::create(['key' => 'b-all', 'label' => 'سقف', 'scope_type' => 'global', 'period' => 'monthly', 'limit_micro' => 1, 'enforce' => true, 'enabled' => true]);
        $this->assertSame(\App\Support\Ai\Ask\AskFailures::message('BUDGET_EXCEEDED') . ' لم يُحفظ التسجيل. يمكنك كتابة سؤالك.', $say('5'));
    }

    /** الطولُ ممّا سيُسمع: رأسٌ يكذب لا يمرّ، وما لا يُقاس يُردّ */
    public function test_the_length_is_measured_from_the_sound(): void
    {
        $of = fn (string $b): ?float => SoundLength::in($b);
        $read = fn (string $n): string => (string) file_get_contents(base_path("tests/Fixtures/voice/{$n}"));
        $this->assertSame([5.0, 5.0], [$of(self::wav(5)), $of(self::wav(5, 8000, null, 7, 8))]);
        $this->assertSame(600.0, $of(self::wav(600, 8000, 1_000_000, 1, 8)), 'حجمُ الثانية مكتوبٌ كذباً');
        $this->assertNull($of(self::wav(5, 16000, null, 2, 4)), 'ADPCM لا يُقاس');
        // WebM طويلٌ كُتبت أوقاتُ مقاطعه أصفاراً: حزمُه تقول طولَها
        $flat = '';
        $src = $read('long.webm');
        for ($i = 0, $n = strlen($src); $i < $n; $i++) {
            if ($src[$i] === "\xE7" && in_array(ord($src[$i + 1] ?? "\0"), range(0x81, 0x88), true)) {
                $len = ord($src[$i + 1]) & 0x0F;
                $flat .= substr($src, $i, 2) . str_repeat("\0", $len);
                $i += 1 + $len;
            } else {
                $flat .= $src[$i];
            }
        }
        $this->assertGreaterThan(120, $of($flat));
        // Ogg كُتب موضعُه الأخيرُ صفراً
        $src = $read('long.ogg');
        for ($at = 0; ($at = strpos($src, 'OggS', $at)) !== false; $at += 4) $src = substr_replace($src, str_repeat("\0", 8), $at + 6, 8);
        $this->assertGreaterThan(120, $of($src));
        // M4A يُصغَّر فيه طولُ العيّنة المكتوب: عددُ الإطارات هو هو
        $src = $read('long.m4a');
        $this->assertNull($of(str_replace(pack('N', 1024), pack('N', 1), $src)), 'عددُ الإطارات يخالف الزمنَ المكتوب');
        // صوتٌ زائدٌ لا يذكره الجدول
        $box = fn (string $t, string $b) => pack('N', 8 + strlen($b)) . $t . $b;
        $this->assertNull($of($read('short.m4a') . $box('mdat', str_repeat('x', 200_000))));
        $this->assertNull($of($read('short.webm') . "\xEC\x43\x00" . str_repeat('x', 0x300)  . str_repeat("\xEC\x7F\xFE" . str_repeat('x', 0x3FFE), 5)), 'محتوى لم يُقَس');
        $this->assertNull($of('OggS' . str_repeat("\0", 22) . "\x01\x07\x01vorbis"));
    }
}
