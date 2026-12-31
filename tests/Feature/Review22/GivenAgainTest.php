<?php

namespace Tests\Feature\Review22;

use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Contracts\Page;
use App\Support\Connect\Contracts\Wanted;
use App\Support\Connect\Life\SourceDesk;
use App\Support\Connect\Runs\StreamDesk;
use App\Support\Fabric\Contracts\Covered;
use App\Support\Fabric\Contracts\Row;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/** مصدرٌ أُسند بمنطقةٍ أو عملةٍ خاطئة، فاستُرجع وأُسند ثانيةً بالصحيحة */
class GivenAgainTest extends TestCase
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

    /** متجرٌ لا يذكر عملةَ طلبه: تُؤخذ من مصدره. صفحتان، والثانيةُ تُطلب من مؤشّر الأولى */
    private function aShopOfTwoPages(): void
    {
        $order = static fn (string $key, ConnectSource $source): Row => new Row($key, CarbonImmutable::parse('2026-05-10T10:00:00Z'), ['number' => '#'.$key, 'placed_at' => CarbonImmutable::parse('2026-05-10 22:30:00', $source->zone), 'state' => 'placed', 'total' => '10']);
        $this->theProviderGives(static function (Wanted $wanted, ConnectSource $source) use ($order): Generator {
            if (! isset($wanted->cursor['at'])) yield new Page([$order('1', $source)], [], ['at' => 'b', 'from' => '2026-04-01T00:00:00Z', 'until' => '2026-05-20T09:00:00Z'], false);
            yield new Page([$order('2', $source)], [], null, true);
        });
    }

    private function chosen(ConnectSource $source): ConnectStream
    {
        return app(StreamDesk::class)->choose($source, 'orders', true, 60, CarbonImmutable::parse('2026-04-01', 'UTC'), $this->owner);
    }

    private function givenAgain(ConnectSource $store, string $zone): ConnectSource
    {
        app(SourceDesk::class)->takeBack($store, $this->owner);

        return app(SourceDesk::class)->give(ConnectSource::query()->where('state', ConnectSource::FOUND)->sole(), (string) $this->ours->id, $zone, null, $this->owner);
    }

    public function test_صحح_احدهم_منطقة_المتجر_والقراءة_في_منتصفها_فتبقى_صفحاتها_الاولى_بالمنطقة_الخاطئة_ويقال_قرئ_كله(): void
    {
        [, $store] = $this->connected($this->shape('shape_shop'), $this->ours);
        $this->aShopOfTwoPages();
        $this->chosen($store);
        $first = ConnectRun::query()->sole();
        $this->slice($first, pages: 1);

        // أدخل «الكويت» وهو في لندن: استرجعه وأسنده بالصحيحة في الدقيقة نفسِها، واختار ما يُقرأ
        $again = $this->givenAgain($store, 'Europe/London');
        $this->chosen($again);
        foreach (ConnectRun::query()->where('live_lane', '<>', null)->get() as $run) $this->carry($run);

        $placed = DB::table('fabric_orders')->where('connect_source_id', $again->id)->orderBy('key')->pluck('placed_at', 'key')->map(static fn (string $at): string => substr($at, 0, 16))->all();
        $this->assertSame(Covered::WHOLE, $this->covered($again)->state);
        $this->assertSame(['1' => '2026-05-10 21:30', '2' => '2026-05-10 21:30'], $placed, 'الطلبُ الأوّلُ بقي بساعة الكويت');
    }

    public function test_متجر_اعيد_اسناده_بمنطقة_اخرى_يقرا_منه_قبل_ان_يختار_احد_ما_يقرا(): void
    {
        [, $store] = $this->connected($this->shape('shape_shop'), $this->ours);
        $this->aShopOfTwoPages();
        $this->chosen($store);
        $this->slice(ConnectRun::query()->sole(), pages: 1);
        $again = $this->givenAgain($store, 'Europe/London');
        $asked = count($this->wanted);

        $this->artisan('hub:connect')->assertSuccessful();

        $this->assertFalse((bool) ConnectStream::query()->where('connect_source_id', $again->id)->value('is_on'));
        $this->assertCount($asked, $this->wanted, 'لا شيءَ مختارٌ من هذا المصدر، وسُئل المتجرُ ودخلت صفوفُه');
    }

    public function test_عملة_كتبت_خطا_لمصدر_لا_يذكرها_مزوده_لا_تصحح_ولو_استرجع_واسند_من_جديد(): void
    {
        [$account] = $this->connected($this->shape('shape_shop'), $this->ours);
        ConnectSource::query()->delete();
        $found = $this->giveSource($account, $this->ours, as: ['state' => ConnectSource::FOUND, 'currency' => null]);
        $given = app(SourceDesk::class)->give($found, (string) $this->ours->id, 'Asia/Kuwait', 'USD', $this->owner);

        app(SourceDesk::class)->takeBack($given, $this->owner);
        $again = app(SourceDesk::class)->give(ConnectSource::query()->where('state', ConnectSource::FOUND)->sole(), (string) $this->ours->id, 'Asia/Kuwait', 'KWD', $this->owner);

        $this->assertSame('KWD', $again->currency, 'كتب الشخصُ الصحيحة ولم يُقل له إنّها أُهملت');
    }
}
