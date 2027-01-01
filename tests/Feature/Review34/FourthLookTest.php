<?php

namespace Tests\Feature\Review34;

use App\Models\LawRuleVersion;
use App\Models\LawSourceChange;
use App\Models\LawSourceWatch;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Sources\SourceMarks;
use App\Support\Law\Sources\SourceWatch;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Law\RuleFixture;
use Tests\TestCase;

/** النظرةُ الرابعة: ما يُعتمد والنصُّ تغيّر، أو قُرئ ولم يُعرف */
class FourthLookTest extends TestCase
{
    use RuleFixture;

    private string $html = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance('hub.dns', fn () => ['93.184.216.34']);
        Http::fake(fn (Request $r) => str_ends_with($r->url(), '/robots.txt') ? Http::response('', 404) : Http::response($this->html, 200, ['Content-Type' => 'text/html; charset=utf-8']));
        config(['mail.default' => 'array']);
        $this->bootRules();
    }

    /** @param list<string> $lines */
    private function read(array $lines): string
    {
        $this->html = '<body>' . implode('', array_map(fn ($l) => "<p>{$l}</p>", $lines)) . '</body>';
        $said = SourceWatch::look($this->text->id);
        $this->travel(25)->hours();

        return $said;
    }

    /** علّم الكاتبُ السطرَ الذي فيه المبلغ @param \Closure(string): list<string> $law */
    private function marked(\Closure $law): void
    {
        SourceWatch::set($this->writer, $this->text, true);
        $this->read($law('5000'));
        $this->assertSame('changed', $this->read($law('6000')));
        $c = LawSourceChange::sole();
        SourceMarks::skip($this->writer, $c, 0);
        SourceWatch::done($this->writer, $c, 'قرأته ونظرت فيه');
        $this->coverage();
    }

    private function signed(string $article): LawRuleVersion
    {
        $v = $this->ready(['cites' => [['source' => $this->text->id, 'article' => $article, 'quote' => null]]]);
        $this->unasked(fn () => RuleDesk::sign($this->adviser, $v->fresh(), RuleDesk::seen($v->fresh())));

        return $v->fresh();
    }

    public function test_a_page_rewritten_after_the_signature_and_still_in_doubt_is_said_to_who_approves(): void
    {
        SourceWatch::set($this->writer, $this->text, true);
        $this->read(['مادة 1: رأسُ المال', 'لا يقلُّ عن 5000 دينار', 'مادة 2: الدفاتر', 'تُحفظ الدفاتر']);
        $this->coverage();
        $v = $this->signed('مادة 1');
        $this->travel(1)->minutes();
        $this->assertNull(RuleDesk::unapprovable($this->second, $v->fresh()));
        $this->assertSame('missed', $this->read(['مادة 1: حُدّد رأسُ المال من جديد بخمسين ألفاً', 'وألغي ما سواه من الأحكام السابقة كلِّها', 'مادة 2: تُحفظ السجلاتُ إلكترونياً وحدَها']));
        $this->assertNotNull(LawSourceWatch::sole()->doubt);
        $why = RuleDesk::unapprovable($this->second, $v->fresh());
        $page = (string) $this->actingAs($this->second)->get(route('law.rules.version', $v->id))->assertOk()->getContent();
        $this->assertTrue($why !== null || str_contains($page, 'فلا نعرف'), 'قُرئ نصٌّ غيرُ ما وُقّع عليه، ويعتمدها الثاني ولا يُقال له');
    }

    public function test_an_article_quoted_inside_the_cited_one_does_not_take_its_line(): void
    {
        $law = fn (string $n) => ['مادة 1: تعديلُ القانون السابق', 'يُستبدل بنصّ المادة السابعة منه النصُّ الآتي', 'تمهيدٌ أوّل', 'تمهيدٌ ثانٍ', 'مادة 7: رأسُ المال', "ولا يقلُّ عن {$n} دينار", 'مادة 2: النفاذ', 'يُعمل به من تاريخ نشره'];
        $this->marked($law);
        $v = $this->passed($this->ready(['cites' => [['source' => $this->text->id, 'article' => 'مادة 1', 'quote' => null]]]));
        $this->assertSame('marked', $this->read($law('50000')));
        $this->assertNotNull($v->fresh()->review_at, 'المبلغُ في نصٍّ تنقله المادة 1 من قانونٍ آخر');
    }
}
