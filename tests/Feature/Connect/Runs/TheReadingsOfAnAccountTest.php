<?php

namespace Tests\Feature\Connect\Runs;

use App\Models\Company;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectBudget;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectSpending;
use App\Models\Connect\ConnectStream;
use App\Models\User;
use App\Support\Connect\Life\Budgets;
use App\Support\Connect\Life\EndingRights;
use App\Support\Connect\Life\NotSo;
use App\Support\Connect\Life\SourceDesk;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Runs\AccountState;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\Shift;
use App\Support\Fabric\Contracts\Covered;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\LivesWithAnAccount;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/**
 * ما يصير إليه حسابٌ وقراءاتُه جارية: حقٌّ انتهى بين صفحتين، ومفتاحٌ بُدّل والجوابُ في الطريق، وحسابٌ تُرك، ومتجرٌ رُبط
 * من جديد، ومبلغٌ نفد.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Life/{ARightThatEndsAndComesBack,AnAccountIsLeft,OneThingIsReadOnce,WhatAskingMayCost}Test.php
 */
class TheReadingsOfAnAccountTest extends TestCase
{
    use LivesWithAnAccount;
    use PlaysReadings;
    use RefreshDatabase;

    private const FOLDER = 'tests/Fixtures/connect/_shape/shape_shop';

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheLife();
    }

    #[Test]
    public function a_token_that_ends_between_two_pages_stops_all_of_it_and_a_new_one_restores_it_without_doubles(): void
    {
        [$account, $source, $stream] = $this->shopThatIsRead();
        $isOver = true;
        $of = static fn (int $page): \Closure => static fn () => self::fromFile(base_path(self::FOLDER), 'orders', $page);
        $gone = static fn () => Http::response(['errors' => ['code' => 'token_revoked']]);
        $this->provider($this->shape('shape_shop'), ['orders' => [$of(1), static function () use (&$isOver, $gone, $of) {
            return $isOver ? $gone() : $of(1)();
        }, $of(2)]]);
        $run = $this->readsNow($stream);
        self::assertSame([ConnectRun::STOPPED, 'state_needs_authority', 1], [$run->state, $run->why, $run->pages]);
        $before = $this->orders();
        self::assertGreaterThan(0, $before);

        // من يسأل بعده يجد النهايةَ نفسَها ولا يقولها ثانية
        $this->minute();
        $this->minute();
        app(EndingRights::class)->work();
        self::assertSame([ConnectAccount::NEEDS_AUTHORITY, 'authority_ended'], [$this->again($account)->state, $this->again($account)->state_why]);
        self::assertSame(1, array_count_values($this->linesOf($account))['right_ended']);

        // لا يقال إنّ المتجر متوقف، ولا إنّه لم يُبع شيء: يقال إلى أين قُرئ
        self::assertNotSame(Covered::WHOLE, $this->covered($source)->state);
        self::assertSame(AccountState::FAILING, $this->healthOf($account)->state);
        $this->travel(26)->hours();
        self::assertNotSame(Covered::WHOLE, $this->covered($source)->state);

        // الحقُّ الجديدُ يُنظر فيه ويُجرَّب، ويُقرأ الحسابُ كما كان
        $isOver = false;
        $told = $this->moves()->renew($this->again($account), ['token' => self::NEW_KEY], null, $this->lock($account), $this->owner);
        self::assertSame([null, ConnectAccount::ACTIVE], [$told['stopped'], $told['account']->state]);
        self::assertSame(1, array_count_values($this->linesOf($account))['right_renewed']);

        $this->minute();
        self::assertSame(ConnectRun::WHOLE, $this->carry($run)->state);
        self::assertGreaterThan($before, $this->orders());
        self::assertSame($this->orders(), $this->orders(isDistinct: true));
        $this->readsNow($stream);
        self::assertSame($this->orders(), $this->orders(isDistinct: true), 'قُرئ مرّةً أخرى ولا شيءَ فيه مرّتين');
    }

    /** ما زال ينتظر جواباً بالمفتاح القديم وشخصٌ يضع غيرَه مكانَه */
    #[Test]
    public function what_is_said_of_a_key_that_was_replaced_meanwhile_ends_nothing_and_the_reading_goes_on_with_the_new_one(): void
    {
        [$account, , $stream] = $this->shopThatIsRead();
        $keys = [];
        $this->provider($this->shape('shape_shop'), ['orders' => [function (Request $request) use (&$keys, $account) {
            $keys[] = $request->header('X-Shop-Token')[0];

            if (count($keys) === 1) {
                self::assertSame(ConnectAccount::ACTIVE, $this->moves()->rotate($this->again($account), ['token' => self::NEW_KEY], null, $this->lock($account), $this->owner)['account']->state);

                return Http::response(['errors' => ['code' => 'token_revoked']]);
            }

            return self::fromFile(base_path(self::FOLDER), 'orders', 2);
        }]]);
        $run = $this->readsNow($stream);
        self::assertSame(ConnectRun::WHOLE, $run->state);
        self::assertNotSame(self::NEW_KEY, $keys[0]);
        self::assertSame(self::NEW_KEY, last($keys));
        $now = $this->again($account);
        self::assertSame([ConnectAccount::ACTIVE, null, null], [$now->state, $now->failing_since, $now->failing_why]);
        self::assertNotContains('right_ended', $this->linesOf($account));
    }

    #[Test]
    public function four_hundred_readings_in_the_line_end_at_once_and_none_of_them_asks_anything(): void
    {
        [$account, $source, $stream] = $this->shopThatIsRead();
        $this->provider($this->shape('shape_shop'));
        $this->readsNow($stream);
        $read = $this->orders();
        $streams = [$stream];
        // لا يُقرأ من نوعٍ واحدٍ في مسارٍ إلا قراءةٌ واحدة، فالأنواعُ كثيرة
        for ($nth = 1; $nth < 200; $nth++) $streams[] = $this->streamOf($this->giveSource($account, $this->ours, key: "more-{$nth}"), as: ['mark_at' => null]);

        $rows = [];
        foreach ($streams as $one) {
            foreach ([ConnectRun::NEWS => 'incremental', ConnectRun::PAST => 'backfill'] as $lane => $mode) {
                $rows[] = ['id' => (string) Str::uuid7(), 'company_id' => $one->company_id, 'connect_source_id' => $one->connect_source_id, 'connect_stream_id' => $one->id, 'connect_account_id' => $account->id,
                    'lane' => $lane, 'live_lane' => $lane, 'mode' => $mode, 'manifest_version' => 1, 'state' => ConnectRun::QUEUED, 'due_at' => now(), 'read_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                    'since_at' => $mode === 'backfill' ? null : now()->subHour(), 'from_day' => $mode === 'backfill' ? '2026-11-01' : null, 'to_day' => $mode === 'backfill' ? '2026-11-30' : null];
            }
        }
        foreach (array_chunk($rows, 50) as $some) DB::table('connect_runs')->insert($some);
        // وواحدةٌ منها يحملها أحدٌ في هذه اللحظة
        ConnectRun::query()->where('state', ConnectRun::QUEUED)->orderBy('id')->firstOrFail()->update(['state' => ConnectRun::RUNNING, 'lease' => (string) Str::uuid(), 'lease_until' => now()->addMinutes(4), 'began_at' => now()]);
        self::assertSame(400, ConnectRun::query()->whereIn('state', ConnectRun::LIVE)->count());

        $asked = count($this->sent);
        DB::enableQueryLog();
        $this->moves()->disconnect($this->again($account), 'أُغلق المتجر', $this->lock($account), $this->owner);
        self::assertLessThan(200, count(DB::getQueryLog()), 'ينتهي الصفُّ كلُّه معاً لا واحداً واحداً');
        DB::disableQueryLog();

        self::assertSame(0, ConnectRun::query()->whereIn('state', ConnectRun::LIVE)->count());
        $over = ConnectRun::query()->where('why', 'account_is_over')->get();
        self::assertCount(400, $over);
        foreach ($over->take(20) as $run) self::assertNull($this->slice($run));

        $this->travel(2)->days();
        self::assertSame(0, app(Shift::class)->work(5)['slices']);
        self::assertSame([$asked, $read], [count($this->sent), $this->orders()]);
        self::assertSame(0, ConnectSource::query()->where('state', ConnectSource::GIVEN)->count());
        self::assertSame(ConnectSource::ENDED, $source->refresh()->state);
    }

    /** انتهى الحسابُ ورُبط المتجرُ من جديد: ما بيع فيه مرّةً واحدة، ويُقرأ بعده في الصفِّ نفسِه */
    #[Test]
    public function a_shop_that_is_connected_again_goes_on_where_it_ended_and_no_order_is_there_twice(): void
    {
        $shop = $this->oneEverywhere();
        [$account, $source, $stream] = $this->shopThatIsRead(manifest: $shop);
        $this->provider($shop, folder: base_path(self::FOLDER));
        $this->readsNow($stream);
        $before = $this->orders();
        self::assertGreaterThan(0, $before);
        $this->moves()->disconnect($this->again($account), 'يتولّاه شخصٌ آخر', $this->lock($account), $this->owner);

        $found = $this->found($shop, $this->ours);
        $given = $this->give($found, $this->ours);
        self::assertSame([(string) $source->id, ConnectSource::GIVEN, (string) $found->connect_account_id, null], [(string) $given->id, $given->state, (string) $given->connect_account_id, $given->ended_at]);
        self::assertSame(ConnectSource::ENDED, $found->refresh()->state);

        $this->now($stream)->update(['is_on' => true, 'on_since' => now()]);
        $this->provider($shop, folder: base_path(self::FOLDER));
        self::assertSame(ConnectRun::WHOLE, $this->readsNow($stream)->state);
        self::assertSame([$before, $before], [$this->orders(), $this->orders(isDistinct: true)]);
    }

    /** ما قرأته الشركةُ الأولى يبقى لها، وللتالية صفٌّ لها */
    #[Test]
    public function another_company_never_takes_up_what_was_read_for_the_first(): void
    {
        $shop = $this->oneEverywhere();
        [$account, $source, $stream] = $this->shopThatIsRead(manifest: $shop);
        $this->provider($shop, folder: base_path(self::FOLDER));
        $this->readsNow($stream);
        $this->moves()->disconnect($this->again($account), 'بيع المتجر', $this->lock($account), $this->owner);
        $theirs = $this->found($shop, $this->theirs);
        self::assertSame((string) $theirs->id, (string) $this->give($theirs, $this->theirs, $this->stranger)->id);
        self::assertSame([ConnectSource::ENDED, (string) $this->ours->id], [$source->refresh()->state, (string) $source->company_id]);
        self::assertSame([Covered::NOT_READ, 0], [$this->covered($theirs->refresh())->state, $this->orders($this->theirs)], 'ولا يقال لها إنّ شيئاً قُرئ');
    }

    #[Test]
    public function a_reading_that_costs_waits_for_a_sum_and_goes_on_at_the_page_it_could_not_pay_for(): void
    {
        $costly = $this->aNewerVersion(static function (array $told): array {
            $told['datasets']['orders']['costs'] = ['each' => ['amount' => '0.01', 'currency' => 'USD'], 'en' => 'Each question costs a cent.', 'ar' => 'كل سؤال يكلّف سنتاً.'];

            return $told;
        });
        [$account, , $stream] = $this->shopThatIsRead(manifest: $costly);
        $answers = fn () => $this->provider($costly, folder: base_path(self::FOLDER));
        $reads = function () use ($stream): array {
            $run = $this->readsNow($stream);

            return [$run->state, $run->why];
        };
        $answers();
        $waitsFor = fn (): array => [$this->healthOf($account)->why, $this->healthOf($account)->next];

        self::assertSame([[ConnectRun::STOPPED, 'costs_without_a_budget'], []], [$reads(), $this->sent]);
        self::assertSame(['costs_without_a_budget', 'set_budget'], $waitsFor(), 'لا ينفعه أن يُقرأ');
        $budgets = app(Budgets::class);
        $waits = $budgets->propose($this->again($account), '0.03', 'بطلبات هذا المتجر يُقرَّر ما يُشترى', $this->insider);
        self::assertSame([ConnectRun::STOPPED, 'costs_without_a_budget'], $reads(), 'ما ينتظر ليس مبلغاً');
        $budgets->decide($this->again($account), $waits->id, true, $this->owner);

        $this->travel(2)->hours();
        self::assertSame([ConnectRun::WHOLE, null], $reads());
        self::assertSame(2, ConnectSpending::query()->sole()->questions);
        $this->travel(2)->hours();
        $answers();
        self::assertSame([ConnectRun::STOPPED, 'costs_used_up'], $reads(), 'واحدٌ آخرُ يسع، والذي بعده لا');
        self::assertSame(['costs_used_up', 'set_budget'], $waitsFor());
        self::assertSame(3, ConnectSpending::query()->sole()->questions);

        $this->travelTo(CarbonImmutable::parse('2027-01-02 09:00:00', 'UTC'));
        self::assertSame([ConnectRun::WHOLE, null], $reads(), 'يمضي من الصفحة التي لم يسعها المبلغ');
        self::assertSame([3, 1], ConnectSpending::query()->orderBy('month')->pluck('questions')->all());
        self::assertSame(ConnectBudget::APPROVED, $waits->refresh()->state);
    }

    /** مهما قرأها من مرّة: يُؤخذ الصفُّ، وحالتُه مجهولة، والكلمةُ يراها من يصون الموصل */
    #[Test]
    public function a_word_nobody_described_is_told_with_the_reading_and_the_row_is_taken(): void
    {
        [$account, , $stream] = $this->shopThatIsRead();
        $page = json_decode((string) file_get_contents(base_path(self::FOLDER.'/orders-2.json')), true);
        $page['orders'][0]['state'] = 'on_hold';
        $this->provider($this->shape('shape_shop'), ['orders' => [Http::response($page)]]);
        $run = $this->readsNow($stream);
        self::assertSame([ConnectRun::WHOLE, 1, 'unknown'], [$run->state, $this->orders(), DB::table('fabric_orders')->where('company_id', $this->ours->id)->value('state')]);
        self::assertStringContainsString('on_hold', (string) json_encode($run->told['words'] ?? []));
        self::assertSame(ConnectAccount::ACTIVE, $this->again($account)->state);
    }

    /** يُطلب ما استجدّ ويُحمل إلى حيث لا يلزم أن يعود أحد. وما توقّف قبله يمضي أوّلاً */
    private function readsNow(ConnectStream $stream): ConnectRun
    {
        $this->minute();
        $waits = ConnectRun::query()->where('connect_stream_id', $stream->id)->whereIn('state', ConnectRun::LIVE)->first();

        return $this->carry($waits ?? app(RunDesk::class)->ask($this->now($stream), Taking::INCREMENTAL));
    }

    private function orders(?Company $company = null, bool $isDistinct = false): int
    {
        $rows = DB::table('fabric_orders')->where('company_id', ($company ?? $this->ours)->id);

        return $isDistinct ? $rows->distinct()->count('key') : $rows->count();
    }

    private function oneEverywhere(): Manifest
    {
        return $this->aNewerVersion(static function (array $told): array {
            $told['sources']['is_one_everywhere'] = true;

            return $told;
        });
    }

    /** المتجرُ كما وُجد في حسابٍ آخر ولم يُسنده أحدٌ بعد */
    private function found(Manifest $shop, Company $company): ConnectSource
    {
        [, $source] = $this->connected($shop, $company, key: '9001');
        $source->update(['state' => ConnectSource::FOUND, 'given_at' => null, 'given_by' => null]);

        return $source->refresh();
    }

    private function give(ConnectSource $source, Company $to, ?User $by = null): ConnectSource
    {
        try {
            return app(SourceDesk::class)->give($source, (string) $to->id, 'Asia/Kuwait', null, $by ?? $this->owner);
        } catch (NotSo $not) {
            self::fail(implode(' ', $not->problems));
        }
    }
}
