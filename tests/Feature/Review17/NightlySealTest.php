<?php

namespace Tests\Feature\Review17;

use App\Support\Documents\Sealing\Resealing;
use App\Support\Documents\Sealing\SealedFile;
use App\Support\Security\SecurityPosture;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * الختمُ الليليّ: ملفٌّ واحدٌ لا يُقرأ أو لا مكانَ له يوقف كلَّ ما بعده، وكلَّ ليلة، والناسُ يظنّونه مختوماً.
 */
class NightlySealTest extends ReviewCase
{
    private function row(): array
    {
        return collect(SecurityPosture::checks())->firstWhere('key', 'files_sealed');
    }

    /** الكتيّب: «بقي كما هو … ملفاتٌ يملكها مستخدمٌ آخر». والواقعُ أن الأمرَ يسقط عند أوّلها */
    public function test_ملف_واحد_لا_يقرؤه_مستخدم_الامر_يوقف_ختم_كل_ما_بعده(): void
    {
        foreach (['a', 'b', 'c'] as $name) Storage::disk('local')->put("hub/{$name}.pdf", self::pdf());
        chmod($this->at('hub/a.pdf'), 0);
        foreach (posix_geteuid() === 0 ? ['b', 'c'] : [] as $name) {
            chown($this->at("hub/{$name}.pdf"), 65534);
            chgrp($this->at("hub/{$name}.pdf"), 65534);
        }
        $this->sealing();

        [, $said] = $this->commandAsOrdinaryUser('hub:seal-files --write');
        $this->assertTrue(SealedFile::is($this->at('hub/b.pdf')) && SealedFile::is($this->at('hub/c.pdf')), "بقي ما بعده مقروءاً على القرص. {$said}");
        $this->assertStringContainsString('بقي كما هو: 1.', $said);
    }

    /** الرسالة: «بقي كما هو … لا مكان على القرص». والواقعُ أن الأمرَ يسقط، فلا يُختم صغيرٌ يسعه المكان */
    public function test_ملف_لا_مكان_له_على_القرص_يوقف_ختم_كل_ما_بعده(): void
    {
        Storage::disk('local')->put('hub/a-big.pdf', self::pdf(400_000));
        Storage::disk('local')->put('hub/b.pdf', self::pdf());
        $this->sealing();

        [, $said] = $this->withRoomFor(300_000, fn () => $this->command('hub:seal-files --write'));
        $this->assertSame(self::pdf(400_000), file_get_contents($this->at('hub/a-big.pdf')), 'ضاع الكبير');
        $this->assertSame([], glob($this->at('hub/*' . Resealing::BESIDE)), 'بقي نصفُه بجانبه');
        $this->assertTrue(SealedFile::is($this->at('hub/b.pdf')), "بقي ما بعده مقروءاً على القرص. {$said}");
        $this->assertStringContainsString('بقي كما هو: 1.', $said);
    }

    /** وكذلك تبديلُ المفتاح: عمودُ «لم يُكتب» لا يُبلَغ، والأمرُ يسقط عند أوّل ملفٍّ لا مكانَ له */
    public function test_ملف_لا_مكان_له_يوقف_نقل_ما_بعده_الى_المفتاح_القائم(): void
    {
        $this->sealing();
        Storage::disk('local')->put('hub/a-big.pdf', self::pdf(400_000));
        Storage::disk('local')->put('hub/b.pdf', self::pdf());
        $this->newKey();

        [, $said] = $this->withRoomFor(300_000, fn () => $this->command('hub:rekey --write'));
        $this->assertSame(self::pdf(400_000), Storage::disk('local')->get('hub/a-big.pdf'), 'ضاع الكبير');
        $this->assertFalse((new SealedFile($this->at('hub/b.pdf')))->underOlderKey(), "بقي ما بعده بالمفتاح السابق. {$said}");
        $this->assertStringContainsString('بقي كما هو: 1.', $said);
    }

    /** ملفّاتٌ خلف رابطٍ رمزيٍّ تبقى مقروءة، ولا تُعدّ، ومركزُ الأمان يقول «اكتمل» */
    public function test_ملفات_خلف_رابط_رمزي_تبقى_مقروءة_ولا_تعد_والمركز_يقول_اكتمل(): void
    {
        mkdir($this->disk . '/bigger-volume');
        mkdir($this->at('hub'), 0777, true);
        symlink($this->disk . '/bigger-volume', $this->at('hub/att'));
        Storage::disk('local')->put('hub/att/contract.pdf', self::pdf());
        $this->sealing();
        [, $said] = $this->command('hub:seal-files --write');
        $this->assertTrue(SealedFile::is($this->at('hub/att/contract.pdf')) || $this->row()['tone'] !== 'ok', "على القرص مستندٌ مقروء، والمركزُ يقول إن الختمَ اكتمل. {$said}");
    }

    /** الكتيّب: «فمن انقطع يُعاد تشغيلُه بلا خوف». والواقعُ أن القفلَ يبقى ستَّ ساعاتٍ بعد من قُطع، ويُقال «يعمل الآن» */
    public function test_امر_قطع_في_منتصفه_لا_يعاد_تشغيله_ست_ساعات_ويقال_يعمل_الان(): void
    {
        if (! function_exists('pcntl_fork')) $this->markTestSkipped('يلزم امتدادُ pcntl');
        config(['cache.default' => 'file', 'cache.stores.file.path' => $this->disk . '/cache', 'cache.stores.file.lock_path' => $this->disk . '/cache']);
        Cache::clearResolvedInstances();
        $this->app->forgetInstance('cache');
        Storage::disk('local')->put('hub/a.pdf', self::pdf());
        $this->sealing();

        // أمرٌ حقيقيٌّ يأخذ القفلَ ثم يُقتل، كمن ضغط Ctrl-C أو نفدت ذاكرتُه
        $child = pcntl_fork();
        if ($child === 0) {
            Resealing::alone(function () {
                posix_kill(posix_getpid(), SIGKILL);

                return 0;
            });
        }
        pcntl_waitpid($child, $status);
        $this->assertTrue(pcntl_wifsignaled($status));

        $this->travel(2)->hours();
        [$code, $said] = $this->command('hub:seal-files --write');
        $this->assertSame(0, $code, $said);
        $this->assertTrue(SealedFile::is($this->at('hub/a.pdf')));
    }
}
