<?php

namespace Tests\Feature\Connect;

use App\Models\Company;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Life\SourceDesk;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\StreamDesk;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/**
 * ما قُرئ من متجرٍ يبقى للشركة التي قُرئ لها، ويُعدّ مرّةً واحدةً كلّما ذهب المتجرُ وعاد.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Connect/AStoreGivenAgainIsTheSameStoreTest.php
 */
class AStoreGivenAgainIsTheSameStoreTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use PlaysReadings;
    use RefreshDatabase;

    private ConnectSource $store;

    private ConnectStream $stream;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-05-20 09:00:00', 'UTC'));
        $this->openTheReadings();
        [, $this->store] = $this->connected($this->shape('shape_shop'), $this->ours);
        $this->theProviderGives(static fn (): array => [self::page([self::order('2001', '2026-05-10T10:00:00Z', '10', '2026-05-10T10:00:00Z')])]);
        $this->stream = $this->chosen($this->store);
        $this->reads($this->stream);
    }

    #[Test]
    public function given_back_and_given_again_it_goes_on_where_it_ended_and_each_order_is_counted_once(): void
    {
        app(SourceDesk::class)->takeBack($this->store, $this->owner);
        $again = $this->give($this->found(), $this->ours);

        self::assertSame((string) $this->store->id, (string) $again->id);
        self::assertSame([ConnectSource::GIVEN, null, null, null], [$again->state, $again->ended_at, $again->ended_by, $again->ended_why]);
        $stream = $this->now($this->stream);
        self::assertSame([true, '2026-05-20T09:00:00Z'], [$stream->is_on, $stream->mark_at?->toIso8601ZuluString()], 'يُقرأ من حيث انتهى');
        $this->reads($stream);
        $this->assertOnce();
        self::assertSame(1, ConnectSource::query()->where('source_key', $this->store->source_key)->where('state', '<>', ConnectSource::ENDED)->count());
    }

    #[Test]
    public function by_way_of_another_company_each_has_what_was_read_for_it_and_no_order_twice(): void
    {
        $there = $this->give($this->store, $this->ownBooks);
        self::assertSame(0, DB::table('fabric_orders')->where('company_id', $this->ownBooks->id)->count(), 'ما قُرئ لشركةٍ لا ينتقل مع المتجر');
        $this->reads($this->chosen($there));
        $again = $this->give($there, $this->ours);

        self::assertNotSame((string) $this->store->id, (string) $there->id);
        self::assertSame((string) $this->store->id, (string) $again->id);
        self::assertSame(ConnectSource::ENDED, $there->refresh()->state);
        $this->reads($this->now($this->stream));
        $this->assertOnce();
        self::assertSame(1, DB::table('fabric_orders')->where('company_id', $this->ownBooks->id)->count(), 'وما كان للأخرى يبقى عندها');
    }

    #[Test]
    public function given_again_with_days_told_in_another_zone_everything_is_read_once_more(): void
    {
        app(SourceDesk::class)->takeBack($this->store, $this->owner);
        $again = $this->give($this->found(), $this->ours, 'Europe/London');

        self::assertSame([(string) $this->store->id, 'Europe/London'], [(string) $again->id, $again->zone]);
        $stream = $this->now($this->stream);
        self::assertSame([false, null, null, []], [$stream->is_on, $stream->mark_at, $stream->whole_at, (array) $stream->covers], 'يختار أحدُهم ما يُقرأ، من أوّله');
        $this->reads($this->chosen($again));
        $this->assertOnce();
    }

    private function chosen(ConnectSource $source): ConnectStream
    {
        return app(StreamDesk::class)->choose($source, 'orders', true, 60, CarbonImmutable::parse('2026-04-01', 'UTC'), $this->owner);
    }

    private function reads(ConnectStream $stream): void
    {
        self::assertSame('whole', $this->carry(app(RunDesk::class)->ask($stream, Taking::INCREMENTAL))->state);
    }

    private function assertOnce(): void
    {
        $orders = DB::table('fabric_orders')->where('company_id', $this->ours->id)->where('gone_at', null)->get();
        self::assertSame(['10.000000'], $orders->map(static fn (object $one): string => self::amount($one->total))->all());
    }

    private function found(): ConnectSource
    {
        return ConnectSource::query()->where('state', ConnectSource::FOUND)->where('source_key', $this->store->source_key)->sole();
    }

    private function give(ConnectSource $source, Company $to, string $zone = 'Asia/Kuwait'): ConnectSource
    {
        return app(SourceDesk::class)->give($source, (string) $to->id, $zone, 'KWD', $this->owner);
    }
}
