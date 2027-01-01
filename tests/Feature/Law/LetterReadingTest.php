<?php

namespace Tests\Feature\Law;

use App\Models\Attachment;
use App\Models\Document;
use App\Models\LegalLetter;
use App\Models\User;
use App\Support\Documents\Privilege;
use App\Support\Law\LetterReading;
use App\Support\Platform\CompanyFeatures;
use Tests\TestCase;

/**
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Legal/CorrespondenceReadingTest.php
 *
 * ما يُقترح من ملفّ الكتاب: كلُّ قيمةٍ بسطرها، ولا يُحفظ شيءٌ حتى يحفظه إنسان
 */
class LetterReadingTest extends TestCase
{
    use LawFixture;

    private const TEXT = "دولة الكويت\nبلديّة الكويت\nرقم الكتاب: ب/2027/118\nالتاريخ: ١ مارس ٢٠٢٧\nالسادة / شركة الأفق\nنفيدكم بوجود مخالفة رقم 99 على الرخصة بتاريخ 2027/02/10.\nيرجى الرد على هذا الكتاب في موعد أقصاه 2027/03/25.\nمدير الإدارة";

    private LegalLetter $l;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        CompanyFeatures::set($this->owner, LetterReading::FEATURE, (string) $this->co->id, true, 'تجربة');
        // ما كتبه مدخلُه ناقص: الجهةُ مجهولةٌ في ملفٍّ قديم
        $this->l = LegalLetter::create(['title' => 'كتابٌ وصل', 'company_id' => $this->co->id, 'direction' => 'واردة', 'authority' => 'البلدية', 'handed_on' => '2027-03-03', 'proof' => 'سلّمه مندوب']);
    }

    /** @param array<string, int> $ops @param list<string>|null $only @param array<string, mixed> $role */
    private function reader(array $ops = ['v' => 1, 'e' => 1], ?array $only = null, array $role = []): User
    {
        return $this->person(self::READ, $only, $role + ['matrix' => ['letters' => $ops, 'files' => ['v' => 1]]]);
    }

    private function form(User $u, Attachment $a): string
    {
        return (string) $this->actingAs($u)->get(route('m.edit', ['letters', $this->l->id]) . '?paper=' . $a->id)->assertOk()->getContent();
    }

    /** @return array<string, list<string|null>> */
    private function values(string $text, bool $ours = false): array
    {
        return array_map(fn (array $x) => array_column($x, 'value'), LetterReading::read($text, $ours));
    }

    public function test_each_value_comes_with_its_line_and_nothing_is_saved_until_a_person_saves(): void
    {
        $a = $this->paper('letters', (string) $this->l->id, 'كتاب.txt', self::TEXT);
        $u = $this->reader();
        $this->actingAs($u)->get(route('m.show', ['letters', $this->l->id]))->assertOk()->assertSee('اقرأ الكتاب واقترح منه')->assertSee('?paper=' . $a->id, false);
        $html = $this->form($u, $a);
        foreach (['value="2027-03-01"', 'value="2027-03-25"', 'value="ب/2027/118"', 'التاريخ: ١ مارس ٢٠٢٧', 'يرجى الرد على هذا الكتاب في موعد أقصاه 2027/03/25.', 'لم يُحفظ شيءٌ بعد', 'في السجلِّ «البلدية»، وفي الكتاب «بلديّة الكويت»'] as $x) $this->assertStringContainsString($x, $html);
        $this->assertStringNotContainsString('value="بلديّة الكويت"', $html);
        $this->assertNull($this->l->fresh()->letter_on);
        $this->assertNull($this->l->fresh()->ref_no);

        $x = $this->phone($u)->getJson("/api/mobile/v1/ops/law/letters/{$this->l->id}")->assertOk();
        $this->assertSame([(string) $a->id], array_column($x->json('data.papers'), 'id'));
        $this->assertNull($x->json('data.read'));
        $x = $this->getJson("/api/mobile/v1/ops/law/letters/{$this->l->id}?paper={$a->id}")->assertOk();
        $this->assertSame('2027-03-25', $x->json('data.read.fill.replyBy'));
        $this->assertNull($x->json('data.read.fill.authority'));
    }

    /** مهلةٌ بالأيام لا يُحسب يومُها، وما كُتب على وجهين لا يُختار منه، والهجريُّ لا يُقرأ ميلادياً */
    public function test_what_is_not_plainly_written_is_shown_and_not_filled(): void
    {
        $a = $this->paper('letters', (string) $this->l->id, 'كتاب.txt', "وزارة التجارة والصناعة\nالتاريخ: 05/03/2027\nيجب الرد خلال خمسة عشر يوماً من تاريخ الاستلام.");
        $r = LetterReading::of($this->reader(), $this->l, (string) $a->id);
        $by = collect($r['items'])->keyBy('key');
        $this->assertSame([], $r['fill']);
        $this->assertStringContainsString('يُقرأ تاريخين', (string) $by['letterOn']['why']);
        $this->assertStringContainsString('مهلةً لا يوماً', (string) $by['replyBy']['why']);
        $this->assertSame(['يجب الرد خلال خمسة عشر يوماً من تاريخ الاستلام.'], $by['replyBy']['quotes']);
        $this->assertSame(['رقم الكتاب'], $r['none']);

        $this->assertSame(['2027-03-01'], $this->values('التاريخ: 1448/9/22 الموافق 2027/3/1')['letterOn']);
        $this->assertSame([], $this->values('التاريخ: 1448/9/22 هـ')['letterOn']);
        $two = $this->paper('letters', (string) $this->l->id, 'اثنان.txt', "التاريخ: 2027/3/1\nتاريخ الكتاب: 2027/3/2");
        $r = LetterReading::of($this->reader(), $this->l, (string) $two->id);
        $this->assertSame([], $r['fill']);
        $this->assertCount(2, collect($r['items'])->firstWhere('key', 'letterOn')['quotes']);
    }

    public function test_mail_text_and_our_own_letter(): void
    {
        $mail = $this->values("From: Ministry of Commerce <info@moc.example>\nTo: Ufuq Co\nDate: Mon, 1 Mar 2027 10:12:00 +0300\nSubject: Licence\nOur Ref: MOC/55-27\nPlease reply no later than 20 March 2027.");
        $this->assertSame([['Ministry of Commerce'], ['MOC/55-27'], ['2027-03-01'], ['2027-03-20']], [$mail['authority'], $mail['refNo'], $mail['letterOn'], $mail['replyBy']]);
        // كتابُنا: الجهةُ من كُتب إليها، لا من في رأسه
        $this->assertSame(['وزارة التجارة'], $this->values("إدارة الشؤون القانونية\nالسادة / وزارة التجارة\nالتاريخ: 2027/3/5", true)['authority']);
        // رقمٌ في متن الكتاب ليس رقمَه، ويومٌ فيه ليس تاريخَه
        $body = $this->values("تحية طيبة\nصدرت المخالفة رقم 99 بتاريخ 2027/02/10");
        $this->assertSame([[], [], [], []], array_values($body));
        $this->assertSame(['2027-03-01'], $this->values("التاريخ:\n2027/3/1")['letterOn']);
    }

    public function test_who_may_not_read_it_gets_nothing_of_it(): void
    {
        $a = $this->paper('letters', (string) $this->l->id, 'كتاب.txt', self::TEXT);
        $this->assertNotSame([], LetterReading::papers($this->reader(), $this->l));
        $this->assertSame([], LetterReading::papers($this->reader(['v' => 1]), $this->l), 'من لا يعدّلها');
        $this->assertNull(LetterReading::of($this->reader(['v' => 1]), $this->l, (string) $a->id));
        // حقلٌ حُجب أو لا يُكتب: لا يُقال ما في الكتاب عنه
        $html = $this->form($this->reader(role: ['field_rules' => ['letters' => ['replyBy' => 'hide', 'refNo' => 'ro']]]), $a);
        foreach (['2027-03-25', '2027/03/25', 'ب/2027/118'] as $x) $this->assertStringNotContainsString($x, $html);
        $this->assertStringContainsString('value="2027-03-01"', $html);
        // شركةٌ أخرى
        $this->actingAs($far = $this->reader(only: [$this->sister->id]))->get(route('m.edit', ['letters', $this->l->id]) . '?paper=' . $a->id)->assertNotFound();
        $this->phone($far)->getJson("/api/mobile/v1/ops/law/letters/{$this->l->id}?paper={$a->id}")->assertNotFound();
        // ملفٌّ على سجلٍّ آخر لا يُقرأ من هنا
        $other = $this->paper('companies', (string) $this->co->id, 'آخر.txt', self::TEXT);
        $this->assertNull(LetterReading::of($this->owner, $this->l, (string) $other->id));
        CompanyFeatures::set($this->owner, LetterReading::FEATURE, (string) $this->co->id, false, 'تجربة');
        $this->assertSame([], LetterReading::papers($this->reader(), $this->l));
        $this->assertStringNotContainsString('value="2027-03-01"', $this->form($this->reader(), $a));
    }

    /** ورقتُها في الملفات تُقرأ لمن يراها، وما صار سرياً مهنياً لا يُقرأ */
    public function test_its_paper_in_the_files_and_a_privileged_one(): void
    {
        $d = Document::create(['name' => 'كتابُ البلدية', 'company_id' => $this->co->id]);
        $a = $this->paper('files', (string) $d->id, 'كتاب.txt', self::TEXT);
        $this->l->update(['document_id' => $d->id]);
        $this->assertSame([(string) $a->id], array_map(fn (Attachment $x) => (string) $x->id, LetterReading::papers($this->reader(), $this->l)));
        $this->assertSame([], LetterReading::papers($this->person(self::READ, null, ['matrix' => ['letters' => ['v' => 1, 'e' => 1]]]), $this->l), 'من لا يرى الملفات');
        $this->assertSame([], LetterReading::papers($this->reader(role: ['field_rules' => ['letters' => ['documentId' => 'hide']]]), $this->l));
        // وورقةٌ على المراسلة وُسمت سرّيّةً مهنياً: لا يقرؤها أحدٌ من هنا ولو حمل إذنَها
        $held = $this->paper('letters', (string) $this->l->id, 'مشورة.txt', self::TEXT);
        $this->assertCount(2, LetterReading::papers($this->owner, $this->l->fresh()));
        $this->actingAs($this->owner);
        Privilege::mark($this->owner, $held, 'مشورةُ المكتب في نزاع التوريد');
        $this->assertSame([(string) $a->id], array_map(fn (Attachment $x) => (string) $x->id, LetterReading::papers($this->owner, $this->l->fresh())));
        $this->assertNull(LetterReading::of($this->owner, $this->l, (string) $held->id));
    }

    public function test_an_unreadable_file_says_so(): void
    {
        $a = $this->paper('letters', (string) $this->l->id, 'صورة.pdf', "%PDF-1.4\n%%EOF");
        $r = LetterReading::of($this->reader(), $this->l, (string) $a->id);
        $this->assertSame([], $r['fill']);
        $this->assertNotNull($r['why']);
    }
}
