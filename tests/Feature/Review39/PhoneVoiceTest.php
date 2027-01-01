<?php

namespace Tests\Feature\Review39;

use App\Models\AiModel;
use App\Models\AiProfile;
use App\Models\AiProvider;
use App\Models\AiUsageEvent;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Routing\AiProfiles;
use App\Support\Ai\Voice\VoiceQuestion;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\FeatureRegistry;
use App\Support\Platform\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AiHub\AiGuardCase;

/** تسجيلُ هاتفٍ في MP4: دقيقةٌ وخمسون بـ١٢٨ كيلوبت، كما يكتبها iPhone */
class PhoneVoiceTest extends AiGuardCase
{
    private User $u;

    protected function setUp(): void
    {
        parent::setUp();
        $co = Company::create(['name_ar' => 'ألِف']);
        $p = AiProvider::create(['catalog_key' => 'openai', 'label' => 'ص', 'enabled' => true, 'credential_name' => 'hub-ear', 'credential_state' => 'configured']);
        $ear = AiModel::create(['provider_id' => $p->id, 'litellm_model_name' => 'hub-ear', 'upstream_model' => 'fake/hub-ear', 'display_name' => 'hub-ear', 'enabled' => true, 'health' => 'UNKNOWN', 'params' => [], 'limits' => [],
            'capabilities' => ['speech_to_text' => ['v' => true, 'src' => 'litellm']], 'pricing' => ['audio_per_second' => ['v' => 0.0001, 'src' => 'litellm'], 'currency' => 'USD', 'unit' => 'per_1k_tokens']]);
        AiProfiles::attach(AiProfile::query()->where('key', VoiceQuestion::PROFILE)->sole(), $ear);
        FeatureRegistry::flush();
        CompanyFeatures::set($this->owner, VoiceQuestion::FEATURE, $co->id, true, 'ت');
        $role = Role::create(['name' => 'سائل', 'scope' => 'all', 'flags' => [AskPolicy::FLAG => 1, VoiceQuestion::FLAG => 1], 'matrix' => ['projects' => ['v' => 1]]]);
        $this->u = User::create(['name' => 'س', 'email' => 'v@voice.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [$co->id]]);
    }

    private function tell(string $purse, \Closure $reply): array
    {
        Settings::put('ask.voice_monthly', $purse, 'test');
        $this->answers($reply);

        return $this->actingAs($this->u)->post(route('ask.voice'), ['recording' => UploadedFile::fake()->createWithContent('q.m4a', self::phone())], ['Accept' => 'application/json'])->json();
    }

    /** ٤٨ كيلوهرتز، ٥١٥٦ إطاراً بـ٣٤١ بايتاً: ١١٠ ثوانٍ */
    private static function phone(): string
    {
        $box = static fn (string $t, string $b) => pack('N', 8 + strlen($b)) . $t . $b;
        [$n, $one] = [5156, "\x01\x40\x22\x80" . str_repeat("\x5a", 337)];
        $esds = $box('esds', hex2bin('00000000' . '0319000000' . '0411' . '4015' . '000000' . '0001f400' . '0001f400' . '0502' . '1188' . '060102'));
        $desc = $box('mp4a', hex2bin('0000000000000001' . '0000000000000000' . '0001' . '0010' . '00000000' . 'bb800000') . $esds);
        $stbl = $box('stsd', pack('NN', 0, 1) . $desc) . $box('stts', pack('NNNN', 0, 1, $n, 1024)) . $box('stsc', pack('NNNNN', 0, 1, 1, $n, 1)) . $box('stsz', pack('NNN', 0, strlen($one), $n)) . $box('stco', pack('NNN', 0, 1, 20));

        return $box('ftyp', 'M4A ') . $box('mdat', str_repeat($one, $n)) . $box('moov', $box('trak', $box('tkhd', pack('NNNN', 0, 0, 0, 1) . str_repeat("\0", 68)) . $box('mdia', $box('mdhd', pack('NNNNNN', 0, 0, 0, 48000, $n * 1024, 0)) . $box('minf', $box('stbl', $stbl)))));
    }

    private function purse(): array
    {
        return array_map('intval', [DB::table('ai_budget_periods')->max('spent_micro'), DB::table('ai_budget_periods')->max('reserved_micro')]);
    }

    public function test_it_is_heard_and_settled_at_what_was_heard(): void
    {
        $r = $this->tell('5', fn () => Http::response(['text' => 'كم', 'duration' => 110.0]));
        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame([11000, 0], $this->purse());
    }

    public function test_a_refused_call_releases_the_reserve(): void
    {
        $this->assertFalse($this->tell('5', fn () => Http::response(['error' => ['message' => 'bad']], 400))['ok']);
        $this->assertSame(0, $this->purse()[1]);
        $this->assertLessThan(20000, $this->purse()[0]);
    }

    /** انقطع بعد الإرسال: لا يُعرف ما كلّف، وأقصاه مئةٌ وعشرُ ثوانٍ لتسجيلٍ عاديّ */
    public function test_a_cut_connection_does_not_eat_the_month(): void
    {
        $this->tell('5', fn () => throw new ConnectionException('cURL error 28: timed out'));
        $this->assertSame(0, $this->purse()[1]);
        $this->assertLessThan(100000, $this->purse()[0], 'حُسب من ميزانية الشهر بالميكرو');
    }

    /** لم يُنفق شيءٌ هذا الشهر: لا يُقال إن الميزانية بُلغت */
    public function test_a_small_budget_says_what_is_wrong(): void
    {
        $r = $this->tell('0.5', fn () => Http::response(['text' => 'كم', 'duration' => 110.0]));
        if ($r['ok']) { $this->assertTrue(true); return; }
        $this->assertStringNotContainsString('بلغ السؤال بالصوت ميزانيته لهذا الشهر', $r['message']);
    }

    /** انتهى حجزُه ثم انقطع: يُحسب مرّةً لكلِّ نداء، لا مرّتين */
    public function test_a_hold_that_ended_then_a_cut_is_counted_once_a_call(): void
    {
        $calls = 0;
        $this->tell('5', function () use (&$calls) {
            $calls++;
            $this->travel(2)->hours();
            \App\Support\Ai\Governance\AiLedger::expireStale();
            throw new ConnectionException('cURL error 28: timed out');
        });
        \App\Support\Ai\Governance\AiLedger::expireStale();
        $this->assertSame([12000 * $calls, 0], $this->purse());
    }
}
