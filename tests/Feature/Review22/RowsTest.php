<?php

namespace Tests\Feature\Review22;

use App\Models\Connect\ConnectRun;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\Datasets\Words;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/** ما يُكتب من صفّ المزوّد، بالقارئ الحقيقيّ */
class RowsTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use PlaysReadings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 09:00:00', 'UTC'));
        $this->openTheReadings();
    }

    /**
     * قراءةُ الأمس جاءت بالدولة وقراءةُ اليوم بلا دولةٍ في أيِّ صفّ: تُحفظ في `connect_runs.told.missing` ولا يقرؤها أحد.
     * وكان الأصلُ يقولها خبراً (`Ending::tellOfTheShape`، «A source answers in a new form»)، فلم تُنقل ولم يُذكر ذلك.
     */
    public function test_حقل_توقف_المزود_عن_ارساله_يسجل_ولا_يقال_لاحد_والحال_سليمة(): void
    {
        [$source, $stream] = $this->readFrom($this->ours, as: ['mark_at' => now()->subDays(5)]);
        $row = json_decode((string) file_get_contents(base_path('tests/Fixtures/connect/_shape/shape_shop/orders-1.json')), true)['orders'][0];
        $without = $row;
        unset($without['ship_to']['country']);
        $without['updated_at'] = '2026-12-24T09:30:00Z';
        $this->provider(Manifest::of(require base_path('tests/Fixtures/connect/_shape/shape_shop.php')), ['orders' => [Http::response(['orders' => [$row]]), Http::response(['orders' => [$without]])]]);
        $first = $this->carry(app(RunDesk::class)->ask($stream, Taking::INCREMENTAL));
        $this->assertSame([ConnectRun::WHOLE, []], [$first->state, $first->told['missing']]);

        $this->travel(1)->hours();
        $second = $this->carry(app(RunDesk::class)->ask($stream->refresh(), Taking::INCREMENTAL));
        $this->assertSame([ConnectRun::WHOLE, ['country']], [$second->state, $second->told['missing']]);

        $its = Words::field('country');
        $said = array_filter([route('connect.source', $source->id), route('connect.account', $source->connect_account_id), route('connect.index')], fn (string $page): bool => str_contains((string) $this->actingAs($this->owner)->get($page)->assertOk()->getContent(), $its));
        $this->assertNotSame([], $said, "لا تقول صفحةٌ إنّ «{$its}» لم يعد يصل، والقراءةُ «كاملة»");
    }
}
