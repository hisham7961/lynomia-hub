<?php

namespace Tests\Feature\Review21;

use App\Support\Fabric\Contracts\HoldsFacts;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Keep\Clearing;
use App\Support\Fabric\Keep\Retention;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** ما تحذفه مدّةُ الحفظ وما زال يقوم عليه شيء */
class WhatIsClearedTest extends TestCase
{
    use FabricWorld;
    use MoneyOnItsWay;
    use ThingsOfTheWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-02 09:00:00');
        $this->openTheFabric();
        $this->allWasRead();
    }

    /**
     * طلبٌ بمئةٍ قُبض منه تسعون: حالةٌ مفتوحةٌ على عشرة. ثم اختار المالكُ أن تُحفظ الطلباتُ والدفعاتُ مئةَ يوم، فجاء ليلٌ.
     * وفي رأس `Clearing`: «وما تقوم عليه حالةٌ مفتوحةٌ يبقى مهما قالت المدّة».
     */
    public function test_مدة_الحفظ_تحذف_الطلب_الذي_تقوم_عليه_حالة_مفتوحة_ثم_تسويها_وحدها(): void
    {
        $gate = $this->sourceOf($this->ours, 'gate', ['kind' => 'payment_account', 'name' => 'بوابة الدفع']);
        $this->travelTo('2026-02-12 09:00:00');
        $this->ordered($this->shop, '1', '100', '2026-02-10');
        $this->charged($gate, 'p-1', '2026-02-10', '90', ['order_number' => '1']);
        $this->reconciled('2026-02-10', '2026-02-10');
        $this->assertSame(['order_payment 1 | 100 - 90 | open: discrepancy'], $this->cases());

        $this->travelTo('2026-06-02 09:00:00');
        foreach (['orders', 'charges'] as $dataset) $this->app->make(Retention::class)->choose((string) $this->ours->id, $dataset, 100, 'نحفظ مئة يوم', $this->owner);
        $this->artisan('hub:fabric-clear')->assertSuccessful();
        $stands = $this->fact($this->shop, 'orders', '1') !== null;
        $this->artisan('hub:fabric-reconcile')->assertSuccessful();
        $this->assertSame([true, ['order_payment 1 | 100 - 90 | open: discrepancy']], [$stands, $this->cases()]);
    }

    /** لكلِّ نوعٍ مدّتُه: الدفعاتُ أربعين يوماً والطلباتُ بلا نهاية. والطلبُ القديمُ دُفع واتّفق طرفاه قبل أن تُحذف دفعتُه */
    public function test_طلبات_دفعت_تصير_حالات_لم_تدفع_حين_تحفظ_الدفعات_مدة_أقصر_من_الطلبات(): void
    {
        $gate = $this->sourceOf($this->ours, 'gate', ['kind' => 'payment_account', 'name' => 'بوابة الدفع']);
        foreach (['old' => '2026-04-03', 'a' => '2026-05-10', 'b' => '2026-05-11', 'c' => '2026-05-12', 'd' => '2026-05-13', 'e' => '2026-05-14', 'f' => '2026-05-15'] as $key => $day) {
            $this->ordered($this->shop, $key, '100', $day);
            $this->charged($gate, "p-{$key}", $day, '100', ['order_number' => $key]);
        }
        $this->artisan('hub:fabric-reconcile')->assertSuccessful();
        $this->assertSame([], $this->cases());

        $this->app->make(Retention::class)->choose((string) $this->ours->id, 'charges', 40, 'نحفظ أربعين يوماً', $this->owner);
        $this->artisan('hub:fabric-clear')->assertSuccessful();
        $this->artisan('hub:fabric-reconcile')->assertSuccessful();
        $this->assertSame([], $this->cases());
    }

    /** أُطفئت «المصادر الخارجية» لشركة، وشاشةُ القواعد تقول للمالك عمّا دخل قبلها: «تسري عليه المدة والنسيان» */
    public function test_مدة_الحفظ_لا_تسري_والمصادر_مطفأة_والشاشة_تقول_للمالك_إنها_تسري(): void
    {
        $this->ordered($this->shop, '1', '100', '2026-02-10');
        $this->app->make(Retention::class)->choose((string) $this->ours->id, 'orders', 40, 'نحفظ أربعين يوماً', $this->owner);
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'توقّفنا عن المتجر');
        $this->actingAs($this->owner)->get(route('sourcerules.index', ['company' => (string) $this->ours->id]))->assertOk()->assertSee('ما دخل من قبل ما زال محفوظاً، وتسري عليه المدة والنسيان');

        $this->artisan('hub:fabric-clear')->assertSuccessful();
        $this->assertNull($this->fact($this->shop, 'orders', '1')?->number);
    }

    /** الحذفُ شرائحُ من خمسمئة، وكلُّ شريحةٍ تُودع وحدَها. وما ذهب يُكتب في التدقيق بعد آخرها */
    public function test_حذف_انقطع_بعد_شريحته_الأولى_لا_يقول_التدقيق_ما_ذهب(): void
    {
        $this->takeIn($this->shop, 'orders', array_map(fn (int $nth) => $this->order("o{$nth}", '2026-02-10T10:00:00Z', ['placed_at' => '2026-02-10T09:00:00Z']), range(1, 501)));
        $this->app->make(Retention::class)->choose((string) $this->ours->id, 'orders', 40, 'نحفظ أربعين يوماً', $this->owner);
        $this->app->bind('test.cut', static fn (): HoldsFacts => new class implements HoldsFacts
        {
            public function why(): string
            {
                return 'cut';
            }

            public function among(string $company, string $dataset, array $facts): array
            {
                return in_array('o501', array_column($facts, 'key'), true) ? throw new \RuntimeException('انقطع') : [];
            }
        });
        $this->app->tag(['test.cut'], 'fabric.holds');
        $this->artisan('hub:fabric-clear')->assertFailed();

        $this->assertSame(1, DB::table('fabric_orders')->where('company_id', $this->ours->id)->count());
        $this->assertSame(500, (int) (json_decode((string) DB::table('audits')->where('action', Clearing::AUDIT_ACTION)->value('after'), true)['facts'] ?? 0));
    }
}
