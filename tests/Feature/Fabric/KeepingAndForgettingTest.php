<?php

namespace Tests\Feature\Fabric;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Fabric\Contracts\HoldsFacts;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\SaysHowLongToKeep;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Keep\Clearing;
use App\Support\Fabric\Keep\Forget;
use App\Support\Fabric\Keep\Retention;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FabricWorld;
use Tests\TestCase;

/**
 * ما قاله مصدرٌ يبقى حتى يختار المالكُ غيرَ ذلك، وما تقوم عليه حالةٌ أو قاعدةٌ أطولُ يبقى على كلِّ حال.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Fabric/KeepingAndForgettingTest.php و`WhoChoosesHowLongTest`.
 * وليس هنا اختبارُ الفترة المقفلة: قفلُ دفاتر Hub (`finance.closed_through`) لقيوده هو، ولا قيدَ منها يقوم على حقيقةِ مصدر.
 */
class KeepingAndForgettingTest extends TestCase
{
    use FabricWorld;

    protected function setUp(): void
    {
        parent::setUp();
        // الرابعُ من يوليو: وقبله بمئة يومٍ السادسُ والعشرون من مارس
        $this->travelTo('2026-07-04 09:00:00');
        $this->openTheFabric();
        foreach ([$this->shop, $this->strange] as $source) {
            $this->takeIn($source, 'orders', [
                $this->orderOf('old', '2026-03-25'), $this->orderOf('old', '2026-03-25', 'shipped'), $this->orderOf('last', '2026-03-26'), $this->orderOf('new', '2026-07-01'),
            ], Taking::FULL);
        }
    }

    private function orderOf(string $key, string $day, string $state = 'placed'): Row
    {
        return $this->order($key, $day . ($state === 'placed' ? 'T10:00:00Z' : 'T11:00:00Z'), ['placed_at' => $day . 'T09:00:00Z', 'state' => $state]);
    }

    private function choose(string $dataset, ?int $days, ?User $by = null, ?Company $of = null): void
    {
        $this->app->make(Retention::class)->choose((string) ($of ?? $this->ours)->id, $dataset, $days, 'اتّفقنا مع المدقّق', $by ?? $this->owner);
    }

    /** @return list<string> */
    private function kept(ConnectSource $source, string $dataset = 'orders'): array
    {
        return DB::table('fabric_' . $dataset)->where('company_id', $source->company_id)->where('connect_source_id', $source->id)->orderBy('id')->pluck('key')->all();
    }

    private function cleared(): AuditEntry
    {
        return AuditEntry::query()->where('action', Clearing::AUDIT_ACTION)->sole();
    }

    public function test_without_a_choice_nothing_goes_and_with_one_what_is_past_it_goes_whole_and_is_written_down(): void
    {
        $this->artisan('hub:fabric-clear')->assertExitCode(0);
        $this->assertSame(['old', 'last', 'new'], $this->kept($this->shop));

        $this->choose('orders', 100);
        $this->artisan('hub:fabric-clear')->assertExitCode(0);

        $this->assertSame(['last', 'new'], $this->kept($this->shop));
        $this->assertSame(['old', 'last', 'new'], $this->kept($this->strange), 'اختيارُ شركةٍ لا يمسّ أخرى');
        $this->assertSame(2, DB::table('fabric_order_lines')->where('company_id', $this->ours->id)->count());
        $this->assertSame(3, DB::table('fabric_order_lines')->where('company_id', $this->theirs->id)->count());
        $this->assertSame(['last', 'new'], DB::table('fabric_records')->where('company_id', $this->ours->id)->orderBy('id')->pluck('key')->all());
        $entry = $this->cleared();
        $this->assertSame((string) $this->ours->id, $entry->record_id);
        foreach (['dataset' => 'orders', 'before' => '2026-03-26', 'days' => 100, 'whose' => 'company', 'rule' => 1, 'held_by' => [], 'facts' => 1, 'records' => 2, 'held' => 0] as $what => $is) $this->assertSame($is, $entry->after[$what], $what);

        // قُرئ ثانيةً من مصدره: لا يعود ليلةً
        $this->assertSame(['past_keeping'], array_column($this->takeIn($this->shop, 'orders', $this->orderOf('old', '2026-03-25'))->refused, 'why'));
    }

    public function test_while_it_is_off_for_a_company_every_record_waits(): void
    {
        $this->choose('orders', 100);
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'إيقاف');
        $this->artisan('hub:fabric-clear')->assertExitCode(0);
        $this->artisan('hub:fabric-clear', ['--company' => $this->ours->id])->assertExitCode(0);
        $this->assertSame([], $this->app->make(Clearing::class)->clear((string) $this->ours->id));
        $this->assertSame(['old', 'last', 'new'], $this->kept($this->shop));

        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, true, 'عودة');
        $this->artisan('hub:fabric-clear', ['--company' => $this->theirs->id])->assertExitCode(0);
        $this->assertCount(3, $this->kept($this->shop));
        $this->artisan('hub:fabric-clear')->assertExitCode(0);
        $this->assertSame(['last', 'new'], $this->kept($this->shop));
    }

    /** لا يُجدوَل ما لم يختر المالكُ مدّة، ولا والقدرةُ مطفأة */
    public function test_the_night_job_runs_only_where_something_was_chosen(): void
    {
        $job = collect($this->app->make(Schedule::class)->events())->sole(fn ($e) => str_contains((string) $e->command, 'hub:fabric-clear'));
        $this->assertFalse($job->filtersPass($this->app));
        $this->choose('orders', 100);
        $this->assertTrue($job->filtersPass($this->app));
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'إيقاف');
        $this->assertFalse($job->filtersPass($this->app));
    }

    public function test_the_longest_rule_holds_and_what_something_rests_on_stays(): void
    {
        $this->app->bind('test.law', static fn (): SaysHowLongToKeep => new class implements SaysHowLongToKeep
        {
            public function whose(): string
            {
                return 'invented_law';
            }

            public function days(string $company, string $dataset): ?int
            {
                return $dataset === 'orders' ? 101 : null;
            }
        });
        $this->app->tag(['test.law'], 'fabric.keeps');
        $this->choose('orders', 40);
        $limit = $this->app->make(Retention::class)->limit((string) $this->ours->id, 'orders');
        $this->assertSame([101, 'invented_law', 40], [$limit->days, $limit->whose, $limit->own]);
        $this->artisan('hub:fabric-clear')->assertExitCode(0);
        $this->assertSame(['old', 'last', 'new'], $this->kept($this->shop));

        // بعد ثلاثة أيّامٍ تأذن القاعدةُ باثنين، وعلى أحدهما حالةٌ مفتوحة
        $this->travelTo('2026-07-07 09:00:00');
        $this->app->bind('test.case', static fn (): HoldsFacts => new class implements HoldsFacts
        {
            public function why(): string
            {
                return 'open_case';
            }

            public function among(string $company, string $dataset, array $facts): array
            {
                return array_column(array_filter($facts, static fn (array $fact): bool => $fact['key'] === 'old'), 'id');
            }
        });
        $this->app->tag(['test.case'], 'fabric.holds');
        $this->artisan('hub:fabric-clear')->assertExitCode(0);
        $this->assertSame(['old', 'new'], $this->kept($this->shop));
        $this->assertSame(1, $this->cleared()->after['held_by']['open_case']);
        $this->assertCount(2, $this->states($this->shop, 'orders', 'old'), 'بكلِّ حالاته');
    }

    public function test_a_thing_that_stands_stays_however_old_and_only_states_nobody_can_ask_for_go(): void
    {
        $price = static fn (string $at, string $price): Row => new Row('v1', CarbonImmutable::parse($at), ['product_key' => 'p', 'state' => 'live', 'price' => $price]);
        $this->takeIn($this->shop, 'listings', [$price('2026-01-01T10:00:00Z', '1'), $price('2026-02-01T10:00:00Z', '2'), $price('2026-06-01T10:00:00Z', '3')]);
        $this->takeIn($this->shop, 'listings', [new Row('v2', CarbonImmutable::parse('2026-01-01T10:00:00Z'), ['product_key' => 'p', 'state' => 'live']), $this->gone('v2', '2026-02-01T10:00:00Z'), $this->gone('never', '2026-02-01T10:00:00Z')]);
        $this->choose('listings', 100);
        $this->artisan('hub:fabric-clear')->assertExitCode(0);

        $this->assertSame(['v1'], $this->kept($this->shop, 'listings'));
        // سعرُ فبراير كان القائمَ حين بدأ أوّلُ يومٍ يُحفظ
        $this->assertSame([[2, false], [3, true]], $this->states($this->shop, 'listings', 'v1'));
        $this->assertSame([], $this->states($this->shop, 'listings', 'v2'));
        $this->assertSame([], $this->states($this->shop, 'listings', 'never'));
        // ما زال مصدرُه يقوله بلحظةٍ قديمة، فيدخل
        $this->assertSame([], $this->takeIn($this->shop, 'listings', new Row('v3', CarbonImmutable::parse('2025-01-01T10:00:00Z'), ['product_key' => 'p', 'state' => 'live']))->refused);
    }

    public function test_how_long_is_the_owners_choice_and_each_choice_is_kept(): void
    {
        $this->choose('orders', 100);
        $this->choose('orders', null);
        $this->assertSame([[1, 100], [2, null]], DB::table('fabric_keep_rules')->where('company_id', $this->ours->id)->orderBy('version')->get()->map(static fn (object $rule): array => [(int) $rule->version, $rule->days === null ? null : (int) $rule->days])->all());
        $this->artisan('hub:fabric-clear')->assertExitCode(0);
        $this->assertCount(3, $this->kept($this->shop));
        $chosen = AuditEntry::query()->where('action', Retention::AUDIT_ACTION)->get()->sortBy(fn ($e) => $e->after['version'])->values();
        $this->assertSame([[null, 100], [100, null]], $chosen->map(fn ($e) => [$e->before['days'], $e->after['days']])->all());

        $keep = $this->app->make(Retention::class);
        $forget = $this->app->make(Forget::class);
        [$id, $none] = [(string) $this->ours->id, (string) $this->shop->id];
        foreach ([
            [422, fn () => $keep->choose($id, 'orders', 5, 'قريباً', $this->owner)], [422, fn () => $keep->choose($id, 'orders', 100, '  ', $this->owner)],
            [404, fn () => $keep->choose($id, 'nothing', 100, 'لأن', $this->owner)], [404, fn () => $keep->choose($none, 'orders', 100, 'لأن', $this->owner)],
            [403, fn () => $keep->choose($id, 'orders', 100, 'لأن', $this->employee)], [403, fn () => $forget->person($id, 'email', 'a@mail.example', $this->employee)],
            [404, fn () => $forget->person($none, 'email', 'a@mail.example', $this->owner)], [404, fn () => $forget->person($id, 'name', 'someone', $this->owner)],
        ] as $nth => [$code, $do]) {
            try {
                $do();
                $this->fail("مرّ ما يجب أن يُرَدّ ({$nth})");
            } catch (HttpException $e) {
                $this->assertSame($code, $e->getStatusCode(), (string) $nth);
            }
        }
        $this->assertSame(2, DB::table('fabric_keep_rules')->count());
    }

    public function test_somebody_who_asks_to_be_forgotten_is_nobody_everywhere_in_that_company_and_stays_so(): void
    {
        $mail = 'someone@mail.example';
        $of = fn (string $key, string $who, string $state = 'placed'): Row => new Row($key, CarbonImmutable::parse($state === 'placed' ? '2026-07-01T10:00:00Z' : '2026-07-02T10:00:00Z'), ['placed_at' => '2026-07-01T09:00:00Z', 'state' => $state, 'total' => '5', 'customer' => $who]);
        [$them, $another] = [$this->customer($mail), $this->customer('another@mail.example')];
        foreach ([$this->shop, $this->other] as $shop) {
            $this->takeIn($shop, 'orders', [$of('a', $them), $of('a', $them, 'shipped'), $of('b', $another), $of('c', $them), $this->gone('c', '2026-07-03T10:00:00Z')]);
        }
        $this->takeIn($this->strange, 'orders', $of('a', $this->customer($mail, $this->theirs)));
        $met = $this->app->make(Forget::class)->person((string) $this->ours->id, 'email', ' SomeOne@mail.example', $this->owner);
        $this->assertSame(12, $met, 'حقيقتان وأربعُ حالاتٍ في كلٍّ من المتجرين');

        $all = json_encode(array_map(static fn (string $table): array => DB::table($table)->get()->all(), ['fabric_orders', 'fabric_records', 'audits']), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($them, $all);
        $this->assertStringNotContainsString($mail, mb_strtolower($all));
        $this->assertStringContainsString($another, $all);
        $this->assertStringContainsString($this->customer($mail, $this->theirs), $all);
        $now = array_map(fn (ConnectSource $shop): string => $this->fact($shop, 'orders', 'a')->customer, [$this->shop, $this->other]);
        $this->assertSame($now[0], $now[1], 'ما زالت الأرقامُ تعرف أنّ عميلاً واحداً اشترى مرّتين');
        $this->assertSame('5.000000', $this->amount($this->fact($this->shop, 'orders', 'a')->total), 'والمبلغُ باقٍ');
        $this->assertSame(12, AuditEntry::query()->where('action', Forget::AUDIT_ACTION)->sole()->after['rows']);

        // يُقرأ المصدرُ ثانيةً ويقول ما قاله: لا يعود به أحد
        $this->assertTaken(['same' => 2], $this->takeIn($this->shop, 'orders', [$of('a', $them), $of('a', $them, 'shipped')]));
        $this->assertTaken(['changed' => 1], $this->takeIn($this->shop, 'orders', $of('c', $them), Taking::RECONCILE));
        $this->assertSame($now[0], $this->fact($this->shop, 'orders', 'c')->customer);
        // وطلبٌ جديدٌ عميلٌ جديد
        $this->takeIn($this->shop, 'orders', $of('d', $them));
        $this->assertSame($them, $this->fact($this->shop, 'orders', 'd')->customer);
    }

    /** ما دخل باقٍ والقدرةُ مطفأة، فمن طلب النسيانَ يُنسى */
    public function test_somebody_is_forgotten_although_it_is_off(): void
    {
        $this->takeIn($this->shop, 'orders', $this->order('1', values: ['customer' => $this->customer('someone@mail.example')]));
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'إيقاف');
        $this->assertSame(2, $this->app->make(Forget::class)->person((string) $this->ours->id, 'email', 'someone@mail.example', $this->owner));
    }

    public function test_a_customer_number_is_forgotten_in_every_shop_it_may_mean(): void
    {
        $row = $this->order('n', values: ['customer' => $this->customer('C-77')]);
        $this->takeIn($this->shop, 'orders', $row);
        $this->takeIn($this->other, 'orders', $row);
        $this->assertSame(4, $this->app->make(Forget::class)->person((string) $this->ours->id, 'number', 'c-77', $this->owner));
        $this->assertStringStartsWith('x', $this->fact($this->other, 'orders', 'n')->customer);
    }

    public function test_what_goes_on_stays_and_is_as_old_as_its_end(): void
    {
        $lasts = static fn (string $key, string $state, string $seen, array $more = []): Row => new Row($key, CarbonImmutable::parse($seen), ['state' => $state, 'price' => '9', 'started_at' => '2024-01-20T09:00:00Z', 'every' => 'month', ...$more]);
        $this->takeIn($this->shop, 'subscriptions', [
            $lasts('runs', 'active', '2024-02-01T10:00:00Z'),
            $lasts('ended lately', 'ended', '2026-01-20T10:00:00Z', ['ended_at' => '2026-01-20T10:00:00Z']),
            $lasts('ended long ago', 'ended', '2024-06-01T10:00:00Z', ['ended_at' => '2024-06-01T10:00:00Z']),
            $lasts('taken away', 'active', '2024-02-01T10:00:00Z'),
        ]);
        $this->takeIn($this->shop, 'subscriptions', $this->gone('taken away', '2024-03-01T10:00:00Z'));
        $this->choose('subscriptions', 365);
        $this->assertSame(2, $this->app->make(Clearing::class)->clear((string) $this->ours->id)['subscriptions']['facts']);
        $this->assertSame(['ended lately', 'runs'], DB::table('fabric_subscriptions')->where('company_id', $this->ours->id)->orderBy('key')->pluck('key')->all());

        // ما ذهب لا يعود، وما يدوم يدخل مهما قدُم بدؤه
        $taken = $this->takeIn($this->shop, 'subscriptions', [$lasts('ended long ago', 'ended', '2024-06-01T10:00:00Z', ['ended_at' => '2024-06-01T10:00:00Z']), $lasts('new here', 'active', '2026-03-01T10:00:00Z')]);
        $this->assertSame([1, [['key' => 'ended long ago', 'why' => 'past_keeping', 'field' => 'started_at']]], [$taken->fresh, $taken->refused]);
    }

    public function test_what_stands_goes_on_hearing_how_it_went(): void
    {
        $dispute = static fn (string $state, string $seen): Row => new Row('d', CarbonImmutable::parse($seen), ['state' => $state, 'amount' => '50', 'opened_at' => '2025-06-01T09:00:00Z']);
        $this->takeIn($this->shop, 'disputes', $dispute('open', '2025-06-01T10:00:00Z'));
        $this->takeIn($this->shop, 'orders', $this->orderOf('old', '2025-06-01'));
        $this->choose('disputes', 40);
        $this->choose('orders', 40);

        $this->assertSame([], $this->takeIn($this->shop, 'disputes', $dispute('lost', now()->toIso8601String()))->refused);
        $this->assertSame('lost', $this->fact($this->shop, 'disputes', 'd')->state);
        $this->assertSame([], $this->takeIn($this->shop, 'orders', $this->orderOf('old', '2025-06-01', 'delivered'))->refused);
        $this->assertSame('past_keeping', $this->takeIn($this->shop, 'orders', $this->orderOf('older', '2025-06-01'))->refused[0]['why']);
    }

    public function test_every_state_and_end_of_what_goes_on_is_one_of_its_dataset(): void
    {
        foreach (Datasets::all() as $set) {
            foreach ($set->goesOn === null ? [] : [$set->goesOn] as $its) {
                $this->assertSame([], array_diff($its->states, $set->fields[$its->field]->words), $set->key);
                foreach ($its->ends as $field) $this->assertContains($set->fields[$field]->type, ['moment', 'day']);
                $this->choose($set->key, 365);
            }
        }
        $this->assertSame([], $this->app->make(Clearing::class)->clear((string) $this->ours->id));
    }

    public function test_a_late_state_does_not_bring_back_whoever_was_forgotten_when_somebody_else_stands_there(): void
    {
        [$first, $second] = [$this->customer('ali@mail.example'), $this->customer('b@mail.example')];
        $this->takeIn($this->shop, 'orders', $this->order('1', '2026-03-02T10:00:00Z', ['customer' => $first]));
        $this->takeIn($this->shop, 'orders', $this->order('1', '2026-03-03T10:00:00Z', ['customer' => $second]));
        $this->app->make(Forget::class)->person((string) $this->ours->id, 'email', 'ali@mail.example', $this->owner);

        $this->assertTaken(['same' => 1], $this->takeIn($this->shop, 'orders', $this->order('1', '2026-03-02T10:00:00Z', ['customer' => $first])));
        $this->assertTaken(['older' => 1], $this->takeIn($this->shop, 'orders', $this->order('1', '2026-03-02T11:00:00Z', ['customer' => $first, 'state' => 'confirmed'])));
        $this->assertSame(0, DB::table('fabric_records')->where('company_id', $this->ours->id)->where(static fn ($its) => $its->where('person', $first)->orWhere('body', 'like', "%{$first}%"))->count());
        $this->assertSame($second, $this->fact($this->shop, 'orders', '1')->customer);
    }

    public function test_nobody_is_forgotten_by_a_dash(): void
    {
        foreach (['phone' => '--', 'email' => 'none', 'number' => '0', 'account' => 'n/a'] as $kind => $value) {
            try {
                $this->app->make(Forget::class)->person((string) $this->ours->id, $kind, $value, $this->owner);
                $this->fail("نُسي أحدٌ بـ{$value}");
            } catch (HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
        }
        $this->assertSame(0, AuditEntry::query()->where('action', Forget::AUDIT_ACTION)->count());
    }

    /** أكثرُ من شريحةٍ تذهب كلُّها، ومن انقطع يُكمل في المرّة التالية */
    public function test_more_than_one_slice_goes_and_a_stop_goes_on_next_time(): void
    {
        $this->takeIn($this->shop, 'orders', array_map(fn (int $nth): Row => $this->orderOf("s{$nth}", '2026-01-05'), range(1, 1100)));
        $this->choose('orders', 100);
        $clearing = $this->app->make(Clearing::class);
        $first = $clearing->clear((string) $this->ours->id, microtime(true) + 0.000001);
        $this->assertLessThan(1101, $first['orders']['facts'] ?? 0);
        $second = $clearing->clear((string) $this->ours->id)['orders'];
        $this->assertSame(1101, ($first['orders']['facts'] ?? 0) + $second['facts']);
        $this->assertSame(['last', 'new'], $this->kept($this->shop));
        $this->assertSame([2, 2], [DB::table('fabric_order_lines')->where('company_id', $this->ours->id)->count(), DB::table('fabric_records')->where('company_id', $this->ours->id)->count()]);
    }
}
