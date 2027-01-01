<?php

namespace Tests\Feature\Law;

use App\Models\Attachment;
use App\Models\ComplianceFiling;
use App\Models\ComplianceItem;
use App\Models\EvidenceLink;
use App\Models\User;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyJudge;
use App\Support\Insights\Duties\Filings\FilingBook;
use App\Support\Insights\Duties\Filings\FilingDesk;
use App\Support\Insights\Duties\Proof;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** التقديمُ وكلُّ ما له (أوراقُه وإيصالاتُه وأسبابُه وقيودُه) لشركته من كلِّ باب، وورقتُه ككلامه، ولا يُحذف سجلُّه من تحته */
class FilingOwnedTest extends TestCase
{
    use FilingFixture;

    private const PAPER = 'إقرارُ-الأولى.pdf';

    private const RECEIPT = 'إيصالُ-الأولى.pdf';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFilings();
    }

    /** @return array<string, mixed> */
    private function row(?User $u = null): array
    {
        return FilingBook::forReader($u ?? $this->clerk, (string) $this->co->id)[0];
    }

    private function named(): ComplianceFiling
    {
        $this->actingAs($this->clerk);
        $f = FilingDesk::open($this->clerk, $this->item->id, $this->said(), $this->pdf('ورقةٌ-قديمة.pdf', 'قبل التصحيح'));
        $f = $this->decidedOn(FilingDesk::send($this->clerk, FilingDesk::write($this->clerk, $f, $this->said(), $this->pdf(self::PAPER))));

        return FilingDesk::record($this->clerk, $f, $this->pdf(self::RECEIPT, 'إيصالُ الجهة'), ['filed_on' => '2027-03-10']);
    }

    /** @param array<string, int> $rights */
    private function toSister(array $rights = ['v' => 1, 'e' => 1, 'attach' => 1]): User
    {
        foreach ([FilingBook::FEATURE, DutyBook::FEATURE] as $k) CompanyFeatures::set($this->owner, $k, (string) $this->sister->id, true, 'تجربة');
        $this->linked($this->entity(['name_ar' => 'كيانُ الشقيقة', 'registration_no' => '99']), $this->sister);
        $this->item->fresh()->update(['company_id' => $this->sister->id]);

        return $this->filer($rights, only: [(string) $this->sister->id]);
    }

    /** من يرى الخاصَّ، ومن يقرّر ما كتبه يراه مثلَه */
    private function seer(): User
    {
        $this->boss = $this->filer(['v' => 1, 'approve' => 1], self::READ + ['lawPrivate' => 1]);

        return $this->filer(law: self::READ + ['lawPrivate' => 1]);
    }

    private function remover(): User
    {
        return $this->person(self::READ, null, ['matrix' => ['compliance' => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]]]);
    }

    /** كلُّ بابٍ إلى ورقةٍ بعينها @return array<string, int> */
    private function doors(User $u, Attachment $a): array
    {
        $this->flushHeaders()->actingAs($u);
        $got = ['تنزيل' => $this->get(route('att.dl', $a->id))->getStatusCode(), 'معاينة' => $this->get(route('att.view', $a->id))->getStatusCode(), 'مسار' => $this->get('/files/' . $a->path)->getStatusCode()];
        $phone = $this->phone($u);
        foreach (['download', 'stream'] as $x) $got['هاتف ' . $x] = $phone->get("/api/mobile/v1/files/{$a->id}/{$x}")->getStatusCode();
        $this->flushHeaders();

        return $got;
    }

    /** ما يقرؤه من قيود السجلّ وفيه هذا الكلام @return list<string> */
    private function told(User $u, string $x): array
    {
        return Privilege::audits(DB::table('audits'), $u)->where('audits.record_id', $this->item->id)->orderBy('audits.id')->pluck('audits.name')->filter(fn ($n) => str_contains((string) $n, $x))->values()->all();
    }

    // ── لشركته ──

    public function test_everything_of_a_filing_is_shut_to_the_company_the_record_moved_to(): void
    {
        $f = $this->named();
        $papers = Attachment::where('record_id', $this->item->id)->orderBy('id')->get();
        $this->assertCount(3, $papers);
        $own = $this->paper('compliance', $this->item->id, 'ورقةُ السجلّ.txt', 'ليست من تقديم');
        $theirs = $this->toSister();
        foreach ($papers as $a) foreach ($this->doors($theirs, $a) as $door => $code) $this->assertContains($code, [403, 404], $a->original_name . ' من ' . $door);
        // وما ليس من تقديمٍ يتبع السجلَّ كما كان
        $this->assertSame(200, $this->actingAs($theirs)->get(route('att.dl', $own->id))->getStatusCode());

        $page = (string) $this->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->assertSee('ورقةُ السجلّ.txt')->getContent();
        $phone = $this->phone($theirs);
        $list = $this->words($phone->getJson('/api/mobile/v1/attachments?module=compliance&record_id=' . $this->item->id)->assertOk());
        $duty = $this->words($phone->getJson('/api/mobile/v1/ops/compliance/compliance/' . $this->item->id)->assertOk());
        $line = $this->words($phone->getJson('/api/mobile/v1/compliance/' . $this->item->id));
        foreach ($papers as $a) $phone->deleteJson('/api/mobile/v1/attachments/' . $a->id)->assertNotFound();
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer ' . $this->apiToken($theirs)]);
        $api = $this->words($this->getJson('/api/v1/compliance/' . $this->item->id)->assertOk());
        $this->flushHeaders()->actingAs($theirs);
        foreach (['الصفحة' => $page, 'مرفقات الهاتف' => $list, 'التزام الهاتف' => $duty, 'سجل الهاتف' => $line, 'api' => $api] as $where => $said) {
            foreach ([self::PAPER, self::RECEIPT, 'ورقةٌ-قديمة', 'تقديمُ الفترة'] as $x) $this->assertStringNotContainsString($x, $said, $where);
        }
        $zip = $this->get(route('att.zip', ['compliance', $this->item->id]))->assertOk();
        $z = new \ZipArchive;
        $this->assertTrue($z->open($zip->baseResponse->getFile()->getPathname()));
        $names = implode('|', array_map(fn (int $i) => (string) $z->getNameIndex($i), range(0, $z->numFiles - 1)));
        $z->close();
        foreach ([self::PAPER, self::RECEIPT, 'ورقةٌ-قديمة'] as $x) $this->assertStringNotContainsString($x, $names);
        foreach ($papers as $a) $this->delete(route('att.destroy', $a->id))->assertNotFound();
        $this->assertSame(4, Attachment::where('record_id', $this->item->id)->count());
        $this->assertSame(1, DocumentPolicy::outward(Attachment::query(), 'attachments')->where('record_id', $this->item->id)->count(), 'ولا تخرج إلى نموذجٍ ولا فهرس');

        // ولا يُسحب إيصالُها ولا يُعرف، ولا يُقال «له دليلٌ لا تراه»
        $e = Proof::read($theirs, 'compliance', $this->item->fresh());
        $this->assertSame([0, false], [$e['rows']->count(), $e['withheld']]);
        $this->assertStringNotContainsString('له دليلٌ لا تسمح', $page);
        $phone = $this->phone($theirs);
        $phone->deleteJson("/api/mobile/v1/ops/compliance/compliance/{$this->item->id}/evidence/{$f->receipt_id}", [], ['Idempotency-Key' => 'ka-1'])->assertNotFound();
        $this->flushHeaders()->actingAs($theirs);
        $this->assertNotNull($this->thrown(fn () => Proof::withdraw($theirs, 'compliance', $this->item->fresh(), (string) $f->receipt_id)));
        $this->assertNull(EvidenceLink::findOrFail($f->receipt_id)->withdrawn_at);
        // والملفُّ نفسُه يرفعه أهلُ الثانية فلا يُقال لهم إنه هنا
        Proof::upload($theirs, 'compliance', $this->item->fresh(), $this->pdf('ملفّنا.pdf', 'إيصالُ الجهة'), ['issued_at' => '2027-03-10']);
        $this->assertSame([true], array_column(Proof::of('compliance', [$this->item->id])[$this->item->id], 'stands'));
        $this->assertTrue($this->row()['done']);
    }

    private function thrown(callable $do): ?\Throwable
    {
        try {
            $do();
        } catch (\Throwable $x) {
            return $x;
        }

        return null;
    }

    public function test_the_former_company_still_opens_what_it_filed(): void
    {
        $f = $this->named();
        $this->toSister();
        $mine = $this->filer(only: [(string) $this->co->id]);
        $r = $this->row($mine);
        $this->assertSame([true, true, self::PAPER, self::RECEIPT], [$r['done'], $r['moved'], $r['paper']['name'], $r['receipt_file']['name']]);
        foreach ([$r['paper']['id'], $r['receipt_file']['id']] as $id) {
            $this->actingAs($mine)->get(route('att.dl', $id))->assertOk();
            $this->phone($mine)->get("/api/mobile/v1/files/{$id}/download")->assertOk();
            $this->flushHeaders();
        }
        $this->actingAs($mine)->get(route('compliance.board', ['company' => $this->co->id, 'tab' => 'filings']))->assertOk()->assertSee(route('att.dl', $r['receipt_file']['id']))->assertSee(route('att.dl', $f->paper_id));
        // ومن لا يقرأ سجلَّ التقديمات لا يفتحها، ولا من قُيّد بمشاريع
        foreach ([$this->filer(['v' => 0], only: [(string) $this->co->id]), tap($this->filer(only: [(string) $this->co->id]), fn (User $u) => $u->role->forceFill(['scope' => 'proj'])->save())->fresh()] as $u) {
            $this->assertNotSame(200, $this->actingAs($u)->get(route('att.dl', $f->paper_id))->getStatusCode());
        }
        CompanyFeatures::set($this->owner, FilingBook::FEATURE, (string) $this->co->id, false, 'تجربة');
        $this->assertNotSame(200, $this->actingAs($mine)->get(route('att.dl', $f->paper_id))->getStatusCode(), 'والميزةُ مطفأة');
    }

    public function test_the_history_of_a_filing_is_read_by_its_company_alone(): void
    {
        FilingDesk::giveBack($this->clerk, $this->waiting(), 'سببٌ يخصّ الأولى');
        $theirs = $this->toSister();
        $both = $this->filer(only: [(string) $this->co->id, (string) $this->sister->id]);
        $this->actingAs($both)->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->assertSee('سببٌ يخصّ الأولى');
        $this->actingAs($theirs)->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->assertDontSee('سببٌ يخصّ الأولى');
        $this->assertSame([], $this->told($theirs, 'تقديمُ الفترة'));
        $this->assertCount(3, $this->told($both, 'تقديمُ الفترة'));
        // وما كتبته الثانيةُ بعد النقل تقرؤه
        $this->actingAs($theirs);
        FilingDesk::open($theirs, $this->item->id, $this->said(), $this->pdf('ورقتُنا.pdf', 'ورقةُ الثانية'));
        $this->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->assertSee('ورقتُنا.pdf');
        $this->assertCount(1, $this->told($theirs, 'تقديمُ الفترة'));
        $mine = $this->filer(only: [(string) $this->co->id]);
        $this->assertCount(1, FilingBook::forReader($mine, (string) $this->co->id));
        $this->assertNotSame(200, $this->actingAs($mine)->get(route('att.dl', Attachment::where('original_name', 'ورقتُنا.pdf')->sole()->id))->getStatusCode());
    }

    /** الإيصالُ لا يُثبت التزامَ الثانية ولو قرأه من يصل الشركتين، ويُقال لماذا */
    public function test_a_receipt_of_the_former_does_not_count_here_and_says_why(): void
    {
        $f = $this->named();
        $this->toSister();
        $this->assertSame([], Proof::of('compliance', [$this->item->id])[$this->item->id]);
        $this->assertTrue(Proof::of('compliance', [$this->item->id], (string) $this->co->id)[$this->item->id][0]['stands']);
        $e = Proof::read($this->owner, 'compliance', $this->item->fresh());
        $this->assertSame([(string) $f->receipt_id, false], [$e['rows'][0]['id'], $e['withheld']]);
        $this->assertStringContainsString('شركةٍ كان لها السجلّ', (string) $e['rows'][0]['stale']);
        $this->assertNotSame(DutyJudge::OK, collect(DutyBook::forReader($this->owner, (string) $this->sister->id))->firstWhere('id', $this->item->id)['state']);
    }

    // ── الورقةُ ككلامها ──

    public function test_a_paper_left_unticked_opens_only_to_who_sees_the_private(): void
    {
        $this->clerk = $this->seer();
        $f = $this->named();
        $receipt = (string) EvidenceLink::findOrFail($f->receipt_id)->source_id;
        $plain = $this->filer();
        foreach (Attachment::where('record_id', $this->item->id)->orderBy('id')->get() as $a) foreach ($this->doors($plain, $a) as $door => $code) $this->assertContains($code, [403, 404], $a->original_name . ' من ' . $door);
        $this->actingAs($plain)->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->assertDontSee(self::PAPER)->assertDontSee(self::RECEIPT);
        $r = $this->row($plain);
        $this->assertSame([true, null, null], [$r['done'], $r['paper'], $r['receipt_file']]);
        $this->assertSame(0, DocumentPolicy::outward(Attachment::query(), 'attachments')->where('record_id', $this->item->id)->count());
        // ومن يراه يفتحها، ومن سُحبت منه رؤيتُه لا يفتحها بعدها
        foreach ([$f->paper_id, $receipt] as $id) $this->actingAs($this->clerk)->get(route('att.dl', $id))->assertOk();
        $lost = $this->clerk->role;
        $lost->forceFill(['matrix' => ['companies' => self::READ] + (array) $lost->matrix])->save();
        $this->assertNotSame(200, $this->actingAs($this->clerk->fresh())->get(route('att.dl', $f->paper_id))->getStatusCode());
        // حذفُها يكتب اسمَها في السجلّ: لا يقرؤه من لا يراها
        $this->actingAs($seer = $this->seer())->delete(route('att.destroy', $f->paper_id))->assertRedirect();
        $this->assertCount(1, $this->told($seer, self::PAPER));
        $this->assertSame([], $this->told($plain, self::PAPER));
    }

    public function test_the_tick_opens_and_shuts_the_paper_with_the_words(): void
    {
        $this->clerk = $this->seer();
        $plain = $this->filer();
        $opens = fn (ComplianceFiling $f) => $this->actingAs($plain)->get(route('att.dl', $f->paper_id))->getStatusCode() === 200;
        $f = $this->opened(['nothing_private' => '1']);
        $this->assertTrue($opens($f));
        DB::table('attachment_texts')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'attachment_id' => $f->paper_id, 'checksum' => 'x', 'status' => 'done', 'text' => 'نصُّ الورقة', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->clerk);
        FilingDesk::write($this->clerk, $f->fresh(), $this->said());
        $this->assertFalse($opens($f->fresh()));
        $this->assertSame(0, DB::table('attachment_texts')->where('attachment_id', $f->paper_id)->count(), 'بقي نصُّها المستخرج');
        // من لا يراها لا يفتحها بإعادة كتابة الكلام كلِّه، وورقتُه هو تُقرأ
        $this->actingAs($plain);
        FilingDesk::write($plain, $f->fresh(), $this->said());
        $this->assertFalse($f->fresh()->said_private);
        $this->assertFalse($opens($f->fresh()));
        FilingDesk::write($plain, $f->fresh(), $this->said(), $this->pdf('ورقتي.pdf', 'كتبها من لا يرى الخاصّ'));
        $this->assertTrue($opens($f->fresh()));
        $this->actingAs($this->clerk);
        FilingDesk::write($this->clerk, $f->fresh(), $this->said(['nothing_private' => '1']));
        $this->assertTrue($opens($f->fresh()));
    }

    // ── حذفُ السجلّ ──

    public function test_a_record_with_a_decided_filing_is_not_deleted_from_any_door(): void
    {
        $u = $this->remover();
        $id = $this->item->id;
        $doors = [
            'web' => fn () => $this->actingAs($u)->from('/x')->delete(route('m.destroy', ['compliance', $id])),
            'bulk' => fn () => $this->actingAs($u)->from('/x')->post(route('m.bulk', 'compliance'), ['ids' => [$id], 'action' => 'delete']),
            'api' => fn () => $this->withHeaders(['Authorization' => 'Bearer ' . $this->apiToken($u)])->deleteJson('/api/v1/compliance/' . $id)->assertStatus(422),
        ];
        $f = $this->decidedOn();
        foreach (['اتركه بسببه', 'غيّر حالتَه'] as $says) {
            foreach ($doors as $name => $go) {
                $go();
                $this->flushHeaders();
                $this->assertNotNull(ComplianceItem::find($id), $name);
            }
            $this->assertStringContainsString($says, $this->refusal(fn () => $this->item->fresh()->delete())['title'][0]);
            $this->actingAs($this->clerk);
            if ($f->fresh()->state === 'approved') $this->filed($f->fresh());
        }
    }

    public function test_a_draft_or_dropped_filing_does_not_hold_its_record_and_stays_in_the_register(): void
    {
        $f = $this->opened();
        $this->item->fresh()->delete();
        $r = $this->row();
        $this->assertSame([true, false, 'draft'], [$r['gone'], $r['moved'], $r['state']]);
        $this->assertStringContainsString('حُذف السجلُّ', (string) $r['needs']);
        $this->confirmed($this->clerk)->get(route('compliance.board', ['company' => $this->co->id, 'tab' => 'filings']))->assertOk()->assertSee('حُذف سجلُّه')->assertSee('اتركه')->assertDontSee(route('m.show', ['compliance', $this->item->id]));
        $this->get(route('att.dl', $f->paper_id))->assertOk();
        $this->post(route('compliance.filing', $this->item->id), ['do' => 'send', 'filing' => $f->id])->assertNotFound();
        $this->post(route('compliance.filing', $this->item->id), ['do' => 'drop', 'filing' => $f->id, 'why' => 'حُذف سجلُّه'])->assertRedirect();
        $this->assertSame('dropped', $f->fresh()->state);
        // ومن لا يرى الشركةَ لا يرى منه شيئاً
        $this->assertSame([], FilingBook::forReader($this->filer(only: [(string) $this->sister->id]), (string) $this->co->id));
    }

    /** صفٌّ لم يبقَ منه شيء (استعادةٌ أو قاعدةٌ عُدّلت بيد): ما قُدّم يبقى بما حُفظ معه */
    public function test_a_filing_whose_record_is_gone_altogether_is_still_told(): void
    {
        $f = $this->filed();
        DB::table('compliance_items')->where('id', $this->item->id)->delete();
        $r = $this->row();
        $this->assertSame([true, true, 'إقرارٌ تجريبيّ', '2027-04-15', null], [$r['gone'], $r['done'], $r['title'], $r['due'], $r['needs']]);
        $this->actingAs($this->clerk)->get(route('att.dl', $f->paper_id))->assertOk();
        $this->clerk->role->forceFill(['scope' => 'proj'])->save();
        $this->assertSame([], FilingBook::forReader($this->clerk->fresh(), (string) $this->co->id));
        $this->clerk->role->forceFill(['scope' => 'all'])->save();
        $f->forceFill(['state' => 'draft', 'open_key' => 'x'])->save();
        FilingDesk::drop($this->clerk->fresh(), $f, 'لم يبقَ سجلُّه');
        $this->assertSame('dropped', $f->fresh()->state);
    }

    // ── النسخُ والترقية ──

    public function test_the_ownership_of_papers_comes_back_with_a_backup_and_is_not_undone_by_one(): void
    {
        $this->clerk = $this->seer();
        $f = $this->opened(['nothing_private' => '1']);
        $this->assertSame(0, Artisan::call('hub:backup'), Artisan::output());
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $file = storage_path('app/backups/papers-' . uniqid() . '.json'));
        FilingDesk::write($this->clerk, $f->fresh(), $this->said());
        $private = fn () => DB::table('compliance_filing_papers')->where('id', $f->paper_id)->value('private');
        try {
            $this->assertSame(0, Artisan::call('hub:import', ['file' => $file]), Artisan::output());
            $this->assertTrue((bool) $private(), 'نسخةُ أمس فتحت ما أُغلق بعدها');
            DB::table('compliance_filing_papers')->delete();
            $this->assertSame(0, Artisan::call('hub:import', ['file' => $file]), Artisan::output());
            $this->assertNotNull($private());
        } finally {
            @unlink($file);
        }
    }

    public function test_the_app_works_before_the_table_and_what_was_filed_before_it_is_taken_in(): void
    {
        $this->clerk = $this->seer();
        Schema::drop('compliance_filing_papers');
        SchemaCache::flush();
        $f = $this->filed();
        $this->assertTrue($this->row()['done']);
        $this->actingAs($this->clerk)->get(route('m.show', ['compliance', $this->item->id]))->assertOk();
        (require base_path('database/migrations/2027_01_16_000103_say_whose_filing_papers_are.php'))->up();
        SchemaCache::flush();
        $this->assertSame(2, DB::table('compliance_filing_papers')->where('filing_id', $f->id)->where('company_id', $this->co->id)->where('private', true)->count());
        $this->assertNotSame(200, $this->actingAs($this->filer(['v' => 1]))->get(route('att.dl', $f->paper_id))->getStatusCode());
    }
}
