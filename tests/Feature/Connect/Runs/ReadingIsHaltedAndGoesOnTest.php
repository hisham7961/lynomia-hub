<?php

namespace Tests\Feature\Connect\Runs;

use App\Models\AuditEntry;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectRefused;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\Fabric\FabricRecord;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\Wanted;
use App\Support\Connect\Runs\AccountState;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\RunRefused;
use App\Support\Connect\Runs\Shift;
use App\Support\Connect\Runs\Stops;
use App\Support\Connect\Runs\StreamDesk;
use App\Support\Fabric\Contracts\Covered;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/**
 * أوقفها شخص، أو أُطفئت القدرة، أو انتهى حقّ: لا يُسأل شيءٌ بعد ذلك، ولا يضيع شيء، وتمضي من حيث كانت.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Runs/ReadingIsHaltedAndGoesOnTest.php
 */
class ReadingIsHaltedAndGoesOnTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use PlaysReadings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00:00', 'UTC'));
        $this->openTheReadings();
    }

    #[Test]
    public function a_page_that_was_on_its_way_when_everything_was_stopped_is_not_taken_in_and_is_asked_for_again(): void
    {
        [$source, $stream] = $this->readFrom($this->ours);
        [, $other] = $this->readFrom($this->ownBooks);
        $stops = app(Stops::class);
        $stop = null;
        $this->theProviderGives(function (Wanted $wanted, ConnectSource $asked) use (&$stop, $stops, $source): Generator {
            if ($wanted->cursor === null && $asked->id === $source->id) {
                yield self::page([self::order('1', '2026-12-23T11:10:00Z')], false, ['at' => 'b']);
                $stop = $stops->stop((string) $this->ours->id, null, 'المتجر يُنقل', null, $this->insider);
            }

            yield self::page([self::order('2', '2026-12-23T11:20:00Z')]);
        });
        $run = $this->carry($this->ask($stream));

        self::assertSame([ConnectRun::STOPPED, 'stopped', 1, 'b'], [$run->state, $run->why, $run->pages, $run->cursor['at']]);
        self::assertSame(1, FabricRecord::query()->count());
        self::assertSame(Covered::HALTED, $this->covered($source)->state);
        self::assertSame([(string) $this->ours->id], $stops->among([(string) $this->ours->id, (string) $this->ownBooks->id]));
        self::assertSame(ConnectRun::WHOLE, $this->carry($this->ask($other))->state, 'والشركةُ الأخرى تُقرأ');

        // لا يبدأ شيء، لا بيدٍ ولا بالساعة، وليس الإيقافُ عيباً يُقال
        $this->travel(3)->hours();
        self::assertSame([0, 0], [$this->minute()['gone_on'], $this->minute()['late']]);
        $said = $this->isRefused('not_now', fn () => app(RunDesk::class)->ask($stream, Taking::INCREMENTAL, null, $this->insider));
        self::assertSame('القراءة موقوفة هنا.', $said->getMessage());

        $stops->lift($stop, 'نُقل', $this->insider);
        self::assertSame(1, $this->minute()['gone_on']);
        $run = $this->carry($run);
        self::assertSame([ConnectRun::WHOLE, 2, 2], [$run->state, $run->pages, $run->rows_fresh]);
        self::assertSame([Stops::AUDIT_STOP, Stops::AUDIT_GO_ON], AuditEntry::query()->whereIn('action', [Stops::AUDIT_STOP, Stops::AUDIT_GO_ON])->orderBy('id')->pluck('action')->all());
    }

    #[Test]
    public function a_stop_is_about_one_account_or_one_provider_or_everything_and_ends_by_itself_where_that_was_said(): void
    {
        [$source] = $this->readFrom($this->ours);
        [$ads] = $this->readFrom($this->ours, 'shape_ads', 'ad_days', key: 'act-1');
        [$others] = $this->readFrom($this->ownBooks);
        $stops = app(Stops::class);
        $ours = (string) $this->ours->id;
        $account = static fn (ConnectSource $one): ConnectAccount => ConnectAccount::query()->findOrFail($one->connect_account_id);
        $held = fn (): array => array_map(static fn (ConnectSource $one): bool => $stops->holds($account($one)), [$source, $ads, $others]);

        $one = $stops->stop($ours, $account($source), 'كثيرٌ في مرّة', CarbonImmutable::parse('2026-12-23 14:00:00', 'UTC'), $this->insider);
        self::assertSame([true, false, false], $held());
        self::assertSame($one->id, $stops->stop($ours, $account($source), 'ما زال كثيراً', CarbonImmutable::parse('2026-12-23 15:00:00', 'UTC'), $this->insider)->id);
        $this->travel(4)->hours();
        self::assertSame([false, false, false], $held());

        $stops->stop($ours, 'shape_ads', 'طلبه المزوّد', null, $this->insider);
        self::assertSame([false, true, false], $held());
        $shop = $stops->stop(null, 'shape_shop', 'عيبٌ في الموصل', null, $this->owner);
        self::assertSame([true, true, true], $held());
        $stops->lift($shop, null, $this->owner);
        self::assertSame([false, true, false], $held());
        $stops->stop(null, null, 'كلُّ شيء', null, $this->owner);
        self::assertSame([true, true, true], $held());
        self::assertCount(2, $stops->among([$ours, (string) $this->ownBooks->id]));
    }

    /** يقرّر ما يقوله بيانُ الموصل عن مجاله؛ وما لا يُعرف بيانُه لا يُسأل شيئاً */
    #[Test]
    public function a_stop_of_one_area_is_about_every_provider_of_it_and_no_other(): void
    {
        [$shop] = $this->readFrom($this->ours);
        [$ads] = $this->readFrom($this->ours, 'shape_ads', 'ad_days', key: 'act-1');
        [$others] = $this->readFrom($this->ownBooks);
        $held = static fn (): array => array_map(static fn (ConnectSource $one): bool => app(Stops::class)->holds(ConnectAccount::query()->findOrFail($one->connect_account_id)), [$shop, $ads, $others]);

        $stop = app(Stops::class)->stop((string) $this->ours->id, null, 'الميزانيّةُ غيرُ واضحة', null, $this->insider, 'marketing');
        self::assertSame(['area', 'marketing', null], [$stop->scope, $stop->area, $stop->provider]);
        self::assertSame([false, true, false], $held());

        ConnectAccount::query()->whereKey($shop->connect_account_id)->update(['manifest_version' => 99]);
        self::assertSame([true, true, false], $held());
        app(Stops::class)->lift($stop, 'وضحت', $this->insider);
        self::assertSame([false, false, false], $held());
    }

    #[Test]
    public function the_capability_turned_off_and_on_again_goes_on_where_it_was_and_what_came_meanwhile_is_read(): void
    {
        [$source, $stream] = $this->readFrom($this->ours);
        $this->theProviderGives(function (): Generator {
            if (count($this->wanted) === 1) {
                yield self::page([self::order('1', '2026-12-23T11:10:00Z')], false, ['at' => 'b']);
                $this->turn($this->ours, false);
            }

            yield self::page([self::order('2', '2026-12-23T11:20:00Z')]);
        });
        $run = $this->carry($this->ask($stream));
        self::assertSame([ConnectRun::STOPPED, 'off', 1], [$run->state, $run->why, FabricRecord::query()->count()]);

        // شركاتٌ أخرى مفعَّلة، وهذه لا يُطلب لها شيءٌ ولا يُسأل عنها مزوّد
        $this->travel(2)->days();
        self::assertSame(0, app(Shift::class)->work(5)['slices']);
        self::assertCount(1, $this->wanted);
        $this->turn($this->ours, true);
        self::assertSame(1, $this->minute()['gone_on']);
        self::assertSame(ConnectRun::WHOLE, $this->carry($run)->state);
        self::assertSame('2026-12-23T12:00:00Z', $this->now($stream)->mark_at?->toIso8601ZuluString(), 'إلى حيث بدأت تلك القراءة، لا أبعد');
        $this->carry($this->ask($stream));
        self::assertSame([Covered::WHOLE, []], [$this->covered($source)->state, $this->covered($source)->holes]);
    }

    #[Test]
    public function what_a_person_halted_only_a_person_lets_go_on(): void
    {
        [, $stream] = $this->readFrom($this->ours);
        $this->theProviderGives(static fn (): array => [self::page([])]);
        $desk = app(RunDesk::class);
        $run = $desk->stop($this->ask($stream), $this->insider);

        self::assertNull($this->slice($run));
        $this->travel(2)->hours();
        self::assertSame(0, $this->minute()['gone_on']);
        self::assertSame([ConnectRun::STOPPED, RunDesk::BY_A_PERSON], [$this->now($run)->state, $this->now($run)->why]);
        self::assertSame(ConnectRun::WHOLE, $this->carry($desk->goOn($run, $this->insider))->state);
        $this->isRefused('it_is_over', fn () => $desk->stop($run, $this->insider));
        $told = AuditEntry::query()->whereIn('action', [RunDesk::AUDIT_HALTED, RunDesk::AUDIT_WENT_ON])->orderBy('id')->get();
        self::assertSame([[RunDesk::AUDIT_HALTED, (string) $this->ours->id], [RunDesk::AUDIT_WENT_ON, (string) $this->ours->id]], $told->map(static fn (AuditEntry $one): array => [$one->action, (string) $one->company_id])->all());
    }

    #[Test]
    public function a_right_that_ends_in_the_middle_stops_the_account_and_is_told_once(): void
    {
        [$source, $stream] = $this->readFrom($this->ours);
        $second = $this->streamOf($source, 'returns', ['mark_at' => null]);
        $isRenewed = false;
        $this->theProviderGives(static function (Wanted $wanted) use (&$isRenewed): Generator {
            if (! $isRenewed) {
                if ($wanted->cursor === null) yield self::page([self::order('1', '2026-12-23T11:10:00Z')], false, ['at' => 'b']);

                throw self::refused(Refused::AUTHORITY_ENDED);
            }

            yield self::page([self::order('2', '2026-12-23T11:20:00Z')]);
        });
        $run = $this->carry($this->ask($stream));
        self::assertSame([ConnectRun::STOPPED, 'state_needs_authority', 1], [$run->state, $run->why, $run->pages]);
        $said = $this->isRefused('not_now', fn () => $this->ask($second));
        self::assertSame('انتهت صلاحية قراءة الحساب.', $said->getMessage());

        $account = ConnectAccount::query()->findOrFail($source->connect_account_id);
        self::assertSame(ConnectAccount::NEEDS_AUTHORITY, $account->state);
        $health = $this->healthOf($account);
        self::assertSame([AccountState::FAILING, 'state_needs_authority', 'renew_the_right', true], [$health->state, $health->why, $health->next, $health->isOfTheAccount]);
        self::assertSame(['متعثر', 'انتهت صلاحية قراءة الحساب.', 'امنح صلاحية القراءة من جديد.'], array_values($health->said()));

        // أُعطي من جديد، فتمضي من الصفحة التي كانت فيها
        $isRenewed = true;
        $account->update(['state' => ConnectAccount::ACTIVE, 'state_why' => null]);
        self::assertSame(1, $this->minute()['gone_on']);
        $run = $this->carry($run);
        self::assertSame([ConnectRun::WHOLE, 2], [$run->state, $run->rows_fresh]);
    }

    #[Test]
    public function an_account_is_well_because_a_reading_came_to_its_end_and_for_no_other_reason(): void
    {
        [$source, $stream] = $this->readFrom($this->ours);
        $account = ConnectAccount::query()->findOrFail($source->connect_account_id);
        $account->update(['asked_at' => now(), 'answered_at' => now()]);
        self::assertSame([AccountState::UNKNOWN, 'never'], [$this->healthOf($account)->state, $this->healthOf($account)->why]);

        $refuses = true;
        $this->theProviderGives(static function () use (&$refuses): array {
            return [self::page([self::order('1', '2026-12-23T11:10:00Z')], refused: $refuses ? [['key' => '2', 'why' => 'not_an_amount', 'field' => 'total', 'given' => 'text']] : [])];
        });
        $this->carry($this->ask($stream));
        $health = $this->healthOf($account);
        self::assertSame([AccountState::DEGRADED, 'kept_aside', 'look_at_what_was_refused', 1], [$health->state, $health->why, $health->next, $health->evidence['kept_aside']]);

        // الصفُّ نفسُه يُردّ ثانيةً شيءٌ واحدٌ يُنظر فيه
        $this->travel(1)->hours();
        $this->carry($this->ask($stream));
        $aside = ConnectRefused::query()->sole();
        self::assertSame([2, 'not_an_amount', 'total'], [$aside->times, $aside->why, $aside->field]);

        // طُلب برقمه فدخل، ولم يعد شيءٌ ينتظر
        $this->theProviderGives(static fn (Wanted $wanted): array => [self::page([self::order((string) $wanted->key, '2026-12-23T12:30:00Z')])]);
        $this->carry(app(RunDesk::class)->askForThese($stream, ['2'], $this->insider));
        self::assertSame('2', $this->wanted[0]->key);
        self::assertSame(ConnectRefused::PLAYED, $aside->refresh()->state);
        $refuses = false;
        self::assertSame([AccountState::HEALTHY, null, null], [$this->healthOf($account)->state, $this->healthOf($account)->why, $this->healthOf($account)->next]);

        $this->travel(5)->hours();
        self::assertSame([AccountState::DEGRADED, 'late', 'read_now'], [$this->healthOf($account)->state, $this->healthOf($account)->why, $this->healthOf($account)->next]);
    }

    #[Test]
    public function a_source_that_is_late_is_marked_once_and_again_only_after_it_was_well(): void
    {
        [, $stream] = $this->readFrom($this->ours, as: ['next_at' => now()->addMonth()]);
        $this->theProviderGives(static fn (): array => [self::page([])]);
        $this->carry($this->ask($stream));
        self::assertSame(0, $this->minute()['late']);
        $this->travel(4)->hours();
        self::assertSame([1, 0], [$this->minute()['late'], $this->minute()['late']]);
        self::assertSame('2026-12-23T16:00:00Z', $this->now($stream)->late_since?->toIso8601ZuluString());
        $this->carry($this->ask($stream));
        self::assertNull($this->now($stream)->late_since);
        $this->travel(4)->hours();
        self::assertSame(1, $this->minute()['late']);
    }

    #[Test]
    public function what_is_gone_is_marked_where_everything_was_read_and_far_too_much_of_it_is_not_believed(): void
    {
        [, $stream] = $this->readFrom($this->ours, as: ['from_day' => '2026-12-01']);
        $keys = array_map(strval(...), range(1, 40));
        $this->theProviderGives(static function () use (&$keys): array {
            return [self::page(array_map(static fn (string $key): mixed => self::order($key, '2026-12-23T11:10:00Z'), $keys))];
        });
        $desk = app(RunDesk::class);
        $days = new Span(CarbonImmutable::parse('2026-12-10', 'UTC'), CarbonImmutable::parse('2026-12-23', 'UTC'));
        $this->carry($desk->ask($stream, Taking::BACKFILL, $days, $this->insider));
        $keys = array_slice($keys, 0, 39);
        $this->travel(1)->minutes();
        $run = $this->carry($desk->ask($stream, Taking::RECONCILE, $days, $this->insider));
        self::assertSame([ConnectRun::WHOLE, 1], [$run->state, $run->rows_gone]);

        // ضاق الحقُّ عند المزوّد فلم يعد يذكر أكثرَها
        $keys = array_slice($keys, 0, 5);
        $run = $this->carry($desk->ask($stream, Taking::RECONCILE, $days, $this->insider));
        self::assertSame([0, 'missing_not_believed'], [$run->rows_gone, $run->why]);
        $run = $this->carry($desk->ask($stream, Taking::RECONCILE, $days, $this->insider, isBelieved: true));
        self::assertSame(34, $run->rows_gone);
    }

    #[Test]
    public function what_is_read_and_how_often_is_chosen_within_what_the_provider_lets(): void
    {
        [, $source] = $this->connected($this->shape('shape_shop'), $this->ours);
        $this->theProviderGives(static fn (): array => [self::page([])]);
        $desk = app(StreamDesk::class);
        $often = $this->isRefused('too_often', fn () => $desk->choose($source, 'orders', true, 5, null, $this->insider));
        self::assertSame('لا يسمح المزود بقراءة هذه البيانات أكثر من مرة كل 10 دقائق.', $often->getMessage());
        $old = $this->isRefused('before_its_history', fn () => $desk->choose($source, 'orders', true, 60, CarbonImmutable::parse('2020-01-01', 'UTC'), $this->insider));
        self::assertMatchesRegularExpression('/^يعود المزود إلى \d{4}-\d\d-\d\d ولا أبعد من ذلك\.$/u', $old->getMessage());
        $this->isRefused('not_by_days', fn () => $desk->choose($source, 'returns', true, 60, CarbonImmutable::parse('2026-12-01', 'UTC'), $this->insider));
        $this->isRefused('too_seldom', fn () => $desk->choose($source, 'orders', true, 50_000, null, $this->insider));
        $nobodys = $this->giveSource(ConnectAccount::query()->findOrFail($source->connect_account_id), $this->ours, key: 'store-2', as: ['state' => ConnectSource::FOUND, 'given_at' => null]);
        $why = $this->isRefused('not_now', fn () => $desk->choose($nobodys, 'orders', true, 60, null, $this->insider));
        self::assertSame('source_of_no_company', $why->with['why'], 'لا يُختار شيءٌ من مصدرٍ لم يُسنَد');
        self::assertSame(0, ConnectStream::query()->count(), 'ما رُدّ لا يترك صفّاً');

        $stream = $desk->choose($source, 'orders', true, null, CarbonImmutable::parse('2026-12-01', 'UTC'), $this->insider);
        self::assertSame([true, 60, '2026-12-01'], [$stream->is_on, $stream->every_minutes, $stream->from_day?->toDateString()]);
        self::assertTrue($stream->next_at?->isFuture() && $stream->next_at->lessThanOrEqualTo(now()->addHour()));
        $history = ConnectRun::query()->sole();
        self::assertSame([Taking::FULL, ConnectRun::PAST], [$history->mode, $history->lane]);

        // أُطفئ فتنتهي القراءةُ الجاريةُ حيث هي. وفُتح ثانيةً فلا ينقص شيءٌ بينهما
        $desk->choose($source, 'orders', false, 60, null, $this->insider);
        self::assertSame([ConnectRun::FAILED, 'turned_off'], [$this->now($history)->state, $this->now($history)->why]);
        $this->isRefused('not_now', fn () => $this->ask($this->now($stream)));
        $this->travel(3)->days();
        $stream = $desk->choose($source, 'orders', true, 120, null, $this->insider);
        self::assertSame('2026-12-23T12:00:00Z', $stream->mark_at?->toIso8601ZuluString());
        self::assertSame(3, AuditEntry::query()->where('action', StreamDesk::AUDIT)->where('company_id', $this->ours->id)->count());
        self::assertSame(1, $this->minute()['mended'], 'السجلُّ الذي انقطع يُقرأ وحدَه');
    }

    private function ask(ConnectStream $stream): ConnectRun
    {
        return app(RunDesk::class)->ask($stream, Taking::INCREMENTAL);
    }

    private function isRefused(string $problem, \Closure $does): RunRefused
    {
        try {
            $does();
        } catch (RunRefused $refused) {
            self::assertSame($problem, $refused->problem);

            return $refused;
        }
        self::fail($problem);
    }
}
