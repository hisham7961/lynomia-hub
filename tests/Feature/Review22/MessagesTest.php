<?php

namespace Tests\Feature\Review22;

use App\Models\Connect\ConnectStream;
use App\Models\Connect\ConnectHook;
use App\Support\Connect\Contracts\Wanted;
use App\Support\Connect\Hooks\Silence;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\KnocksWithMessages;
use Tests\TestCase;

/** رسائلُ المزوّدين */
class MessagesTest extends TestCase
{
    use KnocksWithMessages;
    use RefreshDatabase;

    private array $shop = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheDoors();
        $this->travelTo(CarbonImmutable::parse('2026-05-20 09:00:00', 'UTC'));
        $this->theProviderGives(fn (Wanted $wanted): iterable => [self::page($wanted->key !== null ? [$this->shop[$wanted->key]] : array_values($this->shop))]);
    }

    /** أُطفئت القدرةُ فرددنا نحن رسائلَ المتجر، ثم شُغّلت: أوّلُ قراءةٍ فيها جديدٌ تُنبّه المدير أن يفحص المتجر */
    public function test_اطفئت_القراءة_ثم_شغلت_فيقال_توقفت_رسائل_المتجر_وهو_طرق_ورددناه_نحن(): void
    {
        [$source, $door, $secret] = $this->doorOf($this->ours);
        $stream = ConnectStream::query()->where('connect_source_id', $source->id)->sole();
        $read = fn () => $this->carry(app(RunDesk::class)->ask($stream->refresh(), Taking::INCREMENTAL));
        $this->travel(1)->minutes();
        $this->shop = ['1' => self::order('1', now()->toIso8601ZuluString(), placedAt: now()->toIso8601ZuluString())];
        $this->knock($door, $secret, '{"id":1}')->assertOk();
        $this->travel(30)->minutes();
        $read();

        $this->turn($this->ours, false);
        $this->travel(5)->hours();
        $this->shop = ['2' => self::order('2', now()->toIso8601ZuluString(), placedAt: now()->toIso8601ZuluString())];
        $this->knock($door, $secret, '{"id":2}', ['X-Shop-Message' => 'm-2'])->assertNotFound();
        $this->travel(4)->hours();
        $this->turn($this->ours, true);
        $read();

        $this->assertCount(0, app(Silence::class)->among(ConnectHook::query()->get()), 'المتجرُ أرسل، ونحن من ردّه: يُقال «تأكد أن العنوان ما زال مضافاً عند المزود»');
    }
}
