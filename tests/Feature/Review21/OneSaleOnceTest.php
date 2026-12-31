<?php

namespace Tests\Feature\Review21;

use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ReadsAPage;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** «لا يُجمع البيعُ نفسُه مرّتين»، ولا يسقط من المجموع */
class OneSaleOnceTest extends TestCase
{
    use FabricWorld;
    use MoneyOnItsWay;
    use ReadsAPage;
    use SpeaksForTheStores;
    use ThingsOfTheWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-02 09:00:00');
        $this->openTheFabric();
        $this->twoShops();
        $this->allWasRead();
    }

    /** البيعُ كُتب في المتجر مرّتين، وأمرُه في أودو واحد، وقال شخصٌ إنهما هو */
    public function test_طلبان_في_متجر_واحد_قال_شخص_إنهما_بيع_واحد_يجمعان_مرتين_ما_دام_المعتمد_متجرا_وحده(): void
    {
        $this->booked($this->booksOf($this->ours), '1', '10', ['order_day' => '2026-05-04']);
        foreach (['1', '1b'] as $key) $this->sells($this->shop, $key, ['placed_at' => '2026-05-04T09:00:00Z', 'total' => '10', 'number' => '1'], seen: '2026-05-05T10:00:00Z');
        $this->look($this->ours, 'order');
        while (($asked = $this->questions($this->ours)->first()) !== null) $this->things()->link($asked, $this->decides($asked->fabric_entity_id));

        $this->speaks('2026-05-01', null, [$this->shop]);
        $this->assertSame(['amounts' => ['KWD' => '10.000'], 'orders' => 1, 'missing' => []], $this->figure('2026-05-01', '2026-05-31'));
    }

    /** البيعُ الواحدُ عند المتجر بعد منتصف الليل وعند السوق قبله: كلٌّ منهما يتكلم في غير يوم نسخته */
    public function test_بيع_ربطه_شخص_يسقط_من_المجموع_حين_يتبدل_المتكلم_بين_يومي_نسختيه(): void
    {
        $this->sells($this->shop, '1', ['placed_at' => '2026-05-15T21:30:00Z', 'total' => '10', 'refs' => ['marketplace' => 'm1']], seen: '2026-05-16T10:00:00Z');
        $this->sells($this->other, 'm1', ['placed_at' => '2026-05-15T20:30:00Z', 'total' => '10'], seen: '2026-05-16T10:00:00Z');
        $this->look($this->ours, 'order');
        while (($asked = $this->questions($this->ours)->first()) !== null) $this->things()->link($asked, $this->decides($asked->fabric_entity_id));

        $this->speaks('2026-05-01', '2026-05-15', [$this->shop]);
        $this->speaks('2026-05-16', null, [$this->other]);
        $this->assertSame(['amounts' => ['KWD' => '10.000'], 'orders' => 1, 'missing' => []], $this->figure('2026-05-01', '2026-05-31'));
    }

    /** المتجرُ يسمّي طلبَ السوق ومبلغُهما لا يتّفق: سؤالٌ ينتظر، والاثنان في المجموع */
    public function test_الشاشة_تقول_كل_منها_مرة_واحدة_وفيها_طلبان_ينتظران_سؤال_هل_هما_بيع_واحد(): void
    {
        $this->sells($this->shop, '1', ['placed_at' => '2026-05-04T09:00:00Z', 'total' => '11', 'refs' => ['marketplace' => 'm1']], seen: '2026-05-05T10:00:00Z');
        $this->sells($this->other, 'm1', ['placed_at' => '2026-05-04T09:00:00Z', 'total' => '10'], seen: '2026-05-05T10:00:00Z');
        $this->look($this->ours, 'order');
        $this->assertCount(1, $this->questions($this->ours));
        $this->speaks('2026-05-01', null, [$this->shop, $this->other]);

        $this->assertFalse(str_contains($this->words($this->screen('2026-05-01', '2026-05-31')), 'كلٌّ منها مرة واحدة'));
    }
}
