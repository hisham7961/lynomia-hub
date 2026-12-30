<?php

namespace Tests\Feature\Review17;

use App\Models\VaultSecret;
use App\Support\Documents\Sealing\SealedFile;
use App\Support\Security\SecurityPosture;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * الفقدُ بتبديل المفتاح: الأمرُ ومركزُ الأمان يقولان «احذف السابق»، وعلى الخادم ما لا يُفتح إلا به.
 */
class RekeyLossTest extends ReviewCase
{
    private const DELETE_IT = 'احذف السابق';

    private function older(): array
    {
        return collect(SecurityPosture::checks())->firstWhere('key', 'older_key');
    }

    /** ملفٌّ مختومٌ لا يقرؤه مستخدمُ الأمر يُحسب «بلا ختم»، فلا يُعدّ ولا يُقال، ويُؤذن بحذف مفتاحه */
    public function test_ملف_مختوم_لا_يقرؤه_مستخدم_الامر_لا_يعد_ويقال_احذف_المفتاح_السابق(): void
    {
        $this->sealing();
        Storage::disk('local')->put('hub/contract.pdf', self::pdf());
        chmod($this->at('hub/contract.pdf'), 0);
        $this->newKey();

        [$code, $said] = $this->commandAsOrdinaryUser('hub:rekey --write');
        chmod($this->at('hub/contract.pdf'), 0600);
        $this->assertTrue((new SealedFile($this->at('hub/contract.pdf')))->underOlderKey(), 'الملفُّ ما زال بالمفتاح السابق');
        $this->assertStringNotContainsString(self::DELETE_IT, $said, 'أُذن بحذف المفتاح وملفٌّ لا يُفتح إلا به');
        $this->assertSame(1, $code, $said);
    }

    /** مجلّدٌ تحت `hub/` نُقل إلى قرصٍ أوسع ووُضع مكانَه رابط: يُختم ما يُرفع فيه، ولا يُنقل إلى المفتاح القائم ولا يُقال */
    public function test_ملفات_مختومة_خلف_رابط_رمزي_لا_تعد_ويقال_احذف_المفتاح_السابق(): void
    {
        mkdir($this->disk . '/bigger-volume');
        mkdir($this->at('hub'), 0777, true);
        symlink($this->disk . '/bigger-volume', $this->at('hub/att'));
        $this->sealing();
        Storage::disk('local')->put('hub/att/contract.pdf', self::pdf());
        $this->assertSealed('hub/att/contract.pdf', self::pdf());
        $this->newKey();

        [, $said] = $this->command('hub:rekey --write');
        $needsIt = (new SealedFile($this->at('hub/att/contract.pdf')))->underOlderKey();
        $this->assertFalse($needsIt && str_contains($said, self::DELETE_IT), 'أُذن بحذف المفتاح وملفٌّ لا يُفتح إلا به');
        $this->assertFalse($needsIt && str_contains($this->older()['fix'], 'احذف APP_PREVIOUS_KEYS'), 'والمركزُ يأذن به');
    }

    /**
     * بُدّل المفتاحُ ولم يُذكر السابق، ثم عُدّل عنوانُ سرٍّ في الخزنة: خطّافُ الحفظ يعمّي المعمّى مرّةً ثانية. ثم ذُكر
     * السابقُ كما يقول الكتيّب، فيقرأ الأمرُ الطبقةَ الخارجية وحدَها ويقول «اكتمل»، وما في داخلها لا يُفتح إلا بالسابق.
     */
    public function test_سر_عمي_مرتين_بمفتاحين_يعد_بالقائم_ويضيع_بحذف_السابق(): void
    {
        $v = VaultSecret::create(['title' => 'خادم', 'secret_cipher' => 'INVENTED-SECRET']);
        $old = $this->newKey(older: false);
        VaultSecret::findOrFail($v->id)->update(['title' => 'خادم الإنتاج']);
        $this->keys(Crypt::getKey(), [$old]);

        [, $said] = $this->command('hub:rekey --write');
        $this->keys(Crypt::getKey());
        $kept = VaultSecret::findOrFail($v->id)->secret_cipher;
        $this->assertTrue($kept === 'INVENTED-SECRET' || ! str_contains($said, self::DELETE_IT), 'قيل «احذف السابق»، ولم يبق بعد حذفه ما يفتح السرّ');
    }

    /** نُزع السابقُ قبل أن يكتمل: الأسرارُ لا تُفتح، والأمرُ عدّها، ومركزُ الأمان يقول «سليم» */
    public function test_نزع_المفتاح_قبل_الاكتمال_ومركز_الامان_يقول_سليم(): void
    {
        VaultSecret::create(['title' => 'خادم', 'secret_cipher' => 'INVENTED-SECRET']);
        $this->newKey(older: false);
        [$code, $said] = $this->command('hub:rekey');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('بقي كما هو: 1.', $said);
        $this->command('hub:rekey --write');
        $this->assertNotSame('ok', $this->older()['tone'], 'سرٌّ لا يفتحه مفتاحٌ على هذا الخادم، والمركزُ يقول إن كلَّ شيءٍ سليم');
    }

    /**
     * النسخةُ التزايديّة (rsync وrclone) تعرف ما تغيّر بحجمه وتاريخه. وإعادةُ الختم تُبقي الاثنين كما كانا، فلا يُنقل شيء،
     * وتبقى نسخةُ خارج الخادم كلُّها بالمفتاح السابق بعد أن حُذف: من استعادها لا يفتح ملفّاً واحداً.
     */
    public function test_نسخة_تزايدية_بعد_التبديل_لا_ترى_ما_اعيد_ختمه_فتبقى_بالمفتاح_المحذوف(): void
    {
        $this->sealing();
        Storage::disk('local')->put('hub/contract.pdf', self::pdf());
        touch($this->at('hub/contract.pdf'), 1_700_000_000);
        $seen = function (): array {
            clearstatcache();

            return [filesize($this->at('hub/contract.pdf')), filemtime($this->at('hub/contract.pdf'))];
        };
        $before = $seen();
        $this->newKey();
        $this->assertSame(0, $this->command('hub:rekey --write')[0]);
        $this->assertFalse((new SealedFile($this->at('hub/contract.pdf')))->underOlderKey());
        $this->assertNotSame($before, $seen(), 'تغيّر المحتوى كلُّه، ولا شيءَ يقول للنسخ إنه تغيّر');
    }

    /** نسخةُ القاعدة من قبل التبديل استُعيدت بعد أن اكتمل: ما فيها بالمفتاح السابق، والمركزُ يقول «احذفه» بعدِّ أمس */
    public function test_استعيدت_نسخة_قديمة_ومركز_الامان_يقول_احذف_السابق_بعد_الامس(): void
    {
        $v = VaultSecret::create(['title' => 'خادم', 'secret_cipher' => 'INVENTED-SECRET']);
        $backup = DB::table('vault_secrets')->where('id', $v->id)->value('secret_cipher');
        $this->newKey();
        $this->assertSame(0, $this->command('hub:rekey --write')[0]);
        DB::table('vault_secrets')->where('id', $v->id)->update(['secret_cipher' => $backup]);
        $this->assertStringNotContainsString('احذف APP_PREVIOUS_KEYS', $this->older()['fix']);
    }
}
