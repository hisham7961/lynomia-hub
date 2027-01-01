<?php

namespace Tests\Feature\Review34;

use App\Models\LawRuleVersion;
use App\Models\LawSourceChange;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\Rules\Held;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Rules\RuleGrammar;
use App\Support\Law\Rules\Verdicts;
use App\Support\Law\Sources\LawText;
use App\Support\Law\Sources\SourceWatch;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Law\RuleFixture;
use Tests\TestCase;

/** مراجعة الدفعة ٣٢: «لا نعرف» لا تصير جواباً */
class RulesReviewTest extends TestCase
{
    use RuleFixture;

    private const PAGE = 'https://law.example.test/text';

    private const LINES = ['بند 1: سطرٌ تجريبيٌّ أوّلُ لا يعني شيئاً', 'بند 2: سطرٌ تجريبيٌّ ثانٍ لا يعني شيئاً'];

    /** @var array<string, \Closure> */
    private array $web = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance('hub.dns', fn () => ['93.184.216.34']);
        Http::fake(fn (Request $r) => str_ends_with($r->url(), '/robots.txt') ? Http::response('', 404) : (isset($this->web[$r->url()]) ? ($this->web[$r->url()])() : Http::response('x', 404)));
        $this->bootRules();
    }

    /** @param list<string> $lines */
    private function page(array $lines, string $at = self::PAGE, string $title = 'نصّ'): void
    {
        $html = "<html><head><title>{$title}</title></head><body>" . implode('', array_map(fn ($l) => "<p>{$l}</p>", $lines)) . '</body></html>';
        $this->web[$at] = fn () => Http::response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    private function watched(): void
    {
        SourceWatch::set($this->writer, $this->text, true);
        $this->assertSame('first', SourceWatch::look($this->text->id));
        $this->travel(25)->hours();
    }

    // ── ب ──

    public function test_capital_written_in_two_classes_is_not_said_to_be_unwritten(): void
    {
        $this->coverage();
        $test = ['test' => ['input' => 'capital.issued', 'op' => 'missing', 'values' => []]];
        $v = $this->written(RuleDesk::start($this->writer, $this->pack, 'duty'), ['expression' => $test]);
        RuleDesk::addCase($this->writer, $v, 'تنطبق', [], 'yes');
        RuleDesk::addCase($this->writer, $v, 'لا تنطبق', ['capital.issued' => '5'], 'no');
        $this->passed($v->fresh());
        $e = $this->entity();
        $this->linked($e, $this->co);
        foreach (['أ' => '100', 'ب' => '200'] as $class => $n) {
            FactBook::record($this->writer, $e, 'share_capital', ['amount' => $n, 'currency' => 'KWD', 'share_class' => $class], ['from' => '2027-01-01', 'note' => 'عقدُ التأسيس']);
        }
        $x = Verdicts::of($this->owner, $e, '2027-03-10')['verdicts'][0];
        $this->assertNotSame('yes', $x['answer'], 'مكتوبٌ مرّتين، والقاعدةُ تقول «ليس مكتوباً عندنا»: ' . $x['reasons'][0]['held']);
    }

    public function test_a_list_whose_values_are_all_unwritten_is_not_said_to_be_written(): void
    {
        $in = ['x' => ['label' => 'س', 'type' => 'country', 'many' => true]];
        $known = RuleGrammar::judge(['test' => ['input' => 'x', 'op' => 'known', 'values' => []]], $in, ['x' => Held::set([null], true)]);
        $this->assertNotSame('yes', $known);
    }

    public function test_a_restore_does_not_bring_back_days_a_later_version_ended(): void
    {
        $this->coverage();
        $one = $this->passed($this->ready());
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $file = storage_path('app/backups/r34-' . Str::random(8) . '.json'));

        $two = $this->written(RuleDesk::next($this->writer, $one->rule), ['from' => '2027-02-01', 'expression' => $one->expression]);
        $this->passed($two);
        RuleDesk::withdraw($this->second, $two->fresh(), 'نُقض مصدرُها');
        $this->assertSame('2027-01-31', $one->fresh()->until());
        $live = fn () => Verdicts::inForce('KW', '2027-03-10')->filter(fn (LawRuleVersion $v) => $v->rule_id === $one->rule_id)->count();
        $this->assertSame(0, $live());
        $code = Artisan::call('hub:import', ['file' => $file]);
        @unlink($file);
        $this->assertSame(0, $code);
        $this->assertSame(0, $live(), 'النسخةُ الأولى انتهت في 31 يناير، وأعادتها الاستعادةُ حكماً ساريا في مارس');
    }

    public function test_who_wrote_the_source_that_is_signed_does_not_approve_it(): void
    {
        $author = $this->person(['lawRules' => 1] + self::WRITE);
        RuleDesk::source($author, $this->pack, ['kind' => 'law', 'title' => 'نصٌّ كتبه المعتمِد', 'url' => self::PAGE], $this->text->id);
        $this->qualified();
        $v = $this->ready();
        $this->unasked(fn () => RuleDesk::sign($this->adviser, $v->fresh(), RuleDesk::seen($v->fresh())));
        $this->assertNotNull(RuleDesk::unapprovable($author, $v->fresh()), 'كتب المصدرَ الذي يدخل في البصمة ثم اعتمد وحدَه');
    }

    // ── ج ──

    public function test_a_change_deep_in_a_long_law_is_seen_or_said_to_be_unread(): void
    {
        $long = array_map(fn ($i) => "بند {$i}: " . str_repeat('كلامٌ تجريبيٌّ طويل ', 8), range(1, 2500));
        $this->page($long);
        SourceWatch::set($this->writer, $this->text, true);
        $first = SourceWatch::look($this->text->id);
        if ($first === 'missed') {
            $this->addToAssertionCount(1);

            return;
        }
        $this->travel(25)->hours();
        $long[2400] = 'بند 2401: صار غيرَ ما كان';
        $this->page($long);
        $this->assertNotSame('same', $said = SourceWatch::look($this->text->id), SourceWatch::answer('same', $this->text));
    }

    public function test_a_login_page_reached_by_redirect_is_not_the_text(): void
    {
        $this->web[self::PAGE] = fn () => Http::response('', 302, ['Location' => 'https://law.example.test/login']);
        $this->page(['تسجيل الدخول إلى البوابة الإلكترونية', 'اكتب اسمَ المستخدم وكلمةَ المرور ثم اضغط دخول'], 'https://law.example.test/login', 'تسجيل الدخول');
        SourceWatch::set($this->writer, $this->text, true);
        $this->assertNotSame('first', SourceWatch::look($this->text->id), 'حُفظت صفحةُ الدخول نصّاً رسمياً');
    }

    public function test_a_legal_line_that_begins_like_a_page_counter_is_compared(): void
    {
        $said = [];
        foreach (['Visitors to a free zone must register within %d days' => 1, 'عدد الزيادات المسموحة في رأس المال خلال السنة: %d' => 1, 'Last modified by Decree No. %d of 2027' => 1] as $line => $_) {
            $said[$line] = LawText::diff(LawText::clean(sprintf($line, 10)), LawText::clean(sprintf($line, 30)))['added_count'];
        }
        $this->assertSame([1, 1, 1], array_values($said), json_encode($said, JSON_UNESCAPED_UNICODE));
    }

    public function test_a_page_with_a_clock_or_a_token_does_not_raise_a_change_every_day(): void
    {
        $day = fn (string $clock, string $token) => $this->page([...self::LINES, $clock, $token]);
        $day('الأربعاء 10 مارس 2027 - 10:15 ص', 'رقم الجلسة: a81f');
        $this->watched();
        // أوّلُ مرّةٍ تُعرض على إنسان: لا نُسقط سطراً بكلماته. يقول عن السطرين إنهما يتغيّران كلَّ مرّة، ثم لا يُنبَّه بهما
        $day('الأربعاء 10 مارس 2027 - 22:05 م', 'رقم الجلسة: 5b3c');
        $this->assertSame('changed', SourceWatch::look($this->text->id));
        $first = LawSourceChange::query()->oldest('id')->firstOrFail();
        foreach (array_keys((array) $first->added) as $at) \App\Support\Law\Sources\SourceMarks::skip($this->writer, $first, $at);
        $this->travel(25)->hours();
        foreach ([['الخميس 11 مارس 2027 - 11:20 ص', 'رقم الجلسة: 77c0'], ['الجمعة 12 مارس 2027 - 12:41 م', 'رقم الجلسة: 9d2e']] as [$c, $t]) {
            $day($c, $t);
            SourceWatch::look($this->text->id);
            $this->travel(25)->hours();
        }
        $this->assertSame(1, LawSourceChange::count());
    }

    public function test_script_in_the_official_page_is_shown_as_text(): void
    {
        $this->page(self::LINES);
        $this->watched();
        $this->page([...self::LINES, '&lt;img src=x onerror=alert(1)&gt; بندٌ جديد &lt;script&gt;alert(2)&lt;/script&gt;']);
        $this->assertSame('changed', SourceWatch::look($this->text->id));
        $html = (string) $this->actingAs($this->writer)->get(route('law.rules.pack', $this->pack->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('<script>alert(2)', $html);
        $this->assertStringContainsString('&lt;img src=x', $html);
    }

    public function test_an_internal_address_reached_by_redirect_or_changed_dns_is_not_asked(): void
    {
        $asked = [];
        $this->web[self::PAGE] = function () {
            $this->app->instance('hub.dns', fn () => ['169.254.169.254']);

            return Http::response('', 302, ['Location' => 'https://law.example.test/meta']);
        };
        $this->web['https://law.example.test/meta'] = function () use (&$asked) {
            $asked[] = 1;

            return Http::response('<p>' . str_repeat('سرّ ', 50) . '</p>', 200, ['Content-Type' => 'text/html']);
        };
        SourceWatch::set($this->writer, $this->text, true);
        $this->assertSame('missed', SourceWatch::look($this->text->id));
        $this->assertSame([], $asked);
    }
}
