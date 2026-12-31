<?php

namespace Tests\Feature\Sealing;

use App\Models\Attachment;
use App\Models\Client;
use App\Models\Comment;
use App\Models\Company;
use App\Models\DmMessage;
use App\Models\ShareLink;
use App\Support\Ai\Sources\DocumentText;
use App\Support\Collaboration\ChunkedUpload;
use App\Support\Documents\Sealing\KeptFile;
use App\Support\Documents\Sealing\SealBroken;
use App\Support\Documents\Sealing\SealedFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/**
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Platform/StoredFilesAreSealedTest.php
 *
 * مع الختم لا يُقرأ مستندٌ من القرص بلا مفتاح التطبيق، ويفتحه من يحقّ له من كلِّ بابٍ كما رُفع. وما لا يُفتح يُقال
 * إنه لا يُفتح: لا صفحةُ عطل، ولا ملفٌّ ناقص، ولا أثرُ تنزيلٍ لم يقع.
 */
class SealedFilesTest extends SealingCase
{
    use InteractsWithMobileAuth;

    public function test_an_uploaded_document_is_sealed_on_the_disk_and_opens_through_the_attachment_doors(): void
    {
        $this->sealing();
        $c = Client::create(['name' => 'عميل']);
        $bytes = self::pdf(200_000);   // أكثرُ من قطعةٍ واحدة
        $this->actingAs($this->owner)->from('/')->post(route('att.store'), ['module' => 'clients', 'record_id' => $c->id, 'file' => UploadedFile::fake()->createWithContent('عقد.pdf', $bytes)])->assertSessionHasNoErrors();
        $a = Attachment::sole();
        $this->assertSealed($a->path, $bytes);
        $this->assertSame([strlen($bytes), hash('sha256', $bytes)], [(int) $a->size, $a->checksum]);

        $dl = $this->get(route('att.dl', $a->id))->assertOk()->assertHeader('Content-Length', (string) strlen($bytes));
        $this->assertSame($bytes, self::sent($dl));
        $view = $this->get(route('att.view', $a->id))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame($bytes, self::sent($view));

        // متصفّحٌ يطلب وسطَ الملف: عبر حدِّ القطعة، ومن آخره
        foreach ([[SealedFile::PART - 5, SealedFile::PART + 9], [strlen($bytes) - 7, strlen($bytes) - 1]] as [$from, $to]) {
            $part = $this->get(route('att.view', $a->id), ['Range' => "bytes={$from}-{$to}"])->assertStatus(206)->assertHeader('Content-Range', "bytes {$from}-{$to}/" . strlen($bytes));
            $this->assertSame(substr($bytes, $from, $to - $from + 1), self::sent($part));
        }

        $h = $this->bearer($this->mobileLogin($this->owner)['access_token']);
        foreach (['download', 'stream'] as $door) $this->assertSame($bytes, self::sent($this->withHeaders($h)->get("/api/mobile/v1/files/{$a->id}/{$door}")->assertOk()));
    }

    public function test_a_file_in_pieces_is_sealed_once_it_is_whole(): void
    {
        $this->sealing();
        $c = Client::create(['name' => 'عميل']);
        $uid = ChunkedUpload::token();
        foreach (str_split(self::pdf(), 9) as $i => $part) $this->actingAs($this->owner)->post('/uploads/chunk', ['uid' => $uid, 'i' => $i, 'chunk' => UploadedFile::fake()->createWithContent('part', $part)])->assertOk();
        $this->from('/')->post(route('att.store'), ['module' => 'clients', 'record_id' => $c->id, '_chunk_file' => ['token' => $uid, 'name' => 'عقد.pdf']])->assertSessionHasNoErrors();
        $this->assertSealed(Attachment::sole()->path, self::pdf());
        $this->assertSame([], glob($this->at('hub/chunks/*/*.part')) ?: [], 'بقيت القطعُ مقروءةً بعد لصقها');
    }

    public function test_a_file_in_a_field_of_a_record_and_one_sent_in_a_message(): void
    {
        $this->sealing();
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        Storage::disk('local')->put('hub/logo.png', $png);
        Company::create(['name_ar' => 'شركة'])->forceFill(['logo_id' => 'hub/logo.png'])->save();
        $this->actingAs($this->owner);
        // ونوعُه يُعرف من محتواه لا من بايتات ختمه، وإلا نُزِّلت الصورةُ بدل أن تُعرض
        $this->assertSame($png, self::sent($this->get(route('file.show', 'hub/logo.png'))->assertOk()->assertHeader('Content-Type', 'image/png')));

        $c = Client::create(['name' => 'عميل']);
        $this->post(route('comments.store'), ['module' => 'clients', 'record_id' => $c->id, 'body' => 'انظر', 'att' => UploadedFile::fake()->createWithContent('عقد.pdf', self::pdf())])->assertSessionHasNoErrors();
        $comment = Comment::query()->whereNotNull('att')->sole();
        $this->assertSealed($comment->att, self::pdf());
        $this->assertSame(self::pdf(), self::sent($this->get(route('file.show', $comment->att))->assertOk()));

        $h = $this->bearer($this->mobileLogin($this->owner)['access_token']);
        $shape = collect($this->withHeaders($h)->getJson("/api/mobile/v1/comments?module=clients&record_id={$c->id}")->assertOk()->json('data.comments'))->firstWhere('id', $comment->id)['attachment'];
        $this->assertSame([strlen(self::pdf()), 'application/pdf'], [$shape['size'], $shape['mime']]);
        $this->assertSame(self::pdf(), self::sent($this->withHeaders($h)->get($shape['download'])->assertOk()));
    }

    /** غرفةُ البيانات بلا دخول: ما يُنزَّل كما رُفع، و«عرض فقط» بعلامته محروقةً في الملف نفسه */
    public function test_a_shared_link_serves_the_document_and_burns_its_mark_into_a_view_only_one(): void
    {
        $this->sealing();
        $this->actingAs($this->owner)->from('/')->post(route('dataroom.store'), ['title' => 'صفقة', 'file' => UploadedFile::fake()->createWithContent('deal.pdf', self::pdf())])->assertSessionHasNoErrors();
        $open = ShareLink::sole();
        $this->assertSealed($open->path, self::pdf());
        $this->assertSame(self::pdf(), self::sent($this->get(route('share.file', $open->token) . '?dl=1')->assertOk()));

        $m = new \Mpdf\Mpdf(['tempDir' => $this->disk]);
        $m->WriteHTML('<p>Confidential</p>');
        $real = $m->Output('', \Mpdf\Output\Destination::STRING_RETURN);
        $im = imagecreatetruecolor(64, 40);
        ob_start();
        imagepng($im);
        foreach (['application/pdf' => $real, 'image/png' => (string) ob_get_clean()] as $mime => $bytes) {
            $path = 'dataroom/' . md5($mime);
            Storage::disk('local')->put($path, $bytes);
            $link = ShareLink::create(['token' => 'tok-' . str_pad(md5($mime), 40, 'a'), 'title' => 'صفقة', 'path' => $path, 'mime' => $mime, 'no_download' => true, 'created_by' => $this->owner->id, 'created_at' => now()]);
            $got = $this->get(route('share.file', $link->token))->assertOk()->assertHeader('Content-Type', $mime)->getContent();
            $this->assertStringStartsWith(substr($bytes, 0, 4), $got);
            $this->assertNotSame($bytes, $got);
        }
    }

    public function test_all_of_a_records_files_in_one_archive_and_the_archive_names_what_it_left_out(): void
    {
        $this->sealing();
        $c = Client::create(['name' => 'عميل']);
        $one = self::pdf() . bin2hex(random_bytes(16));
        $this->kept($c, $one, 'hub/att/one.pdf');
        $this->sealing(false);
        $this->kept($c, 'مقروء', 'hub/att/two.txt', 'text/plain');
        $this->sealing();
        $gone = $this->kept($c, 'ضاع', 'hub/att/gone.pdf');
        unlink($this->at($gone->path));
        $this->spoil($this->kept($c, 'تغيّر', 'hub/att/changed.pdf'));

        $r = $this->actingAs($this->owner)->get(route('att.zip', ['clients', $c->id]))->assertOk();
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($r->baseResponse->getFile()->getPathname()) === true);
        $this->assertSame([$one, 'مقروء', false], [$zip->getFromName('one.pdf'), $zip->getFromName('two.txt'), $zip->getFromName('changed.pdf')]);
        $left = (string) $zip->getFromName('لم يدخل الحزمة.txt');
        $this->assertStringContainsString('gone.pdf (غير موجود على القرص)', $left);
        $this->assertStringContainsString('changed.pdf (تعذّر فتحه)', $left);
        $zip->close();
        $this->assertSame(2, DB::table('download_log')->count());
        $this->assertSame([], array_filter(glob(sys_get_temp_dir() . '/php*') ?: [], fn (string $f) => @file_get_contents($f) === $one), 'بقيت نسخةٌ مفكوكةٌ على القرص');
    }

    public function test_the_reader_of_documents_reads_a_sealed_one(): void
    {
        $this->sealing();
        $c = Client::create(['name' => 'عميل']);
        $docx = (string) tempnam(sys_get_temp_dir(), 'docx');
        $zip = new \ZipArchive;
        $zip->open($docx, \ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<w:document><w:body><w:p><w:t>مدّةُ العقد سنتان</w:t></w:p></w:body></w:document>');
        $zip->close();
        $a = $this->kept($c, (string) file_get_contents($docx), 'hub/att/contract.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        unlink($docx);
        $this->assertTrue(SealedFile::is($this->at($a->path)));
        $this->assertSame(['ok', 'مدّةُ العقد سنتان'], [DocumentText::extract($a)['status'], DocumentText::extract($a)['text']]);
        $this->assertSame(['ok', 'نصٌّ مختوم'], array_slice(array_values(array_intersect_key(DocumentText::extract($this->kept($c, 'نصٌّ مختوم', 'hub/att/a.txt', 'text/plain')), ['status' => 1, 'text' => 1])), 0, 2));
    }

    /** يُعرف المختومُ من أوّله لا من الإعداد: من أطفأ الختمَ لم يفقد شيئاً، ومن شغّله يقرأ ما قبله */
    public function test_turning_it_on_or_off_closes_no_file(): void
    {
        $c = Client::create(['name' => 'عميل']);
        $before = $this->kept($c, self::pdf(), 'hub/att/before.pdf');
        $this->assertSame(self::pdf(), file_get_contents($this->at($before->path)), 'خُتم والختمُ مطفأ');
        $this->sealing();
        $during = $this->kept($c, self::pdf(), 'hub/att/during.pdf');
        $this->actingAs($this->owner);
        foreach ([true, false] as $on) {
            $this->sealing($on);
            foreach ([$before, $during] as $a) $this->assertSame(self::pdf(), self::sent($this->get(route('att.dl', $a->id))->assertOk()));
        }
        $this->assertSame(self::pdf(), file_get_contents($this->at($this->kept($c, self::pdf(), 'hub/att/after.pdf')->path)));
    }

    /** ما ليس مستنداً يبقى كما هو: حزمةُ الوكيل تُنزَّل كما وُقّعت، والقطعُ تُلصق، والاستيرادُ يُمحى */
    public function test_only_documents_are_sealed(): void
    {
        $this->sealing();
        foreach (['agent-releases/agent.exe', 'hub/chunks/u/0.part', 'hub/tmp/x.zip', 'imports/a.csv', 'backups/hub.json'] as $path) {
            Storage::disk('local')->put($path, 'كما هو');
            $this->assertSame('كما هو', file_get_contents($this->at($path)), $path);
        }
    }

    /** لا يُختم هناك شيء، فلا يُفكّ منه شيء: من سرق ملفّاً مختوماً ورفعه ملفَّ استيرادٍ أو قطعةَ رفعٍ لا يقرؤه له الخادم */
    public function test_a_stolen_sealed_file_is_not_opened_through_a_folder_where_nothing_is_sealed(): void
    {
        $this->sealing();
        Storage::disk('local')->put('hub/att/secret.pdf', self::pdf());
        $stolen = (string) file_get_contents($this->at('hub/att/secret.pdf'));
        foreach (['imports/a.csv', 'hub/chunks/u/0.part', 'hub/tmp/x.zip', 'agent-releases/agent.exe'] as $path) {
            Storage::disk('local')->put($path, $stolen);
            $this->assertSame($stolen, Storage::disk('local')->get($path), $path);
        }
    }

    /** مستندٌ أوّلُه كأوّل المختوم يُختم ولو أُطفئ الختم، وإلا قُرئ على أنه مختومٌ تلف. ويصل كما رُفع، ولو من أنبوب */
    public function test_a_document_that_begins_like_a_sealed_one_comes_back_as_it_was_sent(): void
    {
        $sent = "LHSEAL1\n" . self::LINE;
        Storage::disk('local')->put('hub/att/note.txt', $sent);
        $pipe = popen("printf 'LHSEAL1\\n" . self::LINE . "'", 'r');
        Storage::disk('local')->put('hub/att/piped.txt', $pipe);
        pclose($pipe);
        foreach (['note', 'piped'] as $name) $this->assertSealed("hub/att/{$name}.txt", $sent);

        // ومن فتح ما خُتم لا يكتبه مقروءاً، ويقول له الأمرُ لماذا
        $this->artisan('hub:seal-files --open')->expectsOutputToContain('بقي مختوماً: 2.')->assertSuccessful();
        foreach (['note', 'piped'] as $name) $this->assertSealed("hub/att/{$name}.txt", $sent);
    }

    public static function spoiled(): array
    {
        return ['تغيّر بايتٌ منه' => ['spoil'], 'قُصّ آخرُه' => ['cut'], 'خُتم بمفتاحٍ ليس هنا' => ['otherKey']];
    }

    #[DataProvider('spoiled')]
    public function test_one_that_does_not_open_says_so_at_every_door_and_nothing_is_logged_as_downloaded(string $how): void
    {
        $this->sealing();
        $c = Client::create(['name' => 'عميل']);
        $a = $this->kept($c, self::pdf(), 'hub/att/contract.pdf');
        Storage::disk('local')->put('dataroom/deal.pdf', self::pdf());
        $link = ShareLink::create(['token' => 'tok-' . str_repeat('b', 40), 'title' => 'صفقة', 'path' => 'dataroom/deal.pdf', 'mime' => 'application/pdf', 'created_by' => $this->owner->id, 'created_at' => now()]);
        $m = DmMessage::create(['thread_key' => DmMessage::threadKey($this->employee->id, $this->owner->id), 'from_id' => $this->employee->id, 'to_id' => $this->owner->id, 'body' => 'انظر', 'att' => 'hub/att/contract.pdf', 'created_at' => now()]);
        foreach (['hub/att/contract.pdf', 'dataroom/deal.pdf'] as $path) $this->{$how}($path);

        // لمن فتح رابطَ مشاركة: لا حديثَ عن مفاتيح ولا عن خادم
        $this->get(route('share.file', $link->token))->assertStatus(423)->assertSee(SealBroken::SAYS_OUTSIDE)->assertSee('الملف لا يُفتح')->assertDontSee('مفتاح');
        $h = $this->bearer($this->mobileLogin($this->owner)['access_token']);
        foreach (["files/{$a->id}/download", "files/{$a->id}/stream", "dm/messages/{$m->id}/attachment"] as $door) {
            $this->assertSame(SealBroken::SAYS, $this->withHeaders($h)->getJson("/api/mobile/v1/{$door}")->assertStatus(423)->json('error'), $door);
        }
        $this->actingAs($this->owner);
        foreach ([route('att.dl', $a->id), route('att.view', $a->id), route('file.show', 'hub/att/contract.pdf'), route('att.zip', ['clients', $c->id])] as $door) {
            $this->get($door)->assertStatus(423)->assertSee(SealBroken::SAYS);
        }
        $this->assertSame([0, 0], [DB::table('download_log')->count(), (int) $a->fresh()->downloads]);
        $this->assertSame('failed', DocumentText::extract($a)['status']);
        // والقائمةُ التي هو فيها تُفتح
        $this->get(route('m.show', ['clients', $c->id]))->assertOk()->assertSee('contract.pdf');
        $this->assertSame('', KeptFile::mime($this->at($a->path)));
    }

    /** حسابُ عميلٍ يفتح ملفَّ فاتورته: لا يُقال له «أبلغ مسؤول النظام» */
    public function test_a_client_is_told_in_words_of_a_client(): void
    {
        $this->sealing();
        $this->employee->forceFill(['account_type' => 'client'])->save();
        $u = $this->employee->fresh();
        $r = \Illuminate\Http\Request::create('/me');
        $r->setUserResolver(fn () => $u);
        $this->assertTrue($u->isClientAccount(), 'الاختبارُ لا يمثّل حسابَ عميل');
        $this->assertStringContainsString(SealBroken::SAYS_OUTSIDE, (string) (new SealBroken('x'))->render($r)->getContent());
    }

    /** من يأخذ مساراً خامّاً من القرص الخاصّ ليقرأ يمرّ بـ`KeptFile`، أو يُكتب هنا لِمَ لا يلزمه */
    public function test_no_code_reads_a_document_by_its_raw_path(): void
    {
        $why = [
            'ChunkedUpload.php' => 'القطعُ لا تُختم',
            'EndpointProtocolController.php' => 'حزمُ الوكيل لا تُختم',
            'EndpointReleaseController.php' => 'حزمُ الوكيل لا تُختم',
            'ImportController.php' => 'ملفُّ الاستيراد لا يُختم ويُمحى',
            'HubPrivatizeFiles.php' => 'ينقل ولا يقرأ',
            'HubBackup.php' => 'نسخُ القاعدة، ولها تعميتُها',
            'OpsController.php' => 'نسخُ القاعدة، ولها تعميتُها',
            'helpers.php' => 'أسماءُ نسخ القاعدة',
            'DocRenderer.php' => 'مجلّدُ عمل mPDF', 'Watermark.php' => 'مجلّدُ عمل mPDF',
            'Health.php' => 'أيُكتب في المجلّد؟',
            'DataRoomController.php::revoke' => 'يحذف ولا يقرأ',
            'PrivateRoute.php::certificateFile' => 'شهادةٌ عامّة لخادم أودو يقرؤها curl من القرص بنفسه، لا مستند',
            'ReportExporter.php::write' => 'يكتب الملفَّ وهو يُجهَّز، ويُختم حين يكتمل',
        ];
        $seen = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->getExtension() !== 'php' || str_contains((string) $f, '/Documents/Sealing/')) continue;
            foreach (preg_split('/\n    (?=(?:public|protected|private)[a-z ]* function )/', (string) file_get_contents((string) $f)) as $body) {
                if (! preg_match('/->path\(|storage_path\([\'"]app/', $body) || ! preg_match('/Storage::|self::disk\(\)|storage_path\(/', $body)) continue;
                $name = preg_match('/function (\w+)/', strtok($body, "\n") ?: '', $m) ? $m[1] : '';
                $seen[] = $here = basename((string) $f) . '::' . $name;
                $ok = isset($why[basename((string) $f)]) || isset($why[$here]) || preg_match('/KeptFile::|Resealing::|SealedFile::|is_file\(\$abs\) \? \$abs : null/', $body);
                $this->assertTrue((bool) $ok, "{$here} يأخذ مساراً خامّاً: إن قرأ المحتوى فمن KeptFile، وإلا فاكتب هنا لِمَ لا يلزمه");
            }
        }
        $this->assertGreaterThan(15, count($seen), 'لم يُعرف بابٌ واحد: القارئُ لا يرى');
    }

    private function spoil(Attachment|string $a): void
    {
        $path = $this->at(is_string($a) ? $a : $a->path);
        $bytes = (string) file_get_contents($path);
        $bytes[60] = $bytes[60] === 'x' ? 'y' : 'x';
        file_put_contents($path, $bytes);
        clearstatcache();
    }

    private function cut(string $path): void
    {
        file_put_contents($this->at($path), substr((string) file_get_contents($this->at($path)), 0, -3));
        clearstatcache();
    }

    private function otherKey(string $path): void
    {
        $key = \Illuminate\Support\Facades\Crypt::getKey();
        $this->keys(str_repeat('k', 32));
        $to = fopen($this->at($path), 'wb');
        SealedFile::seal([self::pdf()], $to);
        fclose($to);
        $this->keys($key);
        clearstatcache();
    }
}
