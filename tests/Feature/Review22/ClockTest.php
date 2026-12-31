<?php

namespace Tests\Feature\Review22;

use App\Support\Fabric\Contracts\Covered;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/** ساعةُ الخادم تقدّمت ثم صُحِّحت */
class ClockTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use PlaysReadings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-01 09:00:00', 'UTC'));
        $this->openTheReadings();
    }

    public function test_ساعة_تقدمت_شهرا_دقيقة_واحدة_ثم_صححت_فتوقفت_القراءة_شهرا_ويقال_انها_كاملة(): void
    {
        $now = CarbonImmutable::now();
        [$source] = $this->readFrom($this->ours, as: ['next_at' => now(), 'from_day' => '2026-10-20', 'mark_at' => now()->subHour()]);
        $this->theProviderGives(static fn (): array => [self::page([self::order('1', '2026-11-01T08:30:00Z')])]);

        // الساعةُ خاطئةٌ دقيقةً واحدة، وفيها قُرئ الجديد
        $this->travelTo($now->addDays(30));
        $this->artisan('hub:connect')->assertSuccessful();

        // وصُحِّحت: طلبٌ جديدٌ عند المتجر، وثلاثةُ أيّامٍ من الدقائق
        $this->theProviderGives(static fn (): array => [self::page([self::order('2', '2026-11-01T10:00:00Z', placedAt: '2026-11-01T10:00:00Z')])]);
        for ($hour = 1; $hour <= 72; $hour += 6) {
            $this->travelTo($now->addHours($hour));
            $this->artisan('hub:connect');
        }
        $came = DB::table('fabric_orders')->where('connect_source_id', $source->id)->where('key', '2')->exists();
        $covered = $this->covered($source);
        $this->assertTrue($came || $covered->state !== Covered::WHOLE, 'سُئل المتجرُ '.count($this->wanted).' مرّة في ثلاثة أيام، ويُقال إنّه قُرئ كاملاً حتى '.$covered->to?->toDateString().'، وحالُه '.$this->healthOf($source)->state);
    }
}
