<?php

namespace Tests\Feature\Review17;

use App\Models\Client;
use App\Support\Ai\Sources\ProjectSources;
use App\Support\Documents\Sealing\KeptFile;
use App\Support\Documents\Sealing\SealedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** ما يُقدَّم لغير حقيقته: معمّىً كأنه مقروء، وملفٌّ باسم غيره، ومستندٌ لم يُقرأ مرّةً فلا يُقرأ بعدها */
class MisreadTest extends ReviewCase
{
    /**
     * المختومُ يُعرف بثمانيةِ بايتاتٍ في أوّله ولا شيءَ غيرها. فإن تلف واحدٌ منها عُدّ مقروءاً: يصل المعمّى بـ200
     * ويُقيَّد تنزيلاً، ثم يختمه الليلُ فوق ما هو فيُعدّ سليماً. والقاعدةُ تحفظ طولَ الأصل، ولا أحدَ يسألها.
     */
    public function test_مختوم_تلفت_علامته_يرسل_معمى_ب200_ويقيد_تنزيلا(): void
    {
        $this->sealing();
        $a = $this->kept(Client::create(['name' => 'عميل']), self::pdf());
        file_put_contents($this->at($a->path), 'X' . substr((string) file_get_contents($this->at($a->path)), 1));

        $status = $this->actingAs($this->owner)->get(route('att.dl', $a->id))->getStatusCode();
        $this->assertSame([423, 0], [$status, DB::table('download_log')->count()]);
    }

    /** لا يُربط الختمُ بهويّة الملفّ: من يكتب على القرص بلا المفتاح يضع عقدَ عميلٍ مكانَ عقدِ آخر، ويُفتح باسمه */
    public function test_ملف_مختوم_وضع_مكان_ملف_اخر_يفتح_باسمه_بلا_كشف(): void
    {
        $this->sealing();
        $mine = $this->kept(Client::create(['name' => 'عميل']), "%PDF-1.4\nعقدُ هذا العميل", 'hub/att/mine.pdf');
        $other = $this->kept(Client::create(['name' => 'عميل آخر']), self::pdf(), 'hub/att/other.pdf');
        $mine->forceFill(['checksum' => hash('sha256', "%PDF-1.4\nعقدُ هذا العميل")])->save();
        copy($this->at($other->path), $this->at($mine->path));

        $this->assertSame(423, $this->actingAs($this->owner)->get(route('att.dl', $mine->id))->getStatusCode());
    }

    /** ليلةٌ غاب فيها المفتاحُ السابق تكفي: تُحفظ «تعذّرت» ببصمةِ الملفّ، وما لم تتغيّر البصمةُ لا يُقرأ ثانيةً */
    public function test_مستند_تعذر_فتحه_ليلة_غاب_المفتاح_لا_يقرؤه_الذكاء_بعد_عودته(): void
    {
        $project = (string) Str::uuid();
        DB::table('projects')->insert(['id' => $project, 'name' => 'مشروع', 'status' => 'قيد التنفيذ', 'created_at' => now(), 'updated_at' => now()]);
        $this->sealing();
        $a = $this->kept(Client::create(['name' => 'عميل']), 'نطاقُ العمل: ' . self::LINE, 'hub/att/scope.txt', 'text/plain');
        $a->forceFill(['module' => 'projects', 'record_id' => $project, 'checksum' => hash('sha256', 'نطاقُ العمل: ' . self::LINE)])->save();
        $read = function () use ($project, $a) {
            ProjectSources::run($project, sites: false);

            return DB::table('attachment_texts')->where('attachment_id', $a->id)->value('status');
        };

        $was = $this->newKey(older: false);
        $this->assertSame('failed', $read());
        $this->keys($was);
        $this->assertSame('ok', $read());
    }

    /** نسخةُ المختوم المفكوكةُ تُمحى بإغلاقها. فمن قُتل وهي مفتوحةٌ (مهلةُ خادم الويب، أو ذاكرةٌ ضاقت) تركها مقروءةً، ولا يمحوها عملُ الليل */
    public function test_طلب_قتل_وفي_يده_نسخة_مفكوكة_يتركها_مقروءة_ولا_يمحوها_عمل_الليل(): void
    {
        if (! function_exists('pcntl_fork')) $this->markTestSkipped('يلزم امتدادُ pcntl');
        $line = 'LEFT-' . bin2hex(random_bytes(12));
        $this->sealing();
        $a = $this->kept(Client::create(['name' => 'عميل']), "%PDF-1.4\n" . $line);
        $child = pcntl_fork();
        if ($child === 0) {
            KeptFile::plainly($this->at($a->path), fn () => posix_kill(posix_getpid(), SIGKILL));
        }
        pcntl_waitpid($child, $status);
        $this->assertTrue(pcntl_wifsignaled($status));

        // أينما وُضعت: في مؤقّت الخادم أو على قرص التطبيق
        $left = function () use ($line): array {
            clearstatcache();
            $all = [...(glob(sys_get_temp_dir() . '/*') ?: []), ...array_map('strval', iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->disk, \FilesystemIterator::SKIP_DOTS)), false))];

            return array_values(array_filter($all, fn (string $p) => is_file($p) && is_readable($p) && filesize($p) < 4096 && str_contains((string) file_get_contents($p), $line)));
        };
        $found = $left();
        foreach ($found as $p) touch($p, time() - 3 * 86400);
        $this->command('hub:seal-files --write');
        $this->command('hub:automation');
        $still = $left();
        array_map('unlink', $still);
        $this->assertCount(0, $still, 'نسخةٌ مقروءةٌ من مستندٍ مختومٍ بقيت على الخادم ثلاثةَ أيام');
    }

    /** نسخةٌ مفتوحةٌ لكلِّ مرفقٍ حتى تُغلق الحزمة. وحدُّ الملفات المفتوحة لعمليةٍ واحدةٍ 1024 في الغالب: سجلٌّ مرفقاتُه أكثرُ لا تُنزَّل حزمتُه */
    public function test_حزمة_مرفقاتها_اكثر_من_حد_الملفات_المفتوحة_تسقط_بعد_الختم(): void
    {
        if (! function_exists('posix_setrlimit') || ! is_dir('/proc/self/fd')) $this->markTestSkipped('يلزم امتدادُ posix و/proc');
        $c = Client::create(['name' => 'عميل']);
        foreach (range(1, 60) as $i) $this->kept($c, self::pdf(), "hub/att/{$i}.pdf");
        $zip = function () use ($c): int {
            $was = posix_getrlimit(POSIX_RLIMIT_NOFILE);
            $hard = $was[1] === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $was[1];
            posix_setrlimit(POSIX_RLIMIT_NOFILE, count(scandir('/proc/self/fd')) + 30, $hard);

            try {
                return $this->actingAs($this->owner)->get(route('att.zip', ['clients', $c->id]))->getStatusCode();
            } finally {
                posix_setrlimit(POSIX_RLIMIT_NOFILE, $was[0] === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $was[0], $hard);
            }
        };
        $this->assertSame(200, $zip(), 'مقروءةً: لا يحتاج مقابضَ');
        $this->sealing();
        $this->assertSame(0, $this->command('hub:seal-files --write')[0]);
        $this->assertTrue(SealedFile::is($this->at('hub/att/60.pdf')));
        $this->assertSame(200, $zip());
    }
}
