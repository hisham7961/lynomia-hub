<?php

namespace Tests\Feature\Review34;

use App\Models\LawSourceChange;
use App\Models\LawSourceWatch;
use App\Support\Law\Sources\SourceMarks;
use App\Support\Law\Sources\SourceWatch;
use App\Support\Platform\CompanyFeatures;
use App\Support\Law\Rules\RuleScope;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Law\RuleFixture;
use Tests\TestCase;

/** النظرةُ الثانية: ما عُلّم من الأسطر لا يُخفي مادّة، والترميزُ والحدود، والجوال */
class SecondLookSourceTest extends TestCase
{
    use RuleFixture;

    private const PAGE = 'https://law.example.test/text';

    private const LINES = ['بند 1: سطرٌ تجريبيٌّ أوّلُ لا يعني شيئاً', 'بند 2: سطرٌ تجريبيٌّ ثانٍ لا يعني شيئاً'];

    private \Closure $web;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance('hub.dns', fn () => ['93.184.216.34']);
        Http::fake(fn (Request $r) => str_ends_with($r->url(), '/robots.txt') ? Http::response('', 404) : ($this->web)());
        $this->bootRules();
    }

    /** @param list<string> $lines */
    private function page(array $lines, string $charset = 'utf-8', string $said = ''): void
    {
        $html = '<html><head><title>x</title></head><body>' . implode('', array_map(fn ($l) => "<p>{$l}</p>", $lines)) . '</body></html>';
        $body = $charset === 'utf-8' ? $html : (string) iconv('UTF-8', $charset, $html);
        $this->web = fn () => Http::response($body, 200, ['Content-Type' => 'text/html' . ($said === '' ? '' : "; charset={$said}")]);
    }

    private function look(): string
    {
        $said = SourceWatch::look($this->text->id);
        $this->travel(25)->hours();

        return $said;
    }

    /** مادّةٌ فيها مبلغٌ علّمها كاتبُ القواعد خطأً، وقاعدةٌ معتمدةٌ تستند إلى نصّها */
    private function markedArticle(): \App\Models\LawRuleVersion
    {
        $this->page([...self::LINES, 'لا يقلُّ رأسُ المال عن 5000 دينار']);
        SourceWatch::set($this->writer, $this->text, true);
        $this->look();
        $this->page([...self::LINES, 'لا يقلُّ رأسُ المال عن 7000 دينار']);
        $this->assertSame('changed', $this->look());
        $c = LawSourceChange::query()->sole();
        SourceMarks::skip($this->writer, $c, 0);
        SourceWatch::done($this->writer, $c, 'قرأته ونظرت فيه');
        $this->coverage();

        return $this->passed($this->ready());
    }

    public function test_a_new_amount_in_a_marked_article_is_not_called_unchanged(): void
    {
        $v = $this->markedArticle();
        $this->page([...self::LINES, 'لا يقلُّ رأسُ المال عن 50000 دينار']);
        $said = $this->look();
        $page = (string) $this->actingAs($this->writer)->get(route('law.rules.pack', $this->pack->id))->getContent();
        $this->assertTrue($said !== 'same' || $v->fresh()->review_at !== null || str_contains($page, '50000'), 'قيل: ' . SourceWatch::answer($said, $this->text) . ' ولا أثرَ للمبلغ الجديد في الصفحة، ولا وسمَ على القاعدة');
    }

    public function test_a_marked_article_that_is_deleted_is_seen(): void
    {
        $this->markedArticle();
        $this->page(self::LINES);
        $this->assertSame('changed', $this->look(), 'حُذفت المادّةُ كلُّها');
    }

    public function test_the_same_text_in_four_encodings_is_the_same_and_a_change_in_any_is_seen(): void
    {
        $plain = ['بند 1: سطر تجريبي اول لا يعني شيئا', 'بند 2: سطر تجريبي ثان لا يعني شيئا'];
        $this->page($plain, 'utf-8', 'utf-8');
        SourceWatch::set($this->writer, $this->text, true);
        $this->look();
        foreach ([['WINDOWS-1256', 'windows-1256'], ['ISO-8859-6', 'iso-8859-6'], ['utf-8', '']] as [$as, $said]) {
            $this->page($plain, $as, $said);
            $this->assertSame('same', $this->look(), $as);
        }
        $this->page([$plain[0], 'بند 2: سطر تجريبي ثالث لا يعني شيئا'], 'WINDOWS-1256', 'windows-1256');
        $this->assertSame('changed', $this->look());
    }

    public function test_past_the_size_or_on_a_time_out_nothing_is_called_unchanged_and_the_text_stays(): void
    {
        $this->page(self::LINES);
        SourceWatch::set($this->writer, $this->text, true);
        $this->look();
        $was = LawSourceWatch::query()->sole()->text;
        $big = str_repeat('<p>سطرٌ طويلٌ يتكرّر في الصفحة</p>', 60000);
        $this->web = fn () => Http::response($big, 200, ['Content-Type' => 'text/html; charset=utf-8']);
        $this->assertSame('missed', $this->look());
        $this->web = fn () => throw new \Illuminate\Http\Client\ConnectionException('timed out');
        $this->assertSame('missed', $this->look());
        $this->assertSame($was, LawSourceWatch::query()->sole()->text);
    }

    public function test_the_phone_gives_a_rule_only_to_who_may_and_only_while_the_feature_is_on(): void
    {
        $this->coverage();
        $this->passed($this->ready());
        $e = $this->entity();
        $this->linked($e, $this->co);
        $at = "/api/mobile/v1/ops/law/entities/{$e->id}/rules";
        $ok = $this->phone($this->person())->getJson($at)->assertOk();
        $this->assertStringContainsString('unknown', (string) $ok->getContent());
        $this->assertContains($this->phone($this->person(self::READ, [$this->sister->id]))->getJson($at)->status(), [403, 404]);
        $this->assertContains($this->phone($this->person(['v' => 1]))->getJson($at)->status(), [403, 404]);
        CompanyFeatures::set($this->owner, RuleScope::FEATURE, (string) $this->co->id, false, 'تجربة');
        $off = $this->phone($this->person())->getJson($at);
        $this->assertTrue(in_array($off->status(), [403, 404], true) || ! str_contains((string) $off->getContent(), 'جملةٌ تجريبيةٌ تُقرأ'), $off->status() . '');
    }
}
