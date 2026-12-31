<?php

namespace Tests\Feature\Review21;

use App\Support\Fabric\Contracts\NotesAConflict;
use App\Support\Fabric\NobodyHears;
use App\Support\Ops\Health;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** ما يقع ولا يقوله أحد، وما يقوله الرابطُ الغريب */
class WhatNobodyIsToldTest extends TestCase
{
    use FabricWorld;
    use MoneyOnItsWay;
    use ThingsOfTheWorld;

    /** من يسمع في التطبيق نفسِه، قبل أن يضع `FabricWorld` مستمعاً من عنده */
    private NotesAConflict $hears;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hears = $this->app->make(NotesAConflict::class);
        $this->travelTo('2026-06-02 09:00:00');
        $this->openTheFabric();
    }

    /** الأوامرُ الثلاثةُ تكتب نبضتَها و«لم يكتمل» فيها، وصحّةُ التشغيل تقرأ `Health::JOBS` وحدَها */
    public function test_ليلة_تعذرت_فيها_مقارنة_المصادر_أو_لم_تكتمل_لا_تظهر_في_صحة_التشغيل(): void
    {
        foreach (['fabric-match', 'fabric-reconcile', 'fabric-clear'] as $job) Health::beat($job, 240000, 'fail', 'لم يكتمل 1 في وقته');

        $this->assertSame([], array_values(array_diff(['fabric-match', 'fabric-reconcile', 'fabric-clear'], array_keys(Health::scheduler()['data']['jobs']))));
    }

    /** `FACTS.md`: «حالتان للحظة واحدة: الأخيرة تقوم، ويُكتب التناقض» */
    public function test_متجر_قال_مبلغين_للحظة_واحدة_يقوم_الأخير_ولا_يكتب_أحد_التناقض(): void
    {
        foreach (['10', '20'] as $total) $this->sells($this->shop, '1', ['total' => $total], seen: '2026-05-05T10:00:00Z');
        $this->assertSame('20.000000', (string) $this->fact($this->shop, 'orders', '1')->total);

        $this->assertNotInstanceOf(NobodyHears::class, $this->hears);
    }

    /** بابُ الجوال يردّ 404 لما زاد على ثماني عشرة خانة */
    public function test_رابط_حالة_برقم_طويل_خطأ_500_لا_غير_موجود(): void
    {
        $this->assertSame(404, $this->actingAs($this->owner)->get('/source-review/cases/' . str_repeat('9', 23))->getStatusCode());
    }
}
