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
        $this->assertSame([300, 12000, 'calculated'], [(int) $e->cost_micro, (int) $e->estimate_micro, $e->cost_source]);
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
}
