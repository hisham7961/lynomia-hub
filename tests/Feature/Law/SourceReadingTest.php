<?php

namespace Tests\Feature\Law;

use App\Models\LawSourceChange;
use App\Models\LawSourceWatch;
use App\Support\Ai\Sources\SiteReader;
use App\Support\Law\Rules\Verdicts;
use App\Support\Law\Sources\LawText;
use App\Support\Law\Sources\SourceMarks;
use App\Support\Law\Sources\SourceWatch;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** ما قُرئ أهو النصّ؟ كلُّه أم بعضُه؟ وما يقوله إنسانٌ عن صفحةٍ لا يعرفه قارئُها */
class SourceReadingTest extends TestCase
{
    use RuleFixture;

    private const PAGE = 'https://law.example.test/text';

    private const LOGIN = 'https://law.example.test/login';

    private const LINES = ['بند 1: سطرٌ تجريبيٌّ أوّلُ لا يعني شيئاً', 'بند 2: سطرٌ تجريبيٌّ ثانٍ لا يعني شيئاً', 'بند 3: سطرٌ تجريبيٌّ ثالثٌ لا يعني شيئاً'];

    /** @var array<string, \Closure> */
    private array $web = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance('hub.dns', fn () => ['93.184.216.34']);
        Http::fake(fn ($r) => str_ends_with($r->url(), '/robots.txt') ? Http::response('', 404) : (isset($this->web[$r->url()]) ? ($this->web[$r->url()])() : Http::response('', 404)));
        $this->bootRules();
        $this->page(self::LINES);
    }

    /** @param list<string> $lines */
    private function page(array $lines, string $at = self::PAGE): void
    {
        $this->raw('<html><head><title>نصّ</title></head><body>' . implode('', array_map(fn ($l) => "<p>{$l}</p>", $lines)) . '</body></html>', at: $at);
    }

    private function raw(string $html, string $type = 'text/html; charset=utf-8', string $at = self::PAGE): void
    {
        $this->web[$at] = fn () => Http::response($html, 200, ['Content-Type' => $type]);
    }

    private function watched(): void
    {
        SourceWatch::set($this->writer, $this->text, true);
        $this->assertSame('first', SourceWatch::look($this->text->id));
        $this->travel(25)->hours();
    }

    private function watch(): LawSourceWatch
    {
        return LawSourceWatch::where('source_id', $this->text->id)->sole();
    }

    private function waiting(): int
    {
        return \DB::table('alert_instances')->where('dedup_key', 'law:unread:' . $this->text->id)->where('status', '!=', 'resolved')->count();
    }

    public function test_a_redirect_to_another_page_waits_for_a_person_and_the_known_text_stays(): void
    {
        $this->watched();
        $known = $this->watch()->text;
        $this->web[self::PAGE] = fn () => Http::response('', 302, ['Location' => self::LOGIN]);
        $this->page(['تسجيل الدخول إلى البوابة', ...self::LINES], self::LOGIN);   // ولو بقي النصُّ كلُّه فيها
        $this->assertSame('missed', SourceWatch::look($this->text->id));
        $w = $this->watch();
        $this->assertSame([$known, 'moved', self::LOGIN], [$w->text, $w->last, $w->landed]);
        $this->assertStringContainsString('ولا نعرف ما بعد', SourceWatch::say($w));
        $this->assertStringContainsString('ولا نعرف إن تغيّر', SourceWatch::answer('missed', $this->text));
        $this->assertSame([0, 1], [LawSourceChange::count(), $this->waiting()]);
        $page = route('law.rules.pack', $this->pack->id);
        $this->actingAs($this->writer)->get($page)->assertOk()->assertSee('أهذا هو النصّ؟')->assertSee(self::LOGIN)->assertSee('تسجيل الدخول إلى البوابة');

        // قارئٌ لا يكتب القواعدَ لا يقرّر
        $act = ['do' => 'accept', 'source' => $this->text->id, 'seen' => SourceMarks::print($w)];
        $this->actingAs($this->person(self::READ))->get($page)->assertDontSee('نعم، هذا هو النصّ');
        $this->post(route('law.rules.act'), $act)->assertForbidden();
        // وما عُرض غيرُ ما صار: يُرَدّ
        $this->page(['صفحةٌ أخرى الآن', ...self::LINES], self::LOGIN);
        $this->travel(80)->hours();
        SourceWatch::look($this->text->id);
        $this->actingAs($this->writer)->post(route('law.rules.act'), $act)->assertSessionHasErrors('source');
        $this->assertSame($known, $this->watch()->text);

        $this->post(route('law.rules.act'), ['seen' => SourceMarks::print($this->watch())] + $act)->assertSessionHasNoErrors();
        $this->assertStringContainsString('صفحةٌ أخرى الآن', (string) $this->watch()->text);
        $this->assertSame([[1, 'صفحةٌ أخرى الآن']], LawSourceChange::sole()->added);
        $this->assertSame(0, $this->waiting());
        // والمكانُ نفسُه لا يُسأل عنه ثانيةً، وغيرُه يُسأل
        $this->travel(80)->hours();
        $this->assertSame('same', SourceWatch::look($this->text->id));
        $this->web[self::PAGE] = fn () => Http::response('', 302, ['Location' => 'https://law.example.test/error']);
        $this->page(self::LINES, 'https://law.example.test/error');
        $this->travel(80)->hours();
        $this->assertSame('missed', SourceWatch::look($this->text->id));
    }

    public function test_an_error_page_with_a_sound_answer_does_not_replace_the_text(): void
    {
        $this->watched();
        $this->page(['نعتذر، الخدمةُ متوقفةٌ للصيانة وتعود قريباً إن شاء الله', 'اتصل بالدعم الفني للمساعدة في أيّ وقت']);
        $this->assertSame('missed', SourceWatch::look($this->text->id));
        $this->assertSame(['strange', 0], [$this->watch()->last, LawSourceChange::count()]);
        $this->assertStringContainsString('بند 1', (string) $this->watch()->text);
        // وعادت كما كانت: لا شيءَ يُسأل عنه بعدها
        $this->page(self::LINES);
        $this->travel(80)->hours();
        $this->assertSame('same', SourceWatch::look($this->text->id));
        $this->assertSame([null, 0], [$this->watch()->doubt, $this->waiting()]);
    }

    public function test_a_marked_line_is_shown_can_be_taken_back_and_hides_nothing_else(): void
    {
        $day = fn (string $n, string $third = 'بند 3: سطرٌ تجريبيٌّ ثالثٌ لا يعني شيئاً') => $this->page([self::LINES[0], self::LINES[1], $third, "رقم الجلسة: {$n}"]);
        $day('a1');
        $this->watched();
        $day('b2');
        $this->assertSame('changed', SourceWatch::look($this->text->id));
        $c = LawSourceChange::sole();
        $page = route('law.rules.pack', $this->pack->id);
        $this->actingAs($this->writer)->get($page)->assertSee('يتغيّر كلَّ مرّة، لا تنبّه به');
        $act = ['do' => 'skip', 'change' => $c->id, 'at' => 0];
        $this->actingAs($this->person(self::READ))->post(route('law.rules.act'), $act)->assertForbidden();
        $this->actingAs($this->writer)->post(route('law.rules.act'), $act)->assertSessionHasNoErrors();
        $this->get($page)->assertSee('رقم الجلسة: b2')->assertSee($this->writer->name)->assertSee('نبّه بتغيُّره');
        $this->post(route('law.rules.act'), $act)->assertSessionHasErrors('line');

        $this->travel(25)->hours();
        $day('c3');
        $this->assertSame('marked', SourceWatch::look($this->text->id));
        $this->assertStringNotContainsString('كما قُرئ', SourceWatch::answer('marked', $this->text));
        $this->get($page)->assertSee('كان: رقم الجلسة: b2')->assertSee('وصار: رقم الجلسة: c3');
        $this->assertSame(1, LawSourceChange::count());
        // ومادّةٌ تغيّرت معه تُقال وحدَها
        $this->travel(25)->hours();
        $day('d4', 'بند 3: صار غيرَ ما كان');
        $this->assertSame('changed', SourceWatch::look($this->text->id));
        $this->assertSame([[3, 'بند 3: صار غيرَ ما كان']], LawSourceChange::where('id', '!=', $c->id)->sole()->added);
        // وسطرٌ ثانٍ بالشكل نفسِه لا يختبئ وراءه
        $this->travel(25)->hours();
        $this->page([self::LINES[0], self::LINES[1], 'بند 3: صار غيرَ ما كان', 'رقم الجلسة: e5', 'رقم الجلسة: 77']);
        $this->assertSame('changed', SourceWatch::look($this->text->id));

        $this->post(route('law.rules.act'), ['do' => 'unskip', 'source' => $this->text->id, 'mark' => $this->watch()->skips[0]['id']])->assertSessionHasNoErrors();
        $this->assertSame([], $this->watch()->skips);
        $this->travel(25)->hours();
        $this->page([self::LINES[0], self::LINES[1], 'بند 3: صار غيرَ ما كان', 'رقم الجلسة: f6', 'رقم الجلسة: 77']);
        $this->assertSame('changed', SourceWatch::look($this->text->id));
    }

    public function test_a_number_in_a_marked_line_flags_the_rule_of_its_article_and_stops_an_approval_and_no_other_rule(): void
    {
        $at = fn (string $n) => $this->page(['مادة 1: رأسُ المال', 'يحدَّد رأسُ المال هنا', 'تمهيدٌ أوّل', 'تمهيدٌ ثانٍ', 'تمهيدٌ ثالث', "ولا يقلُّ عن {$n} دينار", 'مادة 2: الدفاتر', 'تُحفظ الدفاتر', 'سطرٌ أول', 'سطرٌ ثانٍ', 'سطرٌ ثالث', 'مادة 12: العقوبات']);
        $at('5000');
        $this->watched();
        $at('6000');
        SourceWatch::look($this->text->id);
        $c = LawSourceChange::sole();
        SourceWatch::done($this->writer, $c, 'قرأته ونظرت فيه');
        $this->travel(1)->minutes();
        $this->coverage();
        $cite = fn (string $article) => ['cites' => [['source' => $this->text->id, 'article' => $article, 'quote' => null]]];
        [$mine, $far, $lost] = [$this->passed($this->ready($cite('مادة 1'))), $this->passed($this->ready($cite('مادة 12'))), $this->passed($this->ready($cite('مادة 77')))];
        // قبل أن يضغط وبعده: تستند إليه قواعد
        $this->travel(1)->minutes();
        $this->actingAs($this->writer)->get(route('law.rules.pack', $this->pack->id))->assertSee('إن كان السطرُ من مادّةٍ فلا تعلّمه');
        $this->post(route('law.rules.act'), ['do' => 'skip', 'change' => $c->id, 'at' => 0])->assertSessionHas('ok', fn ($said) => str_contains($said, 'إن كان السطرُ من مادّةٍ فلا تعلّمه'));
        $signed = $this->ready($cite('مادة 1'));
        $this->unasked(fn () => \App\Support\Law\Rules\RuleDesk::sign($this->adviser, $signed->fresh(), \App\Support\Law\Rules\RuleDesk::seen($signed->fresh())));

        $this->travel(25)->hours();
        $at('50000');
        $this->assertSame('marked', SourceWatch::look($this->text->id));
        // ومادّةٌ لا نجدها في الصفحة لا نعرف أبعيدةٌ هي
        $this->assertSame([true, false, true], array_map(fn ($v) => $v->fresh()->review_at !== null, [$mine, $far, $lost]));
        $this->assertStringContainsString('50000', (string) $mine->fresh()->review_why);
        $this->assertStringContainsString('بعد توقيعها', (string) \App\Support\Law\Rules\RuleDesk::unapprovable($this->second, $signed->fresh()));
        $this->assertSame(1, LawSourceChange::count());
        // وحذفُها يُقال دائماً
        $this->travel(25)->hours();
        $this->page(['مادة 1: رأسُ المال', 'يحدَّد رأسُ المال هنا', 'تمهيدٌ أوّل', 'تمهيدٌ ثانٍ', 'تمهيدٌ ثالث', 'مادة 2: الدفاتر', 'تُحفظ الدفاتر', 'سطرٌ أول', 'سطرٌ ثانٍ', 'سطرٌ ثالث', 'مادة 12: العقوبات']);
        $this->assertSame('changed', SourceWatch::look($this->text->id));
    }

    /** @return iterable<string, array{0: list<string>, 1: string, 2: bool}> الأسطرُ قبل السطر المُعلَّم، والمُستنَدُ إليه، وأتوسم */
    public static function places(): iterable
    {
        $gap = ['كلامٌ أول', 'كلامٌ ثانٍ', 'كلامٌ ثالث'];
        yield 'في مادّةٍ أخرى بلا لبس' => [['مادة 1: أ', ...$gap, 'مادة 2: ب'], 'مادة 1', false];
        yield 'وبالتشكيل والأقواس' => [['المادّة (١) ـ أ', ...$gap, 'المادة ( 2 )'], 'المادة 1', false];
        yield 'في مادّتها بعد فصلٍ وبند' => [['مادة 1: أ', ...$gap, 'الفصل الثاني', 'بند 2: ب', 'فقرة 3'], 'مادة 1', true];
        yield 'ذكرُ مادّةٍ في أوّل السطر ليس عنواناً' => [['مادة 1: أ', ...$gap, 'المادة 2 من القانون السابق تُلغى'], 'مادة 1', true];
        yield 'آخرُ جملةٍ في سطرٍ وحدَه' => [['مادة 1: أ', ...$gap, 'المادة 2.'], 'مادة 1', true];
        yield 'رقمٌ بالكلام' => [['مادة 1: أ', ...$gap, 'المادة الثانية', ...$gap], 'مادة 2', true];
        yield 'مكرر' => [['مادة 1: أ', ...$gap, 'مادة 1 مكرر: ب'], 'مادة 1', true];
        yield 'المُستنَدُ إليه فقرة' => [['مادة 1: أ', ...$gap, 'مادة 2: ب'], 'مادة 1 فقرة 2', true];
        yield 'فهرسٌ يكرّر العناوين' => [['مادة 1: أ', 'مادة 2: ب', ...$gap, 'مادة 1: أ', ...$gap, 'مادة 2: ب'], 'مادة 1', true];
        yield 'لا عنوانَ في الصفحة' => [[...$gap, ...$gap], 'مادة 1', true];
        yield 'لا نجدها' => [['مادة 2: ب', ...$gap], 'مادة 1', true];
    }

    /** @param list<string> $before */
    #[\PHPUnit\Framework\Attributes\DataProvider('places')]
    public function test_any_doubt_about_the_article_flags_the_rule(array $before, string $article, bool $flags): void
    {
        $at = fn (string $n) => $this->page([...$before, "ولا يقلُّ عن {$n} دينار", 'سطرٌ بعده']);
        $at('5000');
        $this->watched();
        $at('6000');
        SourceWatch::look($this->text->id);
        SourceMarks::skip($this->writer, $c = LawSourceChange::sole(), 0);
        SourceWatch::done($this->writer, $c, 'قرأته ونظرت فيه');
        $this->travel(1)->minutes();
        $this->coverage();
        $v = $this->passed($this->ready(['cites' => [['source' => $this->text->id, 'article' => $article, 'quote' => null]]]));
        $this->travel(25)->hours();
        $at('50000');
        $this->assertSame('marked', SourceWatch::look($this->text->id));
        $this->assertSame($flags, $v->fresh()->review_at !== null);
        $this->assertSame($flags ? [(string) $v->id] : [], array_values(array_intersect((array) \App\Models\LawSourceMove::sole()->rules, [(string) $v->id])));
    }

    public function test_who_approves_confirms_the_marked_lines_it_was_shown_and_nothing_else(): void
    {
        $day = fn (string $n, string $third = 'بند 3: سطرٌ تجريبيٌّ ثالثٌ لا يعني شيئاً') => $this->page([self::LINES[0], self::LINES[1], $third, "رقم الجلسة: {$n}"]);
        $day('a1');
        $this->watched();
        $day('b2');
        SourceWatch::look($this->text->id);
        SourceMarks::skip($this->writer, $c = LawSourceChange::sole(), 0);
        SourceWatch::done($this->writer, $c, 'قرأته ونظرت فيه');
        $this->travel(1)->minutes();
        $this->coverage();
        $v = $this->ready();
        $desk = \App\Support\Law\Rules\RuleDesk::class;
        $this->unasked(fn () => $desk::sign($this->adviser, $v->fresh(), $desk::seen($v->fresh())));
        $this->travel(25)->hours();
        $day('c3');
        SourceWatch::look($this->text->id);

        $page = route('law.rules.version', $v->id);
        $this->actingAs($this->second)->get($page)->assertSee('كان: رقم الجلسة: b2', false)->assertSee('وصار: رقم الجلسة: c3', false)->assertSee('قرأتُها، ولا تمسّ هذه القاعدة');
        $old = SourceMarks::confirms(SourceMarks::since($v->fresh())['marked']);
        $approve = fn (string $confirmed) => $this->unasked(fn () => $desk::approve($this->second, $v->fresh(), $desk::seen($v->fresh()), $confirmed));
        $this->assertThrows(fn () => $approve(''), ValidationException::class);
        // تبدّل مرّةً أخرى بعد أن قرأه: ما أكّده غيرُ ما صار
        $this->travel(25)->hours();
        $day('d4');
        SourceWatch::look($this->text->id);
        $this->assertThrows(fn () => $approve($old), ValidationException::class);
        $new = SourceMarks::confirms(SourceMarks::since($v->fresh())['marked']);
        // والعلامةُ إن رُفعت لزمه توقيعٌ جديد، ولو أُكّد
        $skips = $this->watch()->skips;
        SourceMarks::unskip($this->writer, $this->text->fresh(), $skips[0]['id']);
        $this->assertThrows(fn () => $approve($new), ValidationException::class);
        $this->assertSame(2, \App\Models\LawSourceMove::count(), 'رفعُ العلامة لا يمحو ما قيل');
        $this->actingAs($this->writer)->get(route('law.rules.pack', $this->pack->id))->assertSee('وصار: رقم الجلسة: d4', false);
        $this->watch()->update(['skips' => $skips]);
        $this->assertSame('active', $approve($new)->state);
    }

    public function test_another_line_that_changed_with_the_marked_one_needs_a_new_signature(): void
    {
        $this->page([...self::LINES, 'رقم الجلسة: a1']);
        $this->watched();
        $this->page([...self::LINES, 'رقم الجلسة: b2']);
        SourceWatch::look($this->text->id);
        SourceMarks::skip($this->writer, $c = LawSourceChange::sole(), 0);
        SourceWatch::done($this->writer, $c, 'قرأته ونظرت فيه');
        $this->travel(1)->minutes();
        $this->coverage();
        $v = $this->ready();
        $desk = \App\Support\Law\Rules\RuleDesk::class;
        $this->unasked(fn () => $desk::sign($this->adviser, $v->fresh(), $desk::seen($v->fresh())));
        // ولو لم يُكتب التغيُّرُ في سجلّه: النصُّ كلُّه يُقابَل
        $this->watch()->update(['text' => str_replace('بند 2', 'بند 22', (string) $this->watch()->text)]);
        $this->assertStringContainsString('غيرُ ما كان ساعةَ توقيعها', (string) $desk::unapprovable($this->second, $v->fresh(), SourceMarks::confirms([])));
        $this->unasked(fn () => $desk::giveBack($this->second, $v->fresh(), 'تغيّر النصّ'));
        $this->unasked(fn () => $desk::sign($this->adviser, $v->fresh(), $desk::seen($v->fresh())));
        $this->assertNull($desk::unapprovable($this->second, $v->fresh()));
        $this->assertSame(2, \App\Models\LawSourceText::count());
    }

    public function test_a_line_that_shares_its_shape_with_an_article_is_not_marked(): void
    {
        $this->watched();
        $this->page([...self::LINES, 'المدة 30 يوماً', 'المدة 60 يوماً']);
        SourceWatch::look($this->text->id);
        $this->assertThrows(fn () => SourceMarks::skip($this->writer, LawSourceChange::sole(), 0), ValidationException::class);
        $this->assertNull(LawText::shape('سطرٌ لا رقمَ فيه'));
    }

    public function test_the_same_law_in_another_encoding_is_the_same_law(): void
    {
        $lines = ['المادة 1: يلتزم صاحب العمل بالتسجيل', 'المادة 2: تحسب المدة من يوم العلم', 'المادة 3: يعمل به من تاريخ نشره'];
        $html = '<html><head>%s<title>نص</title></head><body>' . implode('', array_map(fn ($l) => "<p>{$l}</p>", $lines)) . '</body></html>';
        $this->raw(sprintf($html, ''));
        $this->watched();
        $old = fn (string $s) => (string) iconv('UTF-8', 'WINDOWS-1256', $s);
        // الترميزُ في الترويسة، ثم في الصفحة وحدَها
        foreach ([[$old(sprintf($html, '')), 'text/html; charset=windows-1256'], [$old(sprintf($html, '<meta charset="windows-1256">')), 'text/html']] as [$body, $type]) {
            $this->raw($body, $type);
            $this->assertSame('same', SourceWatch::look($this->text->id), $type);
            $this->travel(25)->hours();
        }
        $this->assertStringContainsString('يلتزم صاحب العمل', (string) $this->watch()->text);
    }

    public function test_a_page_past_the_limits_is_said_to_be_unread_and_never_unchanged(): void
    {
        $this->watched();
        $big = [...self::LINES, ...array_map(fn ($i) => "فقرة {$i} " . str_repeat('كلامٌ طويل ', 40), range(1, 3000))];
        $many = [...self::LINES, ...array_map(fn ($i) => "سطر {$i}", range(1, 4100))];
        $this->assertGreaterThan(SiteReader::MAX_BYTES, strlen(implode('', $big)));
        foreach ([$big, $many] as $lines) {
            $this->page($lines);
            $this->assertSame('missed', SourceWatch::look($this->text->id));
            $this->assertSame('too_big', $this->watch()->last);
            $this->assertStringContainsString('أكبرُ من الحدّ', SourceWatch::say($this->watch()));
            $this->travel(80)->hours();
        }
        // وانقطع الوقتُ قبل أن تتمّ
        $this->web[self::PAGE] = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
        $this->assertSame('missed', SourceWatch::look($this->text->id));
        $this->assertSame('failed', $this->watch()->last);
        $this->assertStringContainsString('بند 3', (string) $this->watch()->text);
        $this->assertSame(0, LawSourceChange::count());
    }

    public function test_the_phone_answers_as_the_page_does_for_yes_no_unclear_and_hidden(): void
    {
        $this->coverage();
        $e = $this->entity();
        $this->linked($e, $this->co);
        $this->fact($e, 'employee_count', ['count' => '9']);
        foreach (['أ' => '100', 'ب' => '200'] as $class => $n) $this->fact($e, 'share_capital', ['amount' => $n, 'currency' => 'KWD', 'share_class' => $class]);
        $this->fact($e, 'beneficial_owner', ['name' => 'مستفيدٌ تجريبيّ', 'nationality' => 'KW']);
        $test = fn (array $t) => ['expression' => ['test' => $t]];
        $rules = [
            'yes' => $this->ready(),
            'no' => $this->ready($test(['input' => 'employees', 'of' => 'one', 'op' => '>=', 'values' => ['50']]), yes: '50', no: '49'),
            'unknown' => $this->ready($test(['input' => 'capital.issued', 'of' => 'one', 'op' => '>=', 'values' => ['50'], 'unit' => 'KWD']), yes: '50', no: '49'),
            'hidden' => $this->ready($test(['input' => 'beneficial.country', 'of' => 'any', 'op' => '=', 'values' => ['KW']]), yes: 'KW', no: 'SA'),
        ];
        foreach ($rules as $v) $this->passed($v);
        // ومن لا يرى الأسرارَ يُحجب عنه الحكمُ الذي يُبنى عليها، ومن يراها يقرؤه
        foreach ([[self::READ, ['unknown' => 'hidden']], [self::WRITE, ['hidden' => 'yes']]] as [$role, $but]) {
            $u = $this->person($role);
            $x = collect($this->phone($u)->getJson("/api/mobile/v1/ops/law/entities/{$e->id}/rules")->assertOk()->json('data.verdicts'))->pluck('answer', 'version_id');
            $page = collect(Verdicts::of($u, $e, today()->toDateString())['verdicts'])->mapWithKeys(fn ($v) => [(string) $v['version']->id => $v['answer']]);
            foreach ($rules as $want => $v) $this->assertSame([$but[$want] ?? $want, $but[$want] ?? $want], [$x[(string) $v->id], $page[(string) $v->id]], $want);
        }
    }

    public function test_a_restore_keeps_what_a_person_said_about_the_page(): void
    {
        $this->page([...self::LINES, 'رقم الجلسة: a1']);
        $this->watched();
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        $this->page([...self::LINES, 'رقم الجلسة: b2']);
        SourceWatch::look($this->text->id);
        SourceMarks::skip($this->writer, LawSourceChange::sole(), 0);
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $files[0]]));
        @unlink($files[0]);
        $this->assertCount(1, (array) $this->watch()->skips);
        $this->assertStringContainsString('b2', (string) $this->watch()->text);
        $this->assertSame(1, LawSourceChange::count());
    }
}
