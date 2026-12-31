<?php

namespace Tests\Feature\Review22;

use App\Models\Connect\ConnectRun;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\StreamDesk;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/** القراءةُ في مواعيدها */
class ReadingTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use PlaysReadings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-05-20 09:00:00', 'UTC'));
        $this->openTheReadings();
    }

    /** `Due::ask` يؤجّل `compare_at` سبعةَ أيّامٍ ثم يطلب المقارنة، و`RunDesk::begin` يعيد القراءةَ القائمةَ مكانَها */
    public function test_حانت_المقارنة_الاسبوعية_وقراءة_ما_مضى_قائمة_فتركت_اسبوعا_ولا_يقال(): void
    {
        [, $stream] = $this->readFrom($this->ours, as: ['next_at' => now(), 'compare_at' => now()->subMinute()]);
        $this->theProviderGives(fn () => [self::page([self::order('1', '2026-05-20T08:59:00Z')])]);
        app(RunDesk::class)->ask($stream, Taking::BACKFILL, new Span(CarbonImmutable::parse('2026-05-01', 'Asia/Kuwait'), CarbonImmutable::parse('2026-05-10', 'Asia/Kuwait')));

        for ($turn = 0; $turn < 12; $turn++) {
            $this->artisan('hub:connect');
            $this->travel(12)->hours();
        }
        $this->assertSame(0, ConnectRun::query()->where('mode', Taking::BACKFILL)->whereNotNull('live_lane')->count(), 'انتهت قراءةُ ما مضى من أوّل دقيقة');
        $this->assertGreaterThan(0, ConnectRun::query()->where('mode', Taking::RECONCILE)->count(), 'ستةُ أيّامٍ بلا مقارنة، وموعدُها '.$this->now($stream)->compare_at?->toDateString());
    }
}
