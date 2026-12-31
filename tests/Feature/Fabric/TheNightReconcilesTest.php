<?php

namespace Tests\Feature\Fabric;

use App\Models\Connect\ConnectSource;
use App\Models\Setting;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Reconcile\Reconciling;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** الأمرُ المجدول: أيّامُ الساعة، وأيّامُ الليلة وما لم يُغلق قبلها، ومن لا يعمل له، ومتى يقف */
class TheNightReconcilesTest extends TestCase
{
    use FabricWorld, MoneyOnItsWay, RefreshDatabase, ThingsOfTheWorld;

    private ConnectSource $gate;

    private ConnectSource $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-05-25 09:00:00');
        $this->openTheFabric();
        $this->gate = $this->sourceOf($this->ours, 'gate', ['kind' => 'payment_account', 'name' => 'بوابة الدفع']);
        $this->bank = $this->sourceOf($this->ours, 'bank', ['kind' => 'bank_account', 'name' => 'البنك']);
    }

    private function twiceCharged(ConnectSource $shop, ConnectSource $gate, string $key, string $day): void
    {
        $this->ordered($shop, $key, '40', $day);
        foreach (['a', 'b'] as $which) $this->charged($gate, "{$key}-{$which}", $day, '40', ['order_number' => $key]);
    }

    private function beat(string $job = 'fabric-reconcile'): string
    {
        return (string) (Setting::query()->where('key', "heartbeat.{$job}.meta")->sole()->value['result'] ?? '');
    }

    public function test_the_hour_looks_at_the_last_days_and_the_night_at_four_months_and_at_what_is_still_open(): void
    {
        $this->twiceCharged($this->shop, $this->gate, '1001', '2026-05-20');
        $this->twiceCharged($this->shop, $this->gate, '1002', '2026-04-10');
        $this->artisan('hub:fabric-reconcile', ['--new' => true])->expectsOutputToContain('فُتح 1')->assertExitCode(0);
        $this->assertSame(['order_payment 1001 | 40 - 80 | open: discrepancy'], $this->cases());
        $this->assertSame('ok', $this->beat('fabric-reconcile-new'));
        $this->artisan('hub:fabric-reconcile')->expectsOutputToContain('فُتح 1')->assertExitCode(0);
        $this->assertCount(2, $this->cases());

        // بعد نصف سنةٍ صُحّح ما لم يُغلق: يُنظر فيه مهما بعُد يومُه
        $this->travelTo('2026-11-25 09:00:00');
        $this->charged($this->gate, '1002-b', '2026-04-10', '40', ['order_number' => '1002', 'state' => 'voided', 'captured' => '0'], '2026-11-24T08:00:00Z');
        $this->artisan('hub:fabric-reconcile', ['--new' => true])->expectsOutputToContain('وسُوّي 0')->assertExitCode(0);
        $this->artisan('hub:fabric-reconcile')->expectsOutputToContain('وسُوّي 1')->assertExitCode(0);
        $this->assertSame(['order_payment 1001 | 40 - 80 | open: discrepancy', 'order_payment 1002 | 40 - 40 | settled: agreed'], $this->cases());
    }

    /** ما انتهى وقتُه يقف ويقول ذلك، وما بقي للمرّة التالية */
    public function test_it_stops_when_its_time_is_over_and_says_so(): void
    {
        $this->twiceCharged($this->shop, $this->gate, '1001', '2026-05-20');
        $done = $this->app->make(Reconciling::class)->last((string) $this->ours->id, 10, now()->toImmutable()->subSecond());
        $this->assertSame([false, 0, []], [$done->isWhole, $done->opened, $this->cases()]);
        $this->artisan('hub:fabric-reconcile', ['--new' => true])->assertExitCode(0);
        $this->assertCount(1, $this->cases());
    }

    public function test_it_runs_only_where_a_source_said_something_and_the_company_is_on(): void
    {
        $jobs = collect($this->app->make(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'hub:fabric-reconcile'))->values();
        $this->assertSame(['27 * * * *', '50 4 * * *'], $jobs->map(fn ($job) => $job->expression)->all());
        $runs = fn (): array => $jobs->map(fn ($job): bool => $job->filtersPass($this->app))->unique()->values()->all();
        $this->assertSame([[], [false]], [Reconciling::due(), $runs()]);
        $this->twiceCharged($this->shop, $this->gate, '1001', '2026-05-20');
        $this->assertSame([[(string) $this->ours->id], [true]], [Reconciling::due(), $runs()]);
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'إيقاف');
        $this->assertSame([[], [false]], [Reconciling::due(), $runs()]);
        $this->artisan('hub:fabric-reconcile', ['--company' => (string) $this->ours->id])->assertExitCode(0);
        $this->assertSame([], $this->cases());
    }

    public function test_one_company_that_fails_does_not_stop_the_other(): void
    {
        $theirGate = $this->sourceOf($this->theirs, 'gate', ['kind' => 'payment_account']);
        $this->twiceCharged($this->strange, $theirGate, '2002', '2026-05-20');
        $this->twiceCharged($this->shop, $this->gate, '1001', '2026-05-20');
        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'reconciliation_cases') && in_array((string) $this->ours->id, array_map(static fn ($one): string => is_scalar($one) ? (string) $one : '', $query->bindings), true)) throw new \RuntimeException('عطلٌ مصنوع');
        });
        $this->artisan('hub:fabric-reconcile', ['--new' => true])->assertExitCode(1);
        $this->assertSame('fail', $this->beat('fabric-reconcile-new'));
        $this->assertSame(1, DB::table('reconciliation_cases')->where('company_id', $this->theirs->id)->count());
    }
}
