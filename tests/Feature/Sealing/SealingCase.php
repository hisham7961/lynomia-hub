<?php

namespace Tests\Feature\Sealing;

use App\Models\Attachment;
use App\Models\Client;
use App\Support\Documents\Sealing\SealedFile;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** قرصٌ خاصٌّ لكلِّ اختبار: أبوابُ الملفات تقرأ `storage_path('app')` مباشرةً، فيُنقل كلُّه لا مُحوّلُه وحدَه */
abstract class SealingCase extends TestCase
{
    protected const LINE = 'INVENTED-LINE-NOBODY-READS-ON-THE-DISK';

    protected string $disk = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = sys_get_temp_dir() . '/hub-seal-' . bin2hex(random_bytes(6));
        mkdir($this->disk . '/app', 0777, true);
        $this->app->useStoragePath($this->disk);
        config(['filesystems.disks.local.root' => $this->disk . '/app']);
        Storage::forgetDisk('local');
        $this->seedCore();
    }

    protected function tearDown(): void
    {
        (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($this->disk);
        parent::tearDown();
    }

    protected function sealing(bool $on = true): void
    {
        $this->hubSetting('files.sealed', $on ? '1' : '0');
    }

    protected function at(string $path): string
    {
        return $this->disk . '/app/' . $path;
    }

    protected static function pdf(int $pad = 0): string
    {
        return "%PDF-1.4\n" . self::LINE . "\n" . str_repeat('س', $pad);
    }

    /** مرفقُ عميلٍ كما يكتبه أيُّ بابِ رفع */
    protected function kept(Client $c, string $bytes, string $path = 'hub/att/contract.pdf', string $mime = 'application/pdf'): Attachment
    {
        Storage::disk('local')->put($path, $bytes);

        return Attachment::create(['module' => 'clients', 'record_id' => $c->id, 'disk' => 'local', 'path' => $path, 'original_name' => basename($path), 'mime' => $mime, 'size' => strlen($bytes)]);
    }

    /** ليس على القرص حرفٌ منه، ويُقرأ كاملاً */
    protected function assertSealed(string $path, string $holds): void
    {
        $this->assertTrue(SealedFile::is($this->at($path)), "{$path} على القرص بلا ختم");
        $this->assertStringNotContainsString(self::LINE, (string) file_get_contents($this->at($path)));
        $this->assertSame($holds, Storage::disk('local')->get($path));
    }

    /** المفتاحُ القائمُ يصير سابقاً، ويقوم غيرُه. وبلا ذكر السابق لا يُفتح ما عُمّي به */
    protected function newKey(bool $older = true): string
    {
        $was = Crypt::getKey();
        $this->keys(random_bytes(32), $older ? [$was] : []);

        return $was;
    }

    /** @param list<string> $older */
    protected function keys(string $key, array $older = []): void
    {
        config(['app.key' => 'base64:' . base64_encode($key), 'app.previous_keys' => array_map(fn (string $k) => 'base64:' . base64_encode($k), $older)]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstances();
        $this->assertInstanceOf(Encrypter::class, Crypt::getFacadeRoot());
        $this->assertSame($key, Crypt::getKey());
    }

    /** ما يصل المتصفّحَ فعلاً */
    protected static function sent(\Illuminate\Testing\TestResponse $r): string
    {
        ob_start();
        $r->baseResponse->sendContent();

        return (string) ob_get_clean();
    }
}
