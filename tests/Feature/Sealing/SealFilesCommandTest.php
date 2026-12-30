<?php

namespace Tests\Feature\Sealing;

use App\Models\Client;
use App\Support\Documents\Sealing\Resealing;
use App\Support\Documents\Sealing\SealedFile;
use App\Support\Documents\Sealing\Sealing;
use App\Support\Security\SecurityFindings;
use App\Support\Security\SecurityPosture;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Platform/StoredFilesAreSealedTest.php (ما كان قبل الختم)
 *
 * ما حُفظ قبل تشغيل الختم يُختم كلَّ ليلة، وكلُّ ملفٍّ يبقى كاملاً في كلِّ لحظة، ومركزُ الأمان يقول كم بقي.
 */
class SealFilesCommandTest extends SealingCase
{
    /** ملفّان كُتبا قبل الختم، ومعهما ما لا يُختم */
    private function before(): void
    {
        Storage::disk('local')->put('hub/att/contract.pdf', self::pdf(200_000));
        Storage::disk('local')->put('dataroom/deal.pdf', self::pdf());
        Storage::disk('local')->put('agent-releases/agent.exe', self::LINE);
        Storage::disk('local')->put('hub/chunks/u/half.part', self::LINE);
        chmod($this->at('hub/att/contract.pdf'), 0640);
        touch($this->at('hub/att/contract.pdf'), 1_700_000_000);
        clearstatcache();
    }

    private function row(string $key = 'files_sealed'): array
    {
        return collect(SecurityPosture::checks())->firstWhere('key', $key);
    }

    public function test_without_an_option_it_counts_and_changes_nothing(): void
    {
        $this->before();
        $this->artisan('hub:seal-files')->expectsOutputToContain('مختوم: 0. بلا ختم: 2.')->assertSuccessful();
        $this->sealing();
        $this->artisan('hub:seal-files')->expectsOutputToContain('بلا ختم: 2.')->assertFailed();
        $this->assertSame(self::pdf(200_000), file_get_contents($this->at('hub/att/contract.pdf')));
        $this->assertSame(0, DB::table('audits')->whereIn('action', [Sealing::AUDIT_SEALED, Sealing::AUDIT_OPENED])->count());
    }

    /** وإلا خُتم القديمُ وحُفظ الجديدُ مقروءاً، أو العكس */
    public function test_it_does_the_opposite_of_what_the_switch_says_to_nothing(): void
    {
        $this->before();
        $this->artisan('hub:seal-files --write')->expectsOutputToContain('الختم مطفأ')->assertFailed();
        $this->sealing();
        $this->artisan('hub:seal-files --open')->expectsOutputToContain('الختم يعمل')->assertFailed();
        $this->sealing(false);
        $this->artisan('hub:seal-files --write --open')->assertFailed();
        $this->assertSame(self::pdf(), file_get_contents($this->at('dataroom/deal.pdf')));
    }

    public function test_what_was_kept_before_is_sealed_once_and_stays_the_same_file(): void
    {
        $this->before();
        $this->sealing();
        $this->artisan('hub:seal-files --write')->expectsOutputToContain('خُتم الآن: 2.')->assertSuccessful();
        $this->assertSealed('hub/att/contract.pdf', self::pdf(200_000));
        $this->assertSealed('dataroom/deal.pdf', self::pdf());
        clearstatcache();
        $this->assertSame(0640, fileperms($this->at('hub/att/contract.pdf')) & 0777);
        $this->assertGreaterThan(1_700_000_000, filemtime($this->at('hub/att/contract.pdf')), 'التاريخُ القديم يُخفي عن النسخ التزايديّ أنّ الملفَّ خُتم');
        foreach (['agent-releases/agent.exe', 'hub/chunks/u/half.part'] as $not) $this->assertSame(self::LINE, file_get_contents($this->at($not)));

        $bytes = file_get_contents($this->at('dataroom/deal.pdf'));
        $this->artisan('hub:seal-files --write')->expectsOutputToContain('خُتم الآن: 0.')->assertSuccessful();
        $this->assertSame($bytes, file_get_contents($this->at('dataroom/deal.pdf')), 'خُتم المختومُ مرّةً ثانية');
        $row = DB::table('audits')->where('action', Sealing::AUDIT_SEALED)->sole();
        $this->assertStringNotContainsString('contract', json_encode($row, JSON_UNESCAPED_UNICODE));

        $this->sealing(false);
        $this->artisan('hub:seal-files --open')->expectsOutputToContain('فُتح الآن: 2.')->assertSuccessful();
        $this->assertSame([self::pdf(200_000), self::pdf()], [file_get_contents($this->at('hub/att/contract.pdf')), file_get_contents($this->at('dataroom/deal.pdf'))]);
    }

    /** ملفٌّ لا يُفتح يبقى كما هو ويُقال، ولا يوقف ما بعده */
    public function test_one_that_does_not_open_is_left_as_it_lies(): void
    {
        $this->sealing();
        Storage::disk('local')->put('hub/att/a.pdf', self::pdf());
        $this->sealing(false);
        Storage::disk('local')->put('hub/att/b.pdf', self::pdf());
        $this->sealing();
        $bytes = substr((string) file_get_contents($this->at('hub/att/a.pdf')), 0, -1);
        file_put_contents($this->at('hub/att/a.pdf'), $bytes);

        $this->artisan('hub:seal-files --write')->expectsOutputToContain('تغيّرت على القرص: 1')->expectsOutputToContain('  hub/att/a.pdf')->assertFailed();
        $this->assertSame($bytes, file_get_contents($this->at('hub/att/a.pdf')));
        $this->assertSealed('hub/att/b.pdf', self::pdf());
        $this->assertSame(['bad', '1'], [$this->row()['tone'], (string) $this->row()['n']]);
        $this->assertStringContainsString('APP_PREVIOUS_KEYS', $this->row()['fix']);
    }

    /** من بدّل الملفَّ أثناء ختمه أحقُّ به، وما تركه أمرٌ قُطع يُمحى بعد يوم */
    public function test_an_interrupted_or_overtaken_run_loses_nothing(): void
    {
        $this->before();
        $this->sealing();
        foreach (['old' => 2, 'new' => 0] as $name => $days) {
            file_put_contents($this->at("hub/att/{$name}.pdf.1a2b" . Resealing::BESIDE), 'نصفُه');
            touch($this->at("hub/att/{$name}.pdf.1a2b" . Resealing::BESIDE), time() - $days * 86400);
        }
        $this->artisan('hub:seal-files --write')->expectsOutputToContain('مختوم: 2. بلا ختم: 0.')->assertSuccessful();
        $this->assertSame([false, true], [is_file($this->at('hub/att/old.pdf.1a2b' . Resealing::BESIDE)), is_file($this->at('hub/att/new.pdf.1a2b' . Resealing::BESIDE))]);

        // مجلّدٌ لا يُكتب فيه: يبقى الملفُّ كما هو ويُقال. والمالكُ الأعلى يكتب في كلِّ مكان، فبلا مجلّد
        $this->assertFalse(Resealing::seal($this->at('hub/att/not-there.pdf')));
    }

    public function test_one_command_at_a_time(): void
    {
        $this->before();
        $this->sealing();
        $this->assertSame(0, Resealing::alone(function () {
            $this->artisan('hub:seal-files --write')->expectsOutputToContain('يعمل الآن')->assertFailed();
            $this->artisan('hub:rekey --write')->expectsOutputToContain('يعمل الآن')->assertFailed();

            return 0;
        }));
        $this->assertFalse(SealedFile::is($this->at('dataroom/deal.pdf')));
        $this->artisan('hub:seal-files --write')->assertSuccessful();
    }

    /** لمن لا طرفيةَ له على خادمه: يعمل كلَّ ليلةٍ ما دام مشغّلاً، ولا يعمل وهو مطفأ */
    public function test_it_runs_every_night_while_it_is_switched_on(): void
    {
        $job = collect($this->app->make(Schedule::class)->events())->sole(fn ($e) => str_contains((string) $e->command, 'hub:seal-files --write'));
        $this->assertFalse($job->filtersPass($this->app));
        $this->sealing();
        $this->assertTrue($job->filtersPass($this->app));
    }

    public function test_the_security_centre_says_where_it_stands(): void
    {
        $this->before();
        $this->assertSame(['wn', 'مطفأ'], [$this->row()['tone'], $this->row()['value']]);
        $this->sealing();
        $this->assertStringContainsString('يُختم هذه الليلة', $this->row()['fix']);
        $this->artisan('hub:seal-files')->assertFailed();
        $this->assertSame(['wn', '2'], [$this->row()['tone'], (string) $this->row()['n']]);
        $this->artisan('hub:seal-files --write')->assertSuccessful();
        $this->assertSame(['ok', ''], [$this->row()['tone'], $this->row()['fix']]);
        $this->assertArrayHasKey('files_sealed', SecurityFindings::SEVERITY_BY_CODE);
        $this->assertArrayHasKey('older_key', SecurityFindings::SEVERITY_BY_CODE);
        // ومن غاب أمرُه ليلتين لا يُقال له «اكتمل» بما كان
        $this->travel(27)->hours();
        $this->assertSame('wn', $this->row()['tone']);
    }

    /** من أطفأ الختمَ لا يعدّ له أمرُه شيئاً. وما بقي مختوماً ولا يُفتح يعدّه أمرُ المفتاح كلَّ ليلة، فيُقال */
    public function test_a_sealed_file_that_does_not_open_is_told_after_the_switch_is_off(): void
    {
        $this->sealing();
        Storage::disk('local')->put('hub/att/a.pdf', self::pdf());
        $this->sealing(false);
        $this->newKey(older: false);
        $this->artisan('hub:rekey --write')->assertFailed();
        $this->assertSame(['bad', '1'], [$this->row()['tone'], (string) $this->row()['n']]);
        $this->assertSame('ok', $this->row('older_key')['tone'], 'لا سرَّ ضاع: العطلُ في سطر الملفات وحدَه');
    }

    /** ملفُّ التقرير يُكتب صفحةً صفحةً ثم يُختم، ويُفحص المختومُ ليلاً كما يُفحص المقروء */
    public function test_the_nightly_scan_reads_what_is_sealed(): void
    {
        $this->sealing();
        $c = Client::create(['name' => 'عميل']);
        $good = $this->kept($c, 'سليم', 'hub/att/good.pdf');
        $bad = $this->kept($c, self::pdf(), 'hub/att/bad.pdf');
        $odd = $this->kept($c, 'تغيّر', 'hub/att/odd.pdf');
        file_put_contents($this->at($odd->path), substr((string) file_get_contents($this->at($odd->path)), 0, -1));
        $this->app->instance(\App\Support\Security\Scanning\FileScanner::class, new class(self::LINE) implements \App\Support\Security\Scanning\FileScanner
        {
            public function __construct(private string $mark) {}

            public function scan(string $path): \App\Support\Security\Scanning\ScanVerdict
            {
                return str_contains((string) file_get_contents($path), $this->mark) ? \App\Support\Security\Scanning\ScanVerdict::infected('ClamAV', 'Invented.Mark-1', '1') : \App\Support\Security\Scanning\ScanVerdict::clean('ClamAV', '1');
            }

            public function tellsWhatItLeft(): bool
            {
                return true;
            }

            public function about(): ?array
            {
                return ['engine' => 'ClamAV', 'version' => '1'];
            }
        });
        $this->artisan('hub:scan-files')->assertSuccessful();
        $this->assertSame(['clean', 'infected'], [$good->fresh()->av_status, $bad->fresh()->av_status]);
        $this->assertNotSame('clean', $odd->fresh()->av_status, 'قيل «سليم» عن ملفٍّ لم يُقرأ');
    }
}
