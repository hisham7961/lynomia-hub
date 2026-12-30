<?php

namespace Tests\Feature\Strategy;

use App\Models\Strategy\MarketFact;
use App\Support\Insights\Strategy\Entry\EntryBook;
use App\Support\Insights\Strategy\Entry\EntryDesk;
use App\Support\Insights\Strategy\Entry\Facts;
use App\Support\Insights\Strategy\Entry\Questions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** ما نعرفه عن سوقٍ وما نفترضه وما لا نعرفه */
class EntryFactsTest extends TestCase
{
    use EntryFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootEntry();
    }

    /** @param array<string, mixed> $x */
    private function refused(string $question, array $x, string $field): void
    {
        $n = MarketFact::count();
        try {
            $this->fact($question, $x);
            $this->fail("قُبل: {$question} " . json_encode($x, JSON_UNESCAPED_UNICODE));
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
        $this->assertSame($n, MarketFact::count());
    }

    public function test_ما_لا_نعرفه_يُقال_قبل_ما_نعرفه(): void
    {
        $page = EntryBook::page($this->rep, $this->market);
        $this->assertSame(['known' => 0, 'assumed' => 0, 'unknown' => count(Questions::ALL)], $page['tally']);
        $this->fact('buyers', ['body' => 'أصحابُ متاجر صغيرة']);
        $this->fact('start_cost', ['kind' => 'assumed', 'source' => 'تكلفة دخولنا قطر', 'number' => '18000']);
        $page = EntryBook::page($this->rep, $this->market);
        $this->assertSame('لا نعرف 12، ونفترض 1، ونعرف 1 من 14 سؤالاً.', $page['said']);
        $html = self::plainText((string) $this->actingAs($this->rep)->get(route('markets.show', $this->market->id))->assertOk()->getContent());
        $at = array_map(fn ($s) => (int) mb_strpos($html, $s), ['كم يُنفَق هناك في السنة', 'كم يكلّف البدء؟', 'من يشتري هناك، ولماذا؟']);
        $this->assertNotContains(0, $at);
        $this->assertSame($at, [min($at), array_values(array_diff($at, [min($at), max($at)]))[0], max($at)], 'المجهولُ ثم المفترضُ ثم المعروف');
        $this->assertStringContainsString('مفترض', $html);
        $this->assertStringContainsString('على أساس: تكلفة دخولنا قطر', $html);
    }

    public function test_المفترضُ_لا_يصير_معروفاً_إلا_بمصدر(): void
    {
        $this->fact('reach', ['kind' => 'assumed', 'source' => 'تقديرُنا']);
        $this->assertSame('assumed', $this->stands('reach'));
        $told = $this->fact('reach', ['kind' => 'told', 'source' => 'شريكُنا هناك', 'number' => '80']);
        $this->assertSame('known', $this->stands('reach'));
        EntryDesk::withdraw($this->rep, $this->market, $told->id, 'لم يكن يقصد هذه الفئة');
        $this->assertSame('assumed', $this->stands('reach'), 'سُحب ما عُدّ فعاد الافتراض');
        // توقُّعُ ما لم يحدث مفترضٌ ولو نُسب إلى مصدر
        $this->refused('sales', ['kind' => 'source'], 'kind');
        $this->refused('growth', ['year' => 2027], 'kind');
        $this->fact('growth', ['year' => 2027, 'kind' => 'assumed', 'number' => '-3.5']);
        $this->assertSame('assumed', $this->stands('growth'));
    }

    public function test_مصدران_يختلفان_يبقيان_حتى_يُحسما(): void
    {
        $a = $this->fact('size', ['number' => '310000000']);
        $this->assertSame('known', $this->stands('size'));
        $this->fact('size', ['number' => '260000000', 'source' => 'دراسة الوزارة']);
        $this->assertSame('differs', $this->stands('size'));
        $this->assertSame('unknown', Facts::part('differs'));
        EntryDesk::withdraw($this->rep, $this->market, $a->id, 'يعدّ ما لا نبيعه');
        $this->assertSame('known', $this->stands('size'));
        // المصدرُ الذي كتب رقماً بعد رقم صحّح نفسَه، والاتفاقُ ليس خلافاً
        $this->fact('size', ['number' => '262000000', 'source' => 'دراسة الوزارة', 'seen_on' => '2026-07-02']);
        $this->fact('size', ['number' => '262000000', 'source' => 'تقرير آخر']);
        $this->assertSame('known', $this->stands('size'));
        // وعامٌ أحدثُ يغلب ما قبله، ومن يعدّ شيئاً آخر سطرٌ آخر
        $this->fact('size', ['number' => '300000000', 'source' => 'تقرير آخر', 'year' => 2026]);
        $this->assertSame('known', $this->stands('size'));
        $this->fact('size', ['number' => '9', 'counts' => 'خدماتُ التصميم وحدَها', 'kind' => 'assumed']);
        $now = Facts::standing([$this->market->id])[$this->market->id]['size'];
        $this->assertSame(['assumed', 2], [$now['state'], count($now['lines'])], 'للسؤال أقلُّ سطريه علماً');
    }

    public function test_ما_قدُم_يعود_إلى_ما_لا_نعرفه(): void
    {
        $this->fact('channels', ['seen_on' => '2025-07-02']);
        $this->assertSame('known', $this->stands('channels'), 'ثلاثمئةٍ وخمسةٌ وستون يوماً: آخرُ يومٍ في عمره');
        $this->travelTo('2026-07-03 09:00');
        $this->assertSame('old', $this->stands('channels'));
        $this->actingAs($this->rep)->get(route('markets.show', $this->market->id))->assertSee('عرفناه وقدُم')->assertSee('لا نعرف 14');
        $this->policy('strategy.market_days', '400');
        $this->assertSame('known', $this->stands('channels'));
        // رقمٌ جديدٌ من مصدرٍ قديم يُحييه، والمفترضُ لا يقدُم: لم يكن معروفاً
        $this->policy('strategy.market_days', '30');
        $this->fact('delivery', ['number' => '3', 'seen_on' => '2026-01-01']);
        $this->fact('month_cost', ['kind' => 'assumed', 'seen_on' => '2026-01-01']);
        $this->assertSame(['old', 'assumed'], [$this->stands('delivery'), $this->stands('month_cost')]);
        $this->fact('delivery', ['number' => '3', 'seen_on' => '2026-07-02']);
        $this->assertSame('known', $this->stands('delivery'));
    }

    public function test_رقمٌ_لا_يُعرف_ماذا_يعدّ_لا_يُقبل(): void
    {
        $this->refused('size', ['counts' => ''], 'counts');
        $this->refused('size', ['year' => ''], 'year');
        $this->refused('size', ['currency' => ''], 'currency');
        $this->refused('size', ['number' => ''], 'number');
        $this->refused('size', ['number' => '-5'], 'number');
        $this->refused('size', ['number' => '5', 'number_to' => '5'], 'number_to');
        $this->refused('delivery', ['number' => '2.5'], 'number');
        $this->refused('buyers', ['body' => ' '], 'body');
        $this->refused('buyers', ['source' => ''], 'source');
        $f = $this->fact('delivery', ['number' => '3', 'number_to' => '5', 'counts' => 'من الكويت إلى الرياض', 'year' => null]);
        $this->assertSame('من 3 إلى 5 أيّام (من الكويت إلى الرياض)', Questions::say($f->refresh()));
        $this->assertNull($f->currency, 'لا عملةَ لعدد الأيّام');
        $this->assertStringContainsString('−3.5٪', Questions::say($this->fact('growth', ['number' => '-3.5'])->refresh()));
        $this->assertStringContainsString('310,000,000', Questions::say($this->fact('size', ['number' => '310000000'])->refresh()));
    }

    public function test_ضغطتان_جوابٌ_واحد_وما_كُتب_لا_يُعدَّل(): void
    {
        $f = $this->fact('size', ['number' => '310000000']);
        $this->assertSame($f->id, $this->fact('size', ['number' => '310000000.00'])->id);
        $this->assertSame(1, MarketFact::count());
        EntryDesk::withdraw($this->rep, $this->market, $f->id, 'خطأٌ في النقل');
        $this->assertNotSame($f->id, $this->fact('size', ['number' => '310000000'])->id, 'المسحوبُ لا يُعاد بضغطة');
        foreach ([fn () => $f->refresh()->update(['value' => '1']), fn () => $f->refresh()->delete(), fn () => $f->refresh()->update(['withdrawn_why' => 'غيرُه']), fn () => $this->market->delete()] as $do) {
            try {
                $do();
                $this->fail('عُدّل ما لا يُعدَّل');
            } catch (\LogicException) {
                $this->assertSame('خطأٌ في النقل', $f->fresh()->withdrawn_why);
            }
        }
        $this->actingAs($this->rep)->get(route('markets.show', $this->market->id))->assertSee('أجوبةٌ سُحبت')->assertSee('خطأٌ في النقل');
        $this->expectException(ValidationException::class);
        EntryDesk::withdraw($this->rep, $this->market, $f->id, 'مرةً أخرى');
    }

    public function test_السوقُ_مرةً_واحدة_وتركُه_بسببه(): void
    {
        foreach ([['name' => 'متاجر  جدة', 'country' => 'السعوديّة'], ['name' => 'متاجر جدة', 'country' => 'السعودية']] as $same) {
            try {
                EntryDesk::add($this->rep, (string) $this->co->id, $same);
                $this->fail('سُجّل السوقُ مرتين');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('name', $e->errors());
            }
        }
        $other = EntryDesk::add($this->rep, (string) $this->co->id, ['name' => 'متاجر جدة', 'country' => 'قطر']);
        try {
            EntryDesk::edit($this->rep, $other, ['name' => 'متاجر جدة', 'country' => 'السعودية']);
            $this->fail('صار الثاني نسخةً من الأول');
        } catch (ValidationException) {
            $this->assertSame('قطر', $other->fresh()->country);
        }
        try {
            EntryDesk::state($this->rep, $this->market, 'aside', ' ');
            $this->fail('تُرك بلا سبب');
        } catch (ValidationException $e) {
            $this->assertSame([['why'], 'open'], [array_keys($e->errors()), $this->market->fresh()->state]);
        }
        EntryDesk::state($this->rep, $this->market, 'aside', 'أصغرُ من تكلفة البدء');
        $this->refused('buyers', [], 'question');
        $this->actingAs($this->rep)->get(route('markets.show', $this->market->id))->assertSee('أصغرُ من تكلفة البدء')->assertDontSee('أجب')->assertSee('أعد فتحَه');
        EntryDesk::state($this->rep, $this->market, 'open', null);
        $this->assertNotNull($this->fact('buyers'));
    }
}
