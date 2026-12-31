<?php

namespace Tests\Feature\Strategy;

use App\Support\Ai\Ask\AskTools;
use App\Support\Insights\Strategy\SectionAccess;
use Tests\Feature\AskHub\AskReadyCase;

/** «أندخل جدة؟»: يبدأ الجوابُ بما لا نعرفه، والمفترضُ يصل موسوماً */
class EntryAskTest extends AskReadyCase
{
    use AsksOfSections, EntryFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootEntry();
        $this->fact('buyers', ['body' => 'أصحابُ المتاجر الصغيرة']);
        $this->fact('sales', ['number' => '40000', 'source' => 'على مثل مبيعات الكويت']);
        $this->paper(['asks' => ['licence' => ['state' => 'open']]]);
    }

    public function test_ما_لا_نعرفه_أولاً(): void
    {
        $u = $this->asks(['competitors']);
        $r = $this->reads('hub_market_entry', $u);
        $this->assertSame([['متاجر جدة', 'السعودية', 'ندرسه', 12, 1, 1, 'تنتظر قراراً', null]], array_map(fn ($x) => [$x['market'], $x['country'], $x['state'], $x['unknown'], $x['assumed'], $x['known'], $x['verdict'], $x['changed_since_paper']], $r['rows']));

        $this->fact('lack', ['body' => 'توصيلٌ في اليوم نفسه']);
        $r = $this->reads('hub_market_entry', $u, ['market' => 'متاجر جده']);
        $this->assertSame([...array_fill(0, 11, 'لا نعرفه'), 'نفترضه', 'نعرفه', 'نعرفه'], array_column($r['rows'], 'state'));
        $this->assertSame([null, 'مفترض', 'على مثل مبيعات الكويت'], [$r['rows'][0]['answer'], $r['rows'][11]['basis'], $r['rows'][11]['source']]);
        $this->assertSame(['من يشتري هناك، ولماذا؟', 'أصحابُ المتاجر الصغيرة', 'تقرير الغرفة', '2026-07-01'], [$r['rows'][12]['question'], $r['rows'][12]['answer'], $r['rows'][12]['source'], $r['rows'][12]['seen_on']]);
        $this->assertSame(['ما لا نعرفه' => '11', 'ما نفترضه' => '1', 'ما نعرفه' => '2'], self::figures($r));
        foreach (['لا نعرف 11', 'تنتظر قراراً', 'وتغيّر بعد كتابتها: ما الذي لا يجدونه اليوم؟'] as $say) $this->assertStringContainsString($say, $r['note']);

        // اسمٌ لا سوقَ له يعود بالقائمة
        $r = $this->reads('hub_market_entry', $u, ['market' => 'دبي']);
        $this->assertSame(['متاجر جدة'], array_column($r['rows'], 'market'));
        $this->assertStringContainsString('لا سوقَ واحداً بهذا الاسم', $r['note']);
    }

    public function test_لا_يُنشر_رقمٌ_لم_يُكتب(): void
    {
        $u = $this->asks(['competitors']);
        $say = fn (string $a) => (string) ($this->says('hub_market_entry', $u, $a, ['market' => 'متاجر جدة'])['answer'] ?? '');
        $this->assertStringContainsString('12', $say('لا نعرف 12 من الأسئلة.'));
        $this->assertStringNotContainsString('70000', $say('سنبيع 70000 ر.س في الشهر.'));
    }

    public function test_لمن_يقرأ_القسمَ_الآن_وحدَه(): void
    {
        $u = $this->asks(['competitors']);
        $far = $this->company('شركة باء');
        $this->feature(SectionAccess::MARKET, $far);
        $this->assertSame([], AskTools::run('hub_market_entry', [], $this->asks(['competitors'], [$far->id]))['rows']);
        $r = AskTools::run('hub_market_entry', ['market' => 'متاجر جدة'], $this->asks(['competitors'], [$far->id]));
        $this->assertSame([[], false], [$r['rows'], str_contains($r['note'], 'متاجر')]);
        $old = $this->saved($u, $this->says('hub_market_entry', $u, 'لا نعرف 12 من الأسئلة.', ['market' => 'متاجر جدة']));
        $this->assertTrue($this->kept($u, $old));
        $u->update(['companies' => [(string) $far->id]]);
        $this->assertFalse($this->kept($u, $old), 'صار في شركةٍ أخرى');
        $u->update(['companies' => [(string) $this->co->id]]);
        $this->assertTrue($this->kept($u, $old));
        $this->feature(SectionAccess::MARKET, null, false);
        $this->assertFalse($this->kept($u, $old));
    }
}
