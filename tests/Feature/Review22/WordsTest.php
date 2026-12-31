<?php

namespace Tests\Feature\Review22;

use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Runs\Rhythm;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/** ما يُقال لصاحب العمل على الشاشة */
class WordsTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use PlaysReadings;
    use RefreshDatabase;

    /** `Words::field()` يعيد اسمَ العمود حيث لا كلمةَ له، و`key` و`seen_at` ليسا حقلين في أيِّ نوع */
    public function test_صف_رد_لرقمه_او_لتاريخه_يقال_لصاحب_العمل_عنه_key_وseen_at(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-24 09:00:00', 'UTC'));
        $this->openTheReadings();
        [$source, $stream] = $this->readFrom($this->ours, as: ['mark_at' => now()->subDays(5)]);
        $row = json_decode((string) file_get_contents(base_path('tests/Fixtures/connect/_shape/shape_shop/orders-1.json')), true)['orders'][0];
        $this->provider(Manifest::of(require base_path('tests/Fixtures/connect/_shape/shape_shop.php')), ['orders' => [Http::response(['orders' => [['id' => null] + $row, ['updated_at' => '2027-12-24T09:00:00Z'] + $row]])]]);
        $run = $this->carry(app(RunDesk::class)->ask($stream, Taking::INCREMENTAL));
        $this->assertSame(2, $run->rows_refused);

        $page = (string) $this->actingAs($this->owner)->get(route('connect.source', $source->id))->assertOk()->getContent();
        preg_match_all('/\((key|seen_at)\)/', $page, $raw);
        $this->assertSame([], $raw[1]);
    }

    public function test_موعد_كل_ساعتين_يكتب_كل_ساعتان(): void
    {
        $this->assertSame('كل ساعتين', Rhythm::told(120));
    }
}
