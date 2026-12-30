<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Client;
use App\Models\Company;
use App\Models\ShareLink;
use App\Support\Collaboration\ChunkedUpload;
use App\Support\Ops\Health;
use App\Support\Security\Scanning\ClamAv;
use App\Support\Security\Scanning\FileScanner;
use App\Support\Security\Scanning\FileScans;
use App\Support\Security\Scanning\ScanVerdict;
use App\Support\Security\SecurityPosture;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as R;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/**
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Platform/UploadedFilesAreScannedTest.php
 *
 * مع فاحصٍ موصول لا يدخل ملفٌّ لم يقل فيه كلمتَه، وما وجد فيه شيئاً لا يفتحه أحد. وبلا فاحصٍ يُقال إن الملفات
 * لا تُفحص. وما يقوله ClamAV يُقرأ من خادمٍ صغيرٍ يتكلّم لغتَه: صمتٌ يُحسب «نظيفاً» أسوأُ ما قد يقع هنا.
 */
class UploadedFilesAreScannedTest extends TestCase
{
    use InteractsWithMobileAuth;

    private const MARK = 'INVENTED-MARK-THIS-SCANNER-OBJECTS-TO';

    /** @var list<resource> */
    private array $daemons = [];

    private string $disk = '';

    /** أبوابُ الملفات تقرأ `storage_path('app')` مباشرةً، فالقرصُ كلُّه يُنقل لا مُحوّلُه وحدَه */
    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = sys_get_temp_dir() . '/hub-scan-' . bin2hex(random_bytes(6));
        mkdir($this->disk . '/app', 0777, true);
        $this->app->useStoragePath($this->disk);
        config(['filesystems.disks.local.root' => $this->disk . '/app']);
        Storage::forgetDisk('local');
        $this->seedCore();
    }

    protected function tearDown(): void
    {
        foreach ($this->daemons as $d) {
            proc_terminate($d);
            proc_close($d);
        }
        (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($this->disk);
        parent::tearDown();
    }

    /** فاحصٌ جوابُه بيد الاختبار: يجد العلامةَ حيث كانت */
    private function connect(): object
    {
        $s = new class(self::MARK) implements FileScanner
        {
            public bool $answers = true;

            public string $version = '1.4.7/27500/';

            public ?string $says = null;

            public bool $tells = true;

            public int $asked = 0;

            public int $greeted = 0;

            public function __construct(private string $mark) {}

            public function scan(string $path): ScanVerdict
            {
                $this->asked++;
                $bytes = (string) file_get_contents($path);

                return match (true) {
                    ! $this->answers => ScanVerdict::silent(),
                    $bytes === 'TOO-LARGE' => ScanVerdict::tooLarge('ClamAV'),
                    str_contains($bytes, $this->mark) => ScanVerdict::infected('ClamAV', 'Invented.Mark-1', $this->version),
                    default => ScanVerdict::clean('ClamAV', $this->version),
                };
            }

            public function tellsWhatItLeft(): bool
            {
                return $this->tells;
            }

            public function about(): ?array
            {
                $this->greeted++;

                return $this->answers ? ['engine' => 'ClamAV', 'version' => $this->says ?? $this->version . now()->format('D M d H:i:s Y')] : null;
            }
        };
        $this->app->instance(FileScanner::class, $s);

        return $s;
    }

    private function bad(string $name = 'عقد.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n" . self::MARK);
    }

    private function good(string $name = 'عقد.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\nكلامٌ عاديّ");
    }

    private function attach(Client $c, UploadedFile $f)
    {
        return $this->actingAs($this->owner)->from('/')->post(route('att.store'), ['module' => 'clients', 'record_id' => $c->id, 'file' => $f]);
    }

    /** مرفقٌ حُفظ قبل وصل الفاحص */
    private function kept(Client $c, string $bytes, string $path): Attachment
    {
        Storage::disk('local')->put($path, $bytes);

        return Attachment::create(['module' => 'clients', 'record_id' => $c->id, 'disk' => 'local', 'path' => $path, 'original_name' => 'قديم.pdf', 'mime' => 'application/pdf', 'size' => strlen($bytes)]);
    }

    public function test_a_file_the_scanner_objects_to_is_refused_and_nothing_of_it_is_kept(): void
    {
        $this->connect();
        $c = Client::create(['name' => 'عميل']);
        $f = $this->bad('سري-اسم-العميل.pdf');
        $tmp = $f->getRealPath();

        $this->attach($c, $f)->assertRedirect('/')->assertSessionHasErrors('file');
        $this->assertStringContainsString('Invented.Mark-1', session('errors')->first('file'));
        $this->assertSame(0, Attachment::count());
        $this->assertSame([], Storage::disk('local')->allFiles('hub'));
        $this->assertFileDoesNotExist($tmp);

        $row = DB::table('audits')->where('action', FileScans::AUDIT_DOOR)->sole();
        $this->assertStringContainsString('sha256', (string) $row->after);
        $told = DB::table('notifications_hub')->where('user_id', $this->owner->id)->where('text', 'like', '%Invented.Mark-1%')->pluck('text');
        $this->assertCount(1, $told);
        $this->assertStringNotContainsString('سري-اسم-العميل', $told[0]);
        $this->assertStringNotContainsString('سري-اسم-العميل', json_encode($row, JSON_UNESCAPED_UNICODE));
    }

    public function test_a_clean_file_says_that_it_was_scanned_and_one_without_a_scanner_says_that_it_was_not(): void
    {
        $c = Client::create(['name' => 'عميل']);
        $this->attach($c, $this->good())->assertSessionHasNoErrors();
        $this->assertSame('pending', Attachment::sole()->av_status);
        $this->assertNull(Attachment::sole()->scanned_at);
        $row = collect(SecurityPosture::checks())->firstWhere('key', 'file_scanner');
        $this->assertSame(['wn', 'غير موصول'], [$row['tone'], $row['value']]);
        $this->assertArrayNotHasKey('files', Health::check()['components']);

        $this->connect();
        $this->attach($c, $this->good('ثان.pdf'))->assertSessionHasNoErrors();
        $second = Attachment::where('original_name', 'ثان.pdf')->sole();
        $this->assertSame(['clean', 'ClamAV'], [$second->av_status, $second->av_engine]);
        $this->assertNotNull($second->scanned_at);
        $page = $this->get(route('m.show', ['clients', $c->id]))->assertOk()->getContent();
        $this->assertSame(1, substr_count($page, 'لم يُفحص'));
        $this->assertSame('ok', collect(SecurityPosture::checks())->firstWhere('key', 'file_scanner')['tone']);
        $files = Health::check()['components']['files'];
        $this->assertSame(Health::HEALTHY, $files['status']);
        $this->assertStringContainsString('بقي بلا فحص ملف واحد', $files['why']);
    }

    /** خادمٌ لم تُنزَّل له تعريفاتٌ يجيب «ClamAV 1.5.5» وحدَها، فلا يُعرض سليماً */
    public function test_a_scanner_whose_definitions_are_old_or_undated_is_not_called_healthy(): void
    {
        $s = $this->connect();
        $row = fn () => collect(SecurityPosture::checks())->firstWhere('key', 'file_scanner');
        $this->assertSame('ok', $row()['tone']);

        foreach (['1.5.5' => 'ولا يقول تاريخ تعريفاته', '1.4.7/27100/Tue Nov 03 09:14:02 2020' => 'تعريفاته قديمة، من 2020-11-03', '' => 'أضف AlertExceedsMax yes'] as $version => $says) {
            $s->says = $version ?: null;
            $s->tells = $version !== '';
            $this->assertSame('wn', $row()['tone'], $version);
            $this->assertStringContainsString($says, $row()['fix']);
            $files = Health::check()['components']['files'];
            $this->assertSame(Health::DEGRADED, $files['status']);
            $this->assertStringContainsString($says, $files['why']);
        }
    }

    public function test_while_the_scanner_is_silent_nothing_enters_and_somebody_is_told_once(): void
    {
        $s = $this->connect();
        $s->answers = false;
        $c = Client::create(['name' => 'عميل']);
        $told = fn () => DB::table('notifications_hub')->where('user_id', $this->owner->id)->where('text', 'like', '%فاحص الملفات لا يجيب%')->count();

        $this->attach($c, $this->good())->assertSessionHasErrors('file');
        $this->attach($c, $this->good())->assertSessionHasErrors('file');
        $this->assertSame(0, Attachment::count());
        $this->assertSame(0, $told(), 'إعادةُ تشغيلٍ تمرّ في ثوانٍ ليست عطلاً');

        $this->travel(3)->minutes();
        $this->attach($c, $this->good())->assertSessionHasErrors('file');
        $this->attach($c, $this->good())->assertSessionHasErrors('file');
        $this->assertSame(1, $told());
        $this->assertSame(1, DB::table('audits')->where('action', FileScans::AUDIT_SILENT)->count());
        $this->assertSame(Health::UNAVAILABLE, Health::check()['components']['files']['status']);
        $this->assertSame('bad', collect(SecurityPosture::checks())->firstWhere('key', 'file_scanner')['tone']);

        $s->answers = true;
        $this->attach($c, $this->good())->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('audits')->where('action', FileScans::AUDIT_BACK)->count());
        $this->assertSame(1, Attachment::count());
    }

    /** خادمٌ غائبٌ يُنتظر ثوانيَ عند كلِّ سؤال، وصفحةُ المالك و`/healthz` تسألان عن حاله كلَّ مرّة */
    public function test_a_scanner_that_is_away_is_waited_for_once_in_half_a_minute(): void
    {
        $s = $this->connect();
        $s->answers = false;
        foreach ([1, 2, 3] as $_) $this->assertSame(Health::UNAVAILABLE, Health::check()['components']['files']['status']);
        $this->assertSame(1, $s->greeted);

        $this->travel(31)->seconds();
        $s->answers = true;
        $this->assertSame(Health::HEALTHY, Health::check()['components']['files']['status']);
        $this->assertSame(2, $s->greeted);
    }

    public function test_a_file_larger_than_the_scanner_takes_is_refused_and_says_why(): void
    {
        $this->connect();
        $this->attach(Client::create(['name' => 'عميل']), UploadedFile::fake()->createWithContent('كبير.pdf', 'TOO-LARGE'))->assertSessionHasErrors('file');
        $this->assertStringContainsString('لا يستطيع فاحص الملفات قراءته كله', session('errors')->first('file'));
    }

    public function test_a_file_in_pieces_is_scanned_once_it_is_whole(): void
    {
        $s = $this->connect();
        $c = Client::create(['name' => 'عميل']);
        $body = "%PDF-1.4\n" . self::MARK;

        // الويب: العلامةُ موزّعةٌ على القطع فلا تُرى في واحدةٍ منها
        $uid = ChunkedUpload::token();
        foreach (str_split($body, 9) as $i => $part) {
            $this->actingAs($this->owner)->post('/uploads/chunk', ['uid' => $uid, 'i' => $i, 'chunk' => UploadedFile::fake()->createWithContent('part', $part)])->assertOk();
        }
        $this->assertSame(0, $s->asked);
        $this->from('/')->post(route('att.store'), ['module' => 'clients', 'record_id' => $c->id, '_chunk_file' => ['token' => $uid, 'name' => 'عقد.pdf']])->assertSessionHasErrors('file');
        $this->assertSame([1, 0], [$s->asked, Attachment::count()]);
        $this->assertNull(ChunkedUpload::claim($uid, 'عقد.pdf'), 'بقي الملفُّ المصابُ على القرص بعد رفضه');

        // الجوال
        $h = $this->bearer($this->mobileLogin($this->owner)['access_token']);
        $sess = $this->withHeaders($h)->postJson('/api/mobile/v1/files/upload-session', ['module' => 'clients', 'record_id' => $c->id, 'filename' => 'عقد.pdf'])->assertOk()->json('data.session');
        $parts = str_split($body, 9);
        foreach ($parts as $i => $part) {
            $this->withHeaders($h)->put("/api/mobile/v1/files/upload-session/{$sess}/chunk", ['i' => $i, 'chunk' => UploadedFile::fake()->createWithContent('c', $part)])->assertOk();
        }
        $this->withHeaders($h)->postJson("/api/mobile/v1/files/upload-session/{$sess}/complete", ['module' => 'clients', 'record_id' => $c->id, 'filename' => 'عقد.pdf', 'parts' => count($parts)])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertSame(0, Attachment::count());
    }

    /** كلُّ متحكّمٍ يأخذ ملفاً من الطلب بابُه يُفحص. وبابٌ جديدٌ ينساه يُسقط هذا */
    public function test_no_route_takes_a_file_that_was_not_scanned(): void
    {
        $seen = 0;
        foreach (Route::getRoutes() as $route) {
            /** @var R $route */
            if (array_intersect($route->methods(), ['POST', 'PUT', 'PATCH']) === [] || ! is_string($route->getAction('controller'))) continue;
            [$class, $method] = array_pad(explode('@', ltrim($route->getAction('controller'), '\\')), 2, '__invoke');
            if (! str_starts_with($class, 'App\\') || ! method_exists($class, $method) || ! self::takesAFile(new \ReflectionClass($class), $method)) continue;
            $seen++;
            $this->assertContains('files.scan', $route->gatherMiddleware(), "{$route->uri()} يأخذ ملفاً بلا فحص");
        }
        $this->assertGreaterThan(12, $seen, 'لم يُعرف بابٌ واحدٌ يأخذ ملفاً: القارئُ لا يرى');
    }

    /** وكلُّ بابٍ يقدّم ملفاً محفوظاً يسأل عن المصاب */
    public function test_no_door_hands_out_a_stored_file_without_asking(): void
    {
        $seen = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path())) as $f) {
            if ($f->getExtension() !== 'php') continue;
            $src = (string) file_get_contents((string) $f);
            foreach (preg_split('/\n    (?=(?:public|protected|private)[a-z ]* function )/', $src) as $body) {
                if (! preg_match('/response\(\)->(?:download|file)\((?:KeptFile::(?:at|toServe)\(\$abs|\$abs|\$kept)\b/', $body)) continue;
                $seen++;
                $this->assertMatchesRegularExpression('/FileScans::refuse\(|av_status === \'infected\'/', $body, basename((string) $f) . ' يقدّم ملفاً بلا سؤال: ' . substr($body, 0, 90));
            }
        }
        $this->assertGreaterThanOrEqual(8, $seen);
    }

    public function test_what_was_kept_before_the_scanner_is_scanned_at_night_and_the_infected_opens_for_nobody(): void
    {
        $c = Client::create(['name' => 'عميل']);
        $clean = $this->kept($c, 'سليم', 'hub/att/clean.pdf');
        $bad = $this->kept($c, self::MARK, 'hub/att/bad.pdf');
        Storage::disk('local')->put('hub/logo.png', self::MARK);
        Storage::disk('local')->put('public/hub/old-photo.png', self::MARK);   // قبل نقل الملفات إلى القرص الخاص
        Storage::disk('local')->put('hub/chunks/u1/half.part', self::MARK);
        foreach (['hub/logo.png', 'hub/old-photo.png'] as $logo) Company::create(['name_ar' => $logo])->forceFill(['logo_id' => $logo])->save();
        Storage::disk('local')->put('dataroom/deal.pdf', self::MARK);
        $link = ShareLink::create(['token' => 'tok-' . str_repeat('a', 40), 'title' => 'صفقة', 'path' => 'dataroom/deal.pdf', 'mime' => 'application/pdf', 'created_by' => $this->owner->id, 'created_at' => now()]);

        $this->artisan('hub:scan-files')->expectsOutputToContain('لا فاحص ملفات موصول')->assertSuccessful();
        $this->assertSame('pending', $bad->fresh()->av_status);

        $s = $this->connect();
        $this->artisan('hub:scan-files')->assertSuccessful();
        $this->assertSame(['clean', 'infected'], [$clean->fresh()->av_status, $bad->fresh()->av_status]);
        $this->assertSame(['dataroom/deal.pdf', 'hub/logo.png', 'hub/old-photo.png'], DB::table('file_scans')->where('state', 'infected')->orderBy('path')->pluck('path')->all());
        $this->assertSame(4, DB::table('audits')->where('action', FileScans::AUDIT_STORED)->count());

        $this->actingAs($this->owner);
        $this->get(route('att.dl', $bad->id))->assertStatus(423);
        $this->get(route('att.view', $bad->id))->assertStatus(423);
        $this->get(route('att.dl', $clean->id))->assertOk();
        $this->get(route('file.show', 'hub/logo.png'))->assertStatus(423);
        $this->get(route('file.show', 'hub/old-photo.png'))->assertStatus(423);
        $this->get(route('share.file', $link->token))->assertStatus(423);
        $page = $this->get(route('m.show', ['clients', $c->id]))->assertOk()->getContent();
        $this->assertStringContainsString('وجد فيه فحص الملفات برنامجاً خبيثاً', $page);
        $this->assertStringNotContainsString(route('att.dl', $bad->id), $page);

        // لا يُعاد إلى ما قيل فيه إلا بعد شهر، والمصابُ لا يُعاد إليه
        $asked = $s->asked;
        $this->artisan('hub:scan-files')->assertSuccessful();
        $this->assertSame($asked, $s->asked);
        $this->travel(31)->days();
        $this->artisan('hub:scan-files')->assertSuccessful();
        $this->assertSame($asked + 1, $s->asked);
    }

    /** شعارُ النظام يقدّمه خادمُ الويب نفسُه: لا يُقال «حُجب» عمّا لم يُحجب */
    public function test_the_systems_own_logo_is_not_said_to_be_blocked(): void
    {
        Storage::disk('local')->put('public/hub/branding/logo.png', self::MARK);
        $this->connect();
        $this->artisan('hub:scan-files')->assertSuccessful();
        $told = DB::table('notifications_hub')->where('user_id', $this->owner->id)->pluck('text')->all();
        $this->assertCount(1, $told);
        $this->assertStringContainsString('ارفع غيره من الإعدادات', $told[0]);
        $this->assertStringNotContainsString('حُجب الملف', $told[0]);
    }

    /** مجلّدٌ نُقل إلى قرصٍ أوسع ووُضع مكانَه رابط: ما فيه يُرفع ويُقدَّم، فيُفحص */
    public function test_the_night_reads_what_is_behind_a_linked_folder(): void
    {
        mkdir($this->disk . '/volume');
        mkdir($this->disk . '/app/hub');
        symlink($this->disk . '/volume', $this->disk . '/app/hub/inboxdocs');
        Storage::disk('local')->put('hub/inboxdocs/old.pdf', self::MARK);
        $this->connect();
        $this->artisan('hub:scan-files')->assertSuccessful();
        $this->assertSame(ScanVerdict::INFECTED, DB::table('file_scans')->where('path_hash', hash('sha256', 'hub/inboxdocs/old.pdf'))->value('state'));
    }

    public function test_a_night_the_scanner_is_silent_judges_nothing(): void
    {
        $a = $this->kept(Client::create(['name' => 'عميل']), self::MARK, 'hub/att/bad.pdf');
        $this->connect()->answers = false;
        $this->artisan('hub:scan-files')->assertFailed();
        $this->assertSame('pending', $a->fresh()->av_status);
        $this->assertNull($a->fresh()->scanned_at);
        $this->assertSame(0, DB::table('file_scans')->count());
    }

    public function test_what_clamav_says_is_a_word_only_when_it_is_one(): void
    {
        $av = new ClamAv($this->listening());
        $say = function (string $bytes) use ($av): ScanVerdict {
            $p = (string) tempnam(sys_get_temp_dir(), 'scan');
            file_put_contents($p, $bytes);
            try {
                return $av->scan($p);
            } finally {
                unlink($p);
            }
        };

        $clean = $say('كلامٌ عاديّ');
        $this->assertSame([ScanVerdict::CLEAN, 'ClamAV', '1.4.7/27500/Tue Dec 22 09:14:02 2026'], [$clean->state, $clean->engine, $clean->version]);
        // أكبرُ من قطعة إرسالٍ واحدة، والعلامةُ على حدّها
        $found = $say(str_repeat('a', 65536 - 10) . self::MARK . str_repeat('b', 90000));
        $this->assertSame([ScanVerdict::INFECTED, 'Invented.Mark-1'], [$found->state, $found->finding]);
        $this->assertSame(ScanVerdict::TOO_LARGE, $say('TOO-LARGE')->state);
        foreach (['BROKEN', 'HANGS-UP', 'HALF'] as $odd) $this->assertSame(ScanVerdict::SILENT, $say($odd)->state, $odd);
        $this->assertSame(ScanVerdict::CLEAN, $say('')->state);
        $this->assertSame(ScanVerdict::SILENT, (new ClamAv('127.0.0.1:1'))->scan(__FILE__)->state);

        // ما تركه لحدٍّ من حدوده ليس مصاباً ولا سليماً، ويُعرف إن كان يسكت عنه
        $this->assertSame([ScanVerdict::TOO_LARGE, null], [$say('OVER-A-LIMIT')->state, $say('OVER-A-LIMIT')->finding]);
        $this->assertTrue($av->tellsWhatItLeft());
        $this->assertFalse((new ClamAv($this->listening(quiet: true)))->tellsWhatItLeft());
        $this->assertFalse((new ClamAv('127.0.0.1:1'))->tellsWhatItLeft());
    }

    #[DataProvider('addresses')]
    public function test_a_file_is_sent_only_where_no_stranger_can_stand(string $address, bool $ok): void
    {
        $this->assertSame($ok, preg_match(ClamAv::ADDRESS_RE, $address) === 1);
        $key = str_replace('.', '_', 'files.scanner');
        $this->actingAs($this->owner)->from('/')->put(route('settings.update'), ['settings' => ['files.scanner' => $address], $key => $address]);
        if (! $ok) $this->assertFalse(FileScans::on(), 'حُفظ عنوانٌ عامّ');
    }

    public static function addresses(): array
    {
        return [
            'مقبس' => ['/run/clamav/clamd.ctl', true], 'محليّ' => ['127.0.0.1:3310', true], 'داخليّ' => ['10.0.4.9', true], 'حاوية' => ['clamav', true],
            'اسم داخليّ' => ['scan.corp.internal:3310', true], 'صعود' => ['/run/../etc/x', false], 'عامّ' => ['8.8.8.8:3310', false], 'اسم عامّ' => ['scan.example.com', false],
            'رقم واحد' => ['134744072', false], 'ستّ عشريّ' => ['0x08080808', false], 'بيانات السحابة' => ['169.254.169.254', false], 'خارج المدى' => ['172.32.0.1', false],
        ];
    }

    /** @param list<string> $asked أيأخذ ملفاً من الطلب بنفسه أو بدالّةٍ أخرى من صنفه؟ */
    private static function takesAFile(\ReflectionClass $class, string $method, array $asked = []): bool
    {
        $m = $class->getMethod($method);
        if ($m->getFileName() !== $class->getFileName() || in_array($method, $asked, true)) return false;
        $src = implode('', array_slice((array) file((string) $m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
        if (preg_match("/->file\(|->hasFile\(|->allFiles\(|filesFromRequest\(|validateUpload\(|[\[,]\s*'file'\s*[,\]]/", $src) === 1) return true;
        preg_match_all('/(?:\$this->|self::)(\w+)\(/', $src, $calls);
        foreach (array_unique($calls[1]) as $called) if ($class->hasMethod($called) && self::takesAFile($class, $called, [...$asked, $method])) return true;

        return false;
    }

    /** خادمٌ يجيب كما يجيب `clamd`، ويقول أين يسمع */
    private function listening(bool $quiet = false): string
    {
        $answers = <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0');
            fwrite(STDOUT, stream_socket_get_name($server, false) . "\n");
            $take = static function ($line, int $many): string {
                for ($bytes = ''; strlen($bytes) < $many; $bytes .= $more) {
                    $more = fread($line, $many - strlen($bytes));
                    if ($more === false || $more === '') return $bytes;
                }

                return $bytes;
            };
            while ($line = @stream_socket_accept($server, 30)) {
                $command = stream_get_line($line, 64, "\0");
                if ($command === 'zVERSION') fwrite($line, "ClamAV 1.4.7/27500/Tue Dec 22 09:14:02 2026\0");
                if ($command === 'zINSTREAM') {
                    for ($bytes = ''; ($many = unpack('N', $take($line, 4))[1]) > 0; $bytes .= $take($line, $many));
                    fwrite($line, match (true) {
                        str_contains($bytes, $argv[1]) => "stream: Invented.Mark-1 FOUND\0",
                        $bytes === 'OVER-A-LIMIT' => "stream: Heuristics.Limits.Exceeded.MaxFileSize FOUND\0",
                        $argv[2] === '' && substr_count($bytes, "PK\x05\x06") > 100 => "stream: Heuristics.Limits.Exceeded.MaxRecursion FOUND\0",
                        $bytes === 'TOO-LARGE' => "INSTREAM size limit exceeded. ERROR\0",
                        $bytes === 'BROKEN' => "stream: Can't allocate memory ERROR\0",
                        $bytes === 'HALF' => 'stream: O',
                        $bytes === 'HANGS-UP' => '',
                        default => "stream: OK\0",
                    });
                }
                fclose($line);
            }
            PHP;
        $this->daemons[] = proc_open([PHP_BINARY, '-r', $answers, '--', self::MARK, $quiet ? 'quiet' : ''], [1 => ['pipe', 'w']], $pipes) ?: self::fail('لم يبدأ الخادمُ الصغير');

        return trim((string) fgets($pipes[1]));
    }
}
