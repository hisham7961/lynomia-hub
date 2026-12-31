<?php

namespace Tests\Feature\Review22;

use App\Support\Connect\Contracts\Wanted;
use App\Support\Connect\Runs\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/** شركةٌ في السلة تبقى قدرتُها «مفعَّلة»: `CompanyFeatures::onlyEnabled()` لا ينظر أهي قائمة، ولوحُ القدرات لا يعرضها فلا تُطفأ */
class DeletedCompanyTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use PlaysReadings;
    use RefreshDatabase;

    public function test_شركة_حذفت_يبقى_متجرها_يقرا_بمفتاحها_ولا_تذكره_صفحة_الموصلات(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-24 09:00:00', 'UTC'));
        $this->openTheReadings();
        [$source] = $this->readFrom($this->ours, as: ['mark_at' => now()->subHours(2), 'next_at' => now()->subMinute()]);
        $asked = 0;
        $this->theProviderGives(function (Wanted $w, $of) use (&$asked): array {
            $asked++;

            return [self::page([])];
        });

        $this->actingAs($this->owner)->delete(route('m.destroy', ['companies', $this->ours->id]));
        $this->assertSoftDeleted('companies', ['id' => $this->ours->id]);
        $this->actingAs($this->owner)->get(route('connect.index'))->assertOk()->assertDontSee((string) $source->connect_account_id);

        app(Shift::class)->work(5.0);
        $this->assertSame(0, $asked, 'سُئل المتجرُ بمفتاح شركةٍ حُذفت');
    }
}
