<?php

namespace Tests\Feature\Review17;

use Closure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Psr\Log\NullLogger;
use Tests\Feature\Sealing\SealingCase;

/**
 * مراجعةٌ مستقلّة لختم الملفات وتبديل المفتاح. كلُّ اختبارٍ هنا يقول عيباً قائماً، فيسقط حتى يُصلَح.
 */
abstract class ReviewCase extends SealingCase
{
    /** @return array{0: int, 1: string} رمزُ الخروج وما طُبع. وأمرٌ سقط باستثناءٍ رمزُه 255 */
    protected function command(string $line): array
    {
        try {
            $code = Artisan::call($line);

            return [$code, Artisan::output()];
        } catch (\Throwable $e) {
            return [255, 'سقط الأمر: ' . get_class($e) . ': ' . $e->getMessage()];
        }
    }

    /**
     * الأمرُ كما يشغّله مستخدمٌ عاديّ: المالكُ الأعلى يقرأ كلَّ ملفٍّ فلا يُرى معه عطلُ صلاحية. فيُشغَّل في عمليةٍ فرعيةٍ
     * تترك صلاحيتَها كلَّها، وتُقتل بعد أن تجيب: لا تُغلق اتصالَ القاعدة الذي يشاركها فيه الاختبار.
     *
     * @return array{0: int, 1: string}
     */
    protected function commandAsOrdinaryUser(string $line): array
    {
        if (! function_exists('posix_geteuid') || ! function_exists('pcntl_fork')) $this->markTestSkipped('يلزم امتدادا posix وpcntl');
        if (posix_geteuid() !== 0) return $this->command($line);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->disk, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $f) {
            if ($f->isDir() && ! $f->isLink()) chmod((string) $f, 0777);
        }
        chmod($this->disk, 0777);
        $answer = $this->disk . '/answer.json';
        touch($answer);
        chmod($answer, 0666);

        $child = pcntl_fork();
        if ($child === 0) {
            Log::swap(new NullLogger);   // وسجلُّ التطبيق ليس له
            posix_setgid(65534);
            posix_setuid(65534);
            file_put_contents($answer, json_encode($this->command($line), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            posix_kill(posix_getpid(), SIGKILL);
        }
        pcntl_waitpid($child, $status);
        $said = json_decode((string) file_get_contents($answer), true);
        $this->assertIsArray($said, 'لم يُجب الأمر');

        return $said;
    }

    /** لا ملفَّ يكبر عن هذا: الكتابةُ بعده تُردّ كما يردّها قرصٌ امتلأ */
    protected function withRoomFor(int $bytes, Closure $do): mixed
    {
        if (! function_exists('posix_setrlimit') || ! function_exists('pcntl_signal')) $this->markTestSkipped('يلزم امتدادا posix وpcntl');
        Log::swap(new NullLogger);   // سجلُّ التطبيق نفسُه قد يكون أكبرَ من الحدّ
        [$soft, $hard] = self::limit('filesize');
        pcntl_signal(SIGXFSZ, SIG_IGN);
        posix_setrlimit(POSIX_RLIMIT_FSIZE, $bytes, $hard);

        try {
            return $do();
        } finally {
            posix_setrlimit(POSIX_RLIMIT_FSIZE, $soft, $hard);
            pcntl_signal(SIGXFSZ, SIG_DFL);
        }
    }

    /** حدُّ العملية: الليّنُ ثم الصلب. و`posix_getrlimit(رقم)` لا تعرفها PHP 8.2 @return array{0: int, 1: int} */
    protected static function limit(string $of): array
    {
        $all = posix_getrlimit();
        $is = fn (string $key): int => $all["{$key} {$of}"] === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $all["{$key} {$of}"];

        return [$is('soft'), $is('hard')];
    }
}
