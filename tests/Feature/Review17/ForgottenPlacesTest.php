<?php

namespace Tests\Feature\Review17;

use App\Models\Attachment;
use App\Models\Client;
use App\Support\Documents\Sealing\SealedFile;
use App\Support\Security\SecurityPosture;
use Illuminate\Support\Facades\Storage;

/** نصٌّ مقروءٌ على القرص، ومركزُ الأمان يقول إن الختمَ اكتمل */
class ForgottenPlacesTest extends ReviewCase
{
    private function tone(): string
    {
        return (string) collect(SecurityPosture::checks())->firstWhere('key', 'files_sealed')['tone'];
    }

    /** `FileController` يقدّم `public/hub/x` باسم `hub/x`، والفحصُ الليليُّ يعرفه، والختمُ لا يعرفه ولا يذكره */
    public function test_مستند_قديم_تحت_public_hub_يبقى_مقروءا_ولا_يعد_والمركز_يقول_اكتمل(): void
    {
        $path = $this->at('public/hub/contract.pdf');
        mkdir(dirname($path), 0777, true);
        file_put_contents($path, self::pdf());
        Client::create(['name' => 'عميل', 'logo_id' => 'hub/contract.pdf']);
        $this->sealing();
        [, $said] = $this->command('hub:seal-files --write');
        $this->assertTrue(SealedFile::is($path) || $this->tone() !== 'ok', "المستندُ مقروءٌ على القرص. {$said}");
    }

    /** حزمةُ مرفقاتٍ مفكوكةٌ لم تُرسَل (قُتلت العمليةُ أثناء الإرسال): لا تُمحى حتى يطلب أحدٌ حزمةً أخرى */
    public function test_حزمة_مقروءة_لم_ترسل_تبقى_على_القرص_ولا_يمحوها_عمل_الليل(): void
    {
        $this->sealing();
        $c = Client::create(['name' => 'عميل']);
        $this->kept($c, self::pdf());
        $zip = $this->actingAs($this->owner)->get(route('att.zip', ['clients', $c->id]))->assertOk()->baseResponse->getFile()->getPathname();
        touch($zip, time() - 3 * 86400);
        $this->command('hub:seal-files --write');
        $this->command('hub:automation');
        clearstatcache();
        $this->assertFalse(is_file($zip), 'أرشيفُ المستندات مقروءٌ على القرص منذ ثلاثة أيام');
    }

    /** الكتيّب: «ما يُختم … وملفاتُ التقارير». وما أُنجز منها قبل التشغيل لا يُختم ليلاً ولا يُعدّ */
    public function test_ملف_تقرير_انجز_قبل_التشغيل_يبقى_مقروءا_ولا_يعد(): void
    {
        Storage::disk('local')->put('report-exports/u/sales.csv', self::LINE);
        $this->sealing();
        [, $said] = $this->command('hub:seal-files --write');
        $this->assertTrue(SealedFile::is($this->at('report-exports/u/sales.csv')) || $this->tone() !== 'ok', "ملفُّ التقرير مقروءٌ على القرص. {$said}");
    }

    /** «قبل الرجوع إلى إصدارٍ أقدم افعل هذا أوّلاً»: ملفُّ التقرير يبقى مختوماً ولا يُقال، والإصدارُ القديم لا يعرفه */
    public function test_فتح_المختوم_قبل_الرجوع_يترك_ملفات_التقارير_مختومة_ويقول_نجح(): void
    {
        Storage::disk('local')->put('report-exports/u/sales.csv', self::LINE);
        $this->sealing();
        $this->assertTrue(\App\Support\Documents\Sealing\Resealing::seal($this->at('report-exports/u/sales.csv')));
        $this->sealing(false);
        [$code] = $this->command('hub:seal-files --open');
        $this->assertTrue($code !== 0 || ! SealedFile::is($this->at('report-exports/u/sales.csv')), 'قيل نجح، وملفُّ التقرير ما زال مختوماً');
    }
}
