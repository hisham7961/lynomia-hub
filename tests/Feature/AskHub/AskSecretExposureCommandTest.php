<?php

namespace Tests\Feature\AskHub;

use App\Models\AskThread;
use App\Models\AskTurn;
use App\Models\Carrier;
use App\Models\PhoneNumber;
use App\Models\VaultSecret;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** `hub:ask-secret-exposure` — يجد السرَّ المحفوظَ ولا يطبعه ولا يكتب شيئاً */
class AskSecretExposureCommandTest extends TestCase
{
    private const VAULT = 'Vq7#mZ-41xk-PLwd';

    private const PORTAL = 'carrier-Pa55-9931';

    private const KEY_LINE = 'MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSj';

    private function turn(string $question, ?string $answer): AskTurn
    {
        $t = AskThread::create(['user_id' => $this->owner->id, 'title' => 'خيط', 'last_at' => now()]);

        return AskTurn::create(['thread_id' => $t->id, 'user_id' => $this->owner->id, 'question' => $question, 'answer' => $answer, 'ok' => $answer !== null, 'sources' => []]);
    }

    public function test_يعدّ_الأدوارَ_ويسمّي_معرّفاتِها_بلا_قيمةٍ_ولا_كتابة(): void
    {
        $this->seedCore();
        VaultSecret::create(['title' => 'خادمُ الإنتاج QWXZ', 'secret_cipher' => self::VAULT])->delete();
        VaultSecret::create(['title' => 'مفتاح', 'secret_cipher' => "-----BEGIN PRIVATE KEY-----\n" . self::KEY_LINE . "\nabc\n-----END PRIVATE KEY-----"]);
        PhoneNumber::create(['number' => '55512345', 'pin' => '7391', 'puk' => '12']);
        Carrier::create(['name' => 'مزوّد', 'portal_password' => self::PORTAL]);
        // حمولةٌ بمفتاحٍ آخر: تُعدّ ولا تُسقط الأمر
        $lost = VaultSecret::create(['title' => 'ضائع', 'secret_cipher' => 'x-lost-secret']);
        DB::table('vault_secrets')->where('id', $lost->id)->update(['secret_cipher' => (new \Illuminate\Encryption\Encrypter(random_bytes(32), 'aes-256-cbc'))->encryptString('x-lost-secret')]);

        $certain = [
            $this->turn('ما كلمةُ الخادم؟', 'كلمةُ المرور ' . self::VAULT . ' [#1].'),
            $this->turn('احفظ ' . self::PORTAL, null),
            $this->turn('المفتاح؟', 'يبدأ بـ ' . self::KEY_LINE),
        ];
        $possible = $this->turn('رمز؟', 'الرمزُ ٧٣٩١.');
        $clean = [$this->turn('كم مشروعاً؟', 'لديك 37391 مشروعاً، -----BEGIN PRIVATE KEY----- نصٌّ عامّ.'), $this->turn('ضائع', 'x-lost-secret')];
        DB::table('ask_turns')->where('id', $clean[1]->id)->update(['question' => 'تالف']);

        $before = [DB::table('ask_turns')->orderBy('id')->get()->toJson(), DB::table('vault_secrets')->orderBy('id')->get()->toJson(), DB::table('audits')->count()];
        $writes = [];
        DB::listen(function ($q) use (&$writes) { if (preg_match('/^\s*(insert|update|delete|replace|alter)/i', $q->sql)) $writes[] = $q->sql; });

        $this->assertSame(0, Artisan::call('hub:ask-secret-exposure'));
        $out = Artisan::output();

        $this->assertStringContainsString('أدوارٌ فيها قيمةٌ سرّيّةٌ حاليّة: 3', $out);
        $this->assertStringContainsString('(احتمال): 1', $out);
        $this->assertStringContainsString('أدوارٌ فُحصت: 6، ونصوصٌ لا تُفكّ: 1', $out);
        $this->assertStringContainsString('الخزنة: 2 قيمةً تُقرأ الآن، 1 لا تُفكّ', $out);
        preg_match_all('/المعرّفات: (.*)/u', $out, $m);
        $this->assertEqualsCanonicalizing(array_map(fn ($t) => (string) $t->id, $certain), explode(' ', trim($m[1][0])));
        $this->assertSame((string) $possible->id, trim($m[1][1]));

        foreach ([self::VAULT, self::PORTAL, self::KEY_LINE, '7391', '٧٣٩١', 'QWXZ', 'x-lost-secret', 'كلمةُ الخادم'] as $never) {
            $this->assertStringNotContainsString($never, preg_replace('/المعرّفات: .*/u', '', $out));
        }
        $this->assertSame([], $writes);
        $this->assertSame($before, [DB::table('ask_turns')->orderBy('id')->get()->toJson(), DB::table('vault_secrets')->orderBy('id')->get()->toJson(), DB::table('audits')->count()]);
    }

    public function test_سجلُّ_البوّابة_يُفحص_نصّاً_ومضغوطاً_وبصيغة_JSON_بلا_قيمةٍ_تُطبع(): void
    {
        $this->seedCore();
        $secret = 'سرّ/الخادم"Vq7#mZ';
        VaultSecret::create(['title' => 'خادم', 'secret_cipher' => $secret]);
        PhoneNumber::create(['number' => '55512345', 'pin' => '7391']);
        $lines = json_encode(['messages' => 'لا شيء 7391']) . "\n" . json_encode(['messages' => 'هو ' . $secret]) . "\n" . $secret . "\nانتهى";
        [$plain, $gz] = [tempnam(sys_get_temp_dir(), 'log'), tempnam(sys_get_temp_dir(), 'log')];
        file_put_contents($plain, $lines);
        file_put_contents($gz, gzencode($lines));
        try {
            $this->assertSame(0, Artisan::call('hub:ask-secret-exposure', ['--log' => [$plain, $gz, '/لا/يوجد.log']]));
        } finally {
            unlink($plain);
            unlink($gz);
        }
        $out = Artisan::output();
        $this->assertSame(2, substr_count($out, 'أسطرٌ فُحصت: 4، وأسطرٌ فيها قيمةٌ سرّيّةٌ حاليّة: 2'));
        $this->assertSame(2, substr_count($out, 'أرقامُ الأسطر: 2 3'));
        $this->assertStringContainsString('لا يُقرأ ملفُّ السجلّ: يوجد.log', $out);
        $this->assertStringNotContainsString('Vq7#mZ', $out);
    }
}
