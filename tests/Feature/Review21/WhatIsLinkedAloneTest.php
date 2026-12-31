<?php

namespace Tests\Feature\Review21;

use App\Models\Fabric\FabricEntityLink;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** «لا يُربط ما كان ظنّاً قبل موافقة إنسان» */
class WhatIsLinkedAloneTest extends TestCase
{
    use FabricWorld;
    use ThingsOfTheWorld;

    /** المتجرُ رقّم أصنافَه 1001 فصاعداً، وأودو كذلك. فالرمزُ واحدٌ ولا شيءَ غيرُه يجمعهما */
    public function test_صنفان_لا_يشتركان_إلا_في_رمز_من_أربعة_أرقام_يربطان_بلا_سؤال(): void
    {
        $this->travelTo('2026-03-10 09:00:00');
        $this->openTheFabric();
        $books = $this->booksOf($this->ours);
        $this->article($books, 'كرسي مكتب دوّار', '1001');
        $this->offers($this->shop, 'p1', ['sku' => '1001', 'name' => 'عطر عود كمبودي']);
        $this->look($this->ours, 'product');

        // `first_told` تسجيلُ الشيء أوّلَ ظهوره: عليه يقوم السؤال، ولا يربط شيئاً بشيء
        $this->assertSame([0, 1], [$this->questions($this->ours, FabricEntityLink::LINKED)->where('rule', '!=', 'first_told')->count(), $this->questions($this->ours)->count()]);
    }
}
