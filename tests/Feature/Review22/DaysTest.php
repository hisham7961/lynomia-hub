<?php

namespace Tests\Feature\Review22;

use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSecret;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\StreamDesk;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/** بياناتُ الموصلات نفسُها بالقارئ الحقيقيّ: أيُّ أيّامٍ وصفحاتٍ يقول إنّه قرأها */
class DaysTest extends TestCase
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
     * بيانُ شوبيفاي يقول بنفسه: «من دون read_all_orders لا تُقرأ إلا طلبات آخر 60 يوماً»، وما أُعطي محفوظٌ في
     * `connect_secrets.scopes`. ومع ذلك تقول صفحةُ المصدر «مكتمل من 2016»، فكلُّ شهرٍ أقدمَ من شهرين صفرٌ «مكتمل».
     */
    public function test_شوبيفاي_بلا_صلاحية_الطلبات_القديمة_يعطي_ستين_يوما_ويقال_مكتمل_من_عشر_سنين(): void
    {
        $shopify = Manifest::of(require resource_path('connect/shopify.php'));
        [, $source] = $this->connected($shopify, $this->ours);
        $this->provider($shopify);
        $stream = app(StreamDesk::class)->choose($source, 'orders', true, null, null, $this->owner);
        $run = $this->carry(ConnectRun::query()->where('connect_stream_id', $stream->id)->orderBy('id')->firstOrFail());
        $this->assertSame(ConnectRun::WHOLE, $run->state);
        $this->assertNotContains('read_all_orders', ConnectSecret::query()->whereNotNull('scopes')->firstOrFail()->scopes);

        $from = $this->covered($source)->from;
        $this->assertTrue($from !== null && $from->greaterThanOrEqualTo(now()->subDays(61)), 'يُقال مكتملٌ من '.($from?->toDateString() ?? 'أوّل ما عنده'));
    }

    /**
     * وثيقةُ GitHub عن الصفحات: من يسأل `/repos/octocat/Spoon-Knife/issues` يُعطى رابطَ التالية
     * `https://api.github.com/repositories/1300192/issues?page=2`. و`Pages::address` يطلب المسارَ نفسَه حرفاً.
     */
    public function test_جيت_هب_يقف_عند_اول_مئة_لان_رابط_الصفحة_الثانية_برقم_المستودع_لا_باسمه(): void
    {
        $github = Manifest::of(require resource_path('connect/github.php'));
        [, $source] = $this->connected($github, $this->ours, ['owner' => 'invented-company'], key: 'till');
        $folder = base_path('tests/Fixtures/connect/github');
        $page = static fn (int $n): array => (array) json_decode((string) file_get_contents("{$folder}/work_items-{$n}.json"), true);
        $next = '<https://api.github.com/repositories/1300192/issues?state=all&per_page=100&page=2>; rel="next", <https://api.github.com/repositories/1300192/issues?state=all&per_page=100&page=2>; rel="last"';
        $this->provider($github, ['work_items' => [Http::response($page(1), 200, ['Link' => $next]), Http::response($page(2))]]);

        $run = $this->carry(app(RunDesk::class)->ask($this->streamOf($source, 'work_items', ['mark_at' => now()->subDays(5)]), Taking::INCREMENTAL));
        $this->assertSame([ConnectRun::WHOLE, null, null], [$run->state, $run->why, $run->detail]);
    }
}
