<?php

namespace Tests\Feature\Review34;

use App\Models\LawRuleVersion;
use App\Models\LawSourceChange;
use App\Models\LawSourceWatch;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Sources\SourceMarks;
use App\Support\Law\Sources\SourceWatch;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Law\RuleFixture;
use Tests\TestCase;

/** النظرةُ الخامسة: صفحةٌ مشكوكٌ فيها بعد التوقيع: لا اعتمادَ قبل جواب، ولكلِّ جوابٍ طريقٌ إلى آخره */
class FifthLookTest extends TestCase
{
    use RuleFixture;

    private LawRuleVersion $v;

    private string $seen;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRules();
        LawSourceWatch::create(['source_id' => $this->text->id, 'state' => 'on', 'url' => $this->text->url, 'text' => "مادة 1: أولى\nنصٌّ", 'read_at' => now(), 'last' => 'read', 'next_at' => now()->addDay(), 'set_by' => $this->writer->id]);
        $this->coverage();
        $this->v = $this->ready();
        $this->sign();
        $this->seen = RuleDesk::seen($this->v->fresh());   // فتح الثاني الصفحةَ قبل الشكّ
        $this->travel(1)->minutes();
        LawSourceWatch::sole()->update(['last' => 'strange', 'doubt' => "مادة 1: غيرُها\nكلامٌ جديد"]);
    }

    private function sign(): void
    {
        $this->unasked(fn () => RuleDesk::sign($this->adviser, $this->v->fresh(), RuleDesk::seen($this->v->fresh())));
    }

    private function approve(string $seen): LawRuleVersion
    {
        return $this->unasked(fn () => RuleDesk::approve($this->second, $this->v->fresh(), $seen));
    }

    public function test_no_approval_while_unanswered_nor_after_switching_the_watch_off_and_on(): void
    {
        $this->assertThrows(fn () => $this->approve($this->seen), ValidationException::class);
        SourceWatch::set($this->writer, $this->text, false);
        SourceWatch::set($this->writer, $this->text, true);
        $this->assertThrows(fn () => $this->approve(RuleDesk::seen($this->v->fresh())), ValidationException::class);
    }

    public function test_saying_yes_leads_to_a_new_signature_and_an_approval(): void
    {
        $this->assertSame('text', $this->yes()->kind);
        $this->assertThrows(fn () => $this->approve(RuleDesk::seen($this->v->fresh())), ValidationException::class);
        SourceWatch::done($this->writer, LawSourceChange::sole(), 'قرأته ونظرت فيه');
        $this->unasked(fn () => RuleDesk::giveBack($this->second, $this->v->fresh(), 'تغيّر النصّ'));
        $this->travel(1)->minutes();
        $this->sign();
        $this->assertSame('active', $this->approve(RuleDesk::seen($this->v->fresh()))->state);
    }

    private function yes(): LawSourceChange
    {
        SourceMarks::accept($this->writer, $this->text, SourceMarks::print(LawSourceWatch::sole()));

        return LawSourceChange::sole();
    }

    public function test_a_page_opened_before_the_doubt_does_not_approve_after_the_watch_was_stopped_without_saying_so(): void
    {
        SourceWatch::set($this->writer, $this->text, false);
        $this->actingAs($this->second)->get(route('law.rules.version', $this->v->id))->assertSee('لا يشبه ما نعرفه');
        $this->assertThrows(fn () => $this->approve($this->seen), ValidationException::class);
    }
}
