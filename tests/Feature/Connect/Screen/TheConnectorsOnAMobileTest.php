<?php

namespace Tests\Feature\Connect\Screen;

use App\Models\Connect\ConnectRefused;
use App\Models\Connect\ConnectStorage;
use App\Models\Role;
use App\Models\User;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\Stops;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Mobile\MobileOpenApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\LivesWithAnAccount;
use Tests\Concerns\PlaysReadings;
use Tests\Feature\Mobile\AssertsMobilePayload;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** «الموصلات» من الهاتف: حالُ الشاشة نفسُه وبابُها نفسُه، بلا سرٍّ ولا كتابة */
class TheConnectorsOnAMobileTest extends TestCase
{
    use AssertsMobilePayload;
    use InteractsWithMobileAuth;
    use LivesWithAnAccount;
    use PlaysReadings;
    use RefreshDatabase;

    private const AT = '/api/mobile/v1/ops/connect';

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheLife();
        $this->provider($this->shape('shape_shop'));
    }

    #[Test]
    public function what_is_read_and_how_it_is_comes_as_the_screen_says_it(): void
    {
        [$account, $source, $stream] = $this->shopThatIsRead();
        $this->carry(app(RunDesk::class)->ask($stream, Taking::INCREMENTAL));
        ConnectRefused::query()->create(['company_id' => $this->ours->id, 'connect_account_id' => $account->id, 'connect_source_id' => $source->id, 'dataset' => 'orders', 'key' => '7', 'why' => 'field_missing', 'field' => 'total', 'first_at' => now(), 'last_at' => now()]);
        ConnectStorage::query()->create(['company_id' => $this->ours->id, 'connect_account_id' => $account->id, 'host' => 'reports.example.com', 'state' => ConnectStorage::ASKED, 'seen_at' => now()]);
        $this->as($this->insider);

        $this->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.connect', true);
        $all = $this->getJson(self::AT)->assertOk()->assertJsonPath('data.reason', null)->json('data');
        self::assertSame([(string) $account->id, 'shape_shop', 'commerce', 'degraded', true], [$all['items'][0]['account_id'], $all['items'][0]['provider']['code'], $all['items'][0]['area']['code'], $all['items'][0]['state']['code'], $all['items'][0]['needs_somebody']]);
        self::assertSame([1, 1, []], [$all['waiting'], count($all['items']), $all['stops']]);
        self::assertNotNull($all['items'][0]['complete_until']);

        $one = $this->getJson(self::AT."/accounts/{$account->id}")->assertOk()->json('data');
        self::assertSame(['active', 'degraded', $source->id, 'معلومة لا غنى عنها غير مذكورة.', 1, true], [$one['state']['code'], $one['health']['state']['code'], $one['sources'][0]['id'], $one['refused'][0]['why'], $one['refused'][0]['count'], $one['rights'][0]['is_there']]);
        self::assertSame(['تكلفة البضاعة'], $one['gaps']);

        $its = $this->getJson(self::AT."/sources/{$source->id}")->assertOk()->json('data');
        $orders = collect($its['streams'])->firstWhere('dataset.code', 'orders');
        self::assertSame([true, 1, 'whole', 'whole', 1], [$orders['is_on'], $orders['covered']['kept_aside'], $orders['covered']['state']['code'], $its['runs'][0]['state']['code'], $its['refused_count']]);
        self::assertGreaterThan(0, $its['runs'][0]['fresh']);
        self::assertContains('كود الخصم', array_merge(...array_column($its['streams'], 'untold')));

        // ما يقرّره من يدير على الويب لا يُقال هنا: المخازنُ والخوادم، ولا شيءَ من السرّ
        foreach ([$all, $one, $its] as $told) {
            self::assertSame([], array_values(array_intersect($this->allKeysDeep($told), $this->forbiddenSecretKeys())));
            $said = (string) json_encode($told, JSON_UNESCAPED_UNICODE);
            foreach (['reports.example.com', 'shp_invented', ...DB::table('connect_secrets')->pluck('sealed')->all()] as $kept) self::assertStringNotContainsString($kept, $said);
        }
        // والدليل
        $catalogue = $this->getJson(self::AT.'/catalogue')->assertOk()->json('data.areas');
        self::assertGreaterThan(45, count(array_merge(...array_column($catalogue, 'items'))));
    }

    #[Test]
    public function what_was_stopped_is_told_and_why_everything_was_stopped_only_to_the_owner(): void
    {
        $this->shopThatIsRead();
        app(Stops::class)->stop((string) $this->ours->id, null, 'جرد المتجر', null, $this->insider);
        app(Stops::class)->stop(null, null, 'عطلٌ عندنا', null, $this->owner);
        $this->as($this->insider);
        $stops = $this->getJson(self::AT.'?company='.$this->ours->id)->assertOk()->json('data.stops');
        self::assertSame([[true, null, null], [false, 'جرد المتجر', $this->insider->name]], array_map(static fn (array $one): array => [$one['is_for_all'], $one['why'], $one['by']], $stops));
        $this->as($this->owner);
        self::assertSame('عطلٌ عندنا', $this->getJson(self::AT)->json('data.stops.0.why'));
    }

    #[Test]
    public function the_door_is_the_one_of_the_screen(): void
    {
        [$account, $source] = $this->shopThatIsRead();
        $all = ['', '/catalogue', "/accounts/{$account->id}", "/sources/{$source->id}"];

        // شركةٌ أخرى
        $this->as($this->stranger);
        self::assertSame([], $this->getJson(self::AT)->assertOk()->json('data.items'));
        foreach (['?company='.$this->ours->id, "/accounts/{$account->id}", "/sources/{$source->id}", '/accounts/nothing', '/sources/nothing'] as $path) $this->getJson(self::AT.$path)->assertNotFound();

        // دورٌ بلا الوحدة، ودورٌ محدودٌ بمشاريع
        $scoped = $this->personWith(['v' => 1, 'connect' => 1], [$this->ours]);
        $scoped->role->update(['scope' => 'proj']);
        foreach ([$this->personWith([], [$this->ours]), $scoped] as $who) {
            $this->as($who);
            foreach ($all as $path) $this->getJson(self::AT.$path)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
            $this->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.connect', false);
        }

        // حسابُ عميلٍ أُعطي دورُه المفتاح
        $role = Role::create(['name' => 'عميل مخترع', 'scope' => 'all', 'flags' => [], 'matrix' => ['apis' => ['v' => 1, 'connect' => 1]]]);
        $this->as(User::create(['name' => 'عميل مخترع', 'email' => 'client@example.test', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'account_type' => 'client', 'password_changed_at' => now(), 'companies' => [(string) $this->ours->id]]));
        foreach ($all as $path) $this->getJson(self::AT.$path)->assertNotFound();

        // قدرةٌ مطفأة: يُقال إنّها لم تُفعَّل، ولا يُقال «لا حقَّ لك»
        $this->turn($this->ours, false);
        $this->as($this->personWith(['v' => 1], [$this->ours]));
        $this->getJson(self::AT)->assertOk()->assertJsonPath('data.items', [])->assertJsonPath('data.companies', [])->assertJsonPath('data.reason.code', 'not_enabled');
        foreach (["/accounts/{$account->id}", "/sources/{$source->id}"] as $path) $this->getJson(self::AT.$path)->assertNotFound();
        $this->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.connect', false);
    }

    #[Test]
    public function every_way_is_described_and_none_of_them_writes(): void
    {
        $paths = MobileOpenApi::spec()['paths'];
        $ours = array_filter($paths, static fn (string $path): bool => str_contains($path, '/ops/connect'), ARRAY_FILTER_USE_KEY);
        self::assertCount(4, $ours);
        foreach ($ours as $path => $ways) self::assertSame(['get'], array_values(array_intersect(array_keys($ways), ['get', 'post', 'put', 'patch', 'delete'])), $path);
    }

    private function as(User $user): TestResponse|static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders($this->bearer($this->mobileLogin($user)['access_token']));
    }
}
