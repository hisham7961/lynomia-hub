<?php

namespace Tests\Feature\Review36;

use App\Models\LawSourceWatch;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Sources\SourceWatch;
use Tests\Feature\Law\RuleFixture;
use Tests\TestCase;

/** 06e71d45: لا يُوقَّع ونصٌّ مشكوكٌ فيه، ولا بابَ مسدوداً على إنسان */
class SourceDoubtTest extends TestCase
{
    use RuleFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRules();
        LawSourceWatch::create(['source_id' => $this->text->id, 'state' => 'on', 'url' => $this->text->url, 'text' => "مادة 1: أولى\nنصٌّ", 'read_at' => now(), 'last' => 'strange', 'doubt' => "تسجيل الدخول\nكلمة المرور", 'next_at' => now()->addDay(), 'set_by' => $this->writer->id]);
    }

    public function test_a_doubt_stops_signing(): void
    {
        $this->assertStringContainsString('لا يشبه ما نعرفه', (string) SourceWatch::standsInTheWay($this->ready()));
    }

    /** الشاشةُ تقول: «وإن لم يكن هو، فصحّح عنوانَ المصدر أو أوقف متابعتَه». أوقفها، فيجب أن يُفتح الباب */
    public function test_saying_no_by_stopping_the_watch_as_the_screen_says_opens_the_door(): void
    {
        $v = $this->ready();
        $this->actingAs($this->writer)->get(route('law.rules.pack', $this->pack->id))->assertOk()->assertSee('أوقف متابعتَه');
        $this->post(route('law.rules.act'), ['do' => 'watch', 'on' => 0, 'source' => $this->text->id])->assertSessionHasNoErrors();
        $this->assertSame('off', LawSourceWatch::firstOrFail()->state);
        // السؤالُ لم يعد يُعرض، فلا مكانَ يُجاب فيه
        $this->get(route('law.rules.pack', $this->pack->id))->assertOk()->assertDontSee('أهذا هو النصّ؟');
        $this->assertNull(SourceWatch::standsInTheWay($v->fresh()), 'أوقف المتابعةَ كما قيل له، وبقي التوقيعُ مرفوضاً بسؤالٍ لا يُعرض');
        $this->get(route('law.rules.version', $v->id))->assertOk()->assertSee('وآخرُ ما قُرئ من صفحته لا يشبه ما نعرفه');
    }

    /** ومن صحّح العنوانَ: تقف متابعتُه وحدَها، والشكُّ كان في العنوان القديم */
    public function test_correcting_the_address_as_the_screen_says_opens_the_door(): void
    {
        $v = $this->ready();
        RuleDesk::source($this->writer, $this->pack, ['kind' => 'other', 'title' => 'نصٌّ تجريبيّ', 'reference' => 'ت/1', 'url' => 'https://law.example.test/the-real-text'], (string) $this->text->id);
        $this->assertSame('https://law.example.test/the-real-text', $this->text->fresh()->url);
        $this->assertNull(SourceWatch::standsInTheWay($v->fresh()));
    }
}
