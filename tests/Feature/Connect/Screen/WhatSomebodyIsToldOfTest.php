<?php

namespace Tests\Feature\Connect\Screen;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\HubNotification;
use App\Models\User;
use App\Support\Collaboration\NotificationLink;
use App\Support\Connect\Life\AccountDesk;
use App\Support\Connect\Life\EndingRights;
use App\Support\Connect\Runs\Due;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\Stops;
use App\Support\Connect\Shown\Alerts;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Ops\AlertFindings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\LivesWithAnAccount;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/**
 * تنبيهٌ واحدٌ لحقٍّ ينتهي أو انتهى، وواحدٌ لكلِّ مصدرٍ تأخّر: لمن يدير موصلاتِ شركته، مرّةً، ويُغلق حين يعود.
 *
 * الأصل: `TellsOfALife` و`TellsWhoMayRenew` في Premier، ومعهما `WorkForAnEndedRight`: المهمّةُ التي تنتهي وحدَها صار مكانَها التنبيهُ يُغلق وحدَه.
 */
class WhatSomebodyIsToldOfTest extends TestCase
{
    use LivesWithAnAccount;
    use PlaysReadings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00:00', 'UTC'));
        $this->openTheLife();
        $this->provider($this->shape('shape_shop'));
    }

    #[Test]
    public function of_a_right_that_ends_it_is_said_a_month_a_week_and_a_day_before_and_when_it_ended(): void
    {
        [$account] = $this->shopThatIsRead();
        $ends = CarbonImmutable::parse('2027-02-10 12:00:00', 'UTC');
        ConnectSecret::query()->where('connect_account_id', $account->id)->update(['ends_at' => $ends]);
        $reads = $this->personWith(['v' => 1], [$this->ours]);
        $at = function (string $moment): array {
            $this->travelTo(CarbonImmutable::parse($moment, 'UTC'));
            foreach ([1, 2] as $time) app(Alerts::class)->tell();

            return [$this->open(), count($this->bells($this->insider)), count($this->bells($this->owner))];
        };

        self::assertSame([[], 0, 0], $at('2027-01-05 12:00:00'));
        self::assertSame([["connect.right:{$account->id}:30" => 'low'], 1, 1], $at('2027-01-12 12:00:00'));
        self::assertSame([["connect.right:{$account->id}:30" => 'low'], 1, 1], $at('2027-01-30 12:00:00'));
        self::assertSame([["connect.right:{$account->id}:7" => 'medium'], 2, 2], $at('2027-02-04 12:00:00'));
        self::assertSame([["connect.right:{$account->id}:1" => 'high'], 3, 3], $at('2027-02-10 01:00:00'));
        $this->travelTo($ends->addMinute());
        self::assertSame(1, app(EndingRights::class)->work());
        self::assertSame([["connect.right:{$account->id}:over" => 'high'], 4, 4], $at('2027-02-10 12:02:00'));

        self::assertSame([
            "🔔 تنتهي صلاحية قراءة «{$account->name}» في 2027-02-10 — امنحه صلاحية جديدة قبل ذلك حتى لا يفوت شيء.",
            "🔔 انتهت صلاحية قراءة «{$account->name}» — لن يصل منه جديد حتى تُمنح الصلاحية من جديد. ما قُرئ من قبل يبقى.",
        ], array_values(array_unique($this->bells($this->insider))));
        // من يقرأ ولا يغيّر لا يُطرق جرسُه، ولا من ليست له هذه الشركة
        foreach ([$reads, $this->stranger] as $who) self::assertSame([], $this->bells($who));

        // مُنح غيرُه، ثم انتهى هو أيضاً بعد ساعة: خبرٌ جديد
        app(AccountDesk::class)->giveSecrets($account, ['token' => self::NEW_KEY], $ends->addHours(2), $this->lock($account), $this->owner);
        ConnectAccount::query()->whereKey($account->id)->update(['state' => ConnectAccount::ACTIVE, 'state_why' => null]);
        self::assertSame([["connect.right:{$account->id}:1" => 'high'], 5, 5], $at('2027-02-10 12:30:00'));
        $this->travelTo($ends->addHours(3));
        app(EndingRights::class)->work();
        self::assertSame([["connect.right:{$account->id}:over" => 'high'], 6, 6], $at('2027-02-10 15:01:00'));
        ConnectAccount::query()->whereKey($account->id)->update(['state' => ConnectAccount::DISCONNECTED]);
        self::assertSame([[], 6, 6], $at('2027-02-10 16:00:00'));
    }

    #[Test]
    public function what_a_person_did_with_a_right_is_told_only_where_another_has_to_look(): void
    {
        [$account] = $this->shopThatIsRead();
        app(AccountDesk::class)->takeBackSecrets($account, $this->owner);
        self::assertSame([ConnectAccount::NEEDS_AUTHORITY, 0], [$this->again($account)->state, app(Alerts::class)->tell()]);

        ConnectAccount::query()->whereKey($account->id)->update(['state_why' => 'right_beyond']);
        app(Alerts::class)->tell();
        self::assertSame(["🔔 توقفت قراءة «{$account->name}» حتى تُراجع صلاحيته — الصلاحية أوسع مما وُوفق عليه. يجب أن يراجعها أولاً من يعتمد الموصلات. ما قُرئ من قبل يبقى."], $this->bells($this->insider));
    }

    #[Test]
    public function of_a_source_that_is_late_it_is_said_once_and_no_more_when_it_reads_again(): void
    {
        [, $source, $stream] = $this->late();
        $key = "connect.late:{$source->id}";
        self::assertSame([$key => 'medium'], $this->open());
        self::assertSame(["🔔 تأخرت قراءة «{$source->name}» — طلبات المتجر. لم يصل جديد منذ مدة أطول من المعتاد. اقرأ الجديد الآن."], $this->bells($this->insider));

        // أوقفها شخص: ليس خبراً أنّه لا يأتي شيء. ثم رفع الإيقاف: التنبيهُ نفسُه بلا جرسٍ ثانٍ
        $stop = app(Stops::class)->stop((string) $this->ours->id, null, 'جرد المتجر', null, $this->insider);
        self::assertSame([0, []], [app(Alerts::class)->tell(), $this->open()]);
        app(Stops::class)->lift($stop, null, $this->insider);
        self::assertSame([1, [$key => 'medium'], 1], [app(Alerts::class)->tell(), $this->open(), count($this->bells($this->insider))]);

        // قُرئ كاملاً
        $this->carry(app(RunDesk::class)->ask($stream->refresh(), Taking::INCREMENTAL));
        self::assertNull($stream->refresh()->late_since);
        self::assertSame([0, [], 1], [app(Alerts::class)->tell(), $this->open(), count($this->bells($this->insider))]);
    }

    /** الحقُّ يُقال، ولا يُقال معه أنّ كلَّ مصدرٍ منه تأخّر. ومن أُسند إليه مصدرٌ لا يُقال له عن الحساب شيء */
    #[Test]
    public function a_right_that_ended_is_one_thing_to_be_told_and_belongs_to_those_who_hold_the_account(): void
    {
        [$account] = $this->late(to: $this->ownBooks);
        ConnectAccount::query()->whereKey($account->id)->update(['state' => ConnectAccount::NEEDS_AUTHORITY, 'state_why' => 'authority_ended']);
        app(Alerts::class)->tell();
        self::assertSame(["connect.right:{$account->id}:over" => 'high'], $this->open());
        self::assertSame((string) $this->ours->id, DB::table('alert_instances')->where('status', '<>', 'resolved')->value('company_id'));
    }

    #[Test]
    public function what_was_told_is_read_only_by_who_may_open_its_page_now(): void
    {
        [, $source] = $this->late();
        $reads = $this->personWith(['v' => 1], [$this->ours]);
        $scoped = $this->personWith(['v' => 1], [$this->ours]);
        $scoped->role->update(['scope' => 'proj']);
        $none = $this->personWith([], [$this->ours]);
        $sees = static fn (User $who): int => AlertFindings::visible(DB::table('alert_instances'), $who->fresh())->count();
        self::assertSame([1, 1, 1, 0, 0, 0], array_map($sees, [$this->owner, $this->insider, $reads, $this->stranger, $scoped, $none]));

        $bell = HubNotification::query()->where('user_id', $this->insider->id)->sole();
        self::assertSame(['name' => 'connect_source', 'params' => ['id' => (string) $source->id]], NotificationLink::screen($bell));
        self::assertSame([false, true, true], array_map(static fn (User $who): bool => NotificationLink::withheld($who->fresh(), $bell), [$this->insider, $this->stranger, $none]));
        $this->actingAs($this->insider)->get(NotificationLink::webUrl($bell))->assertOk()->assertSee($source->name);

        // أُطفئت القدرة: يُغلق ولا يُقرأ نصُّه، ولو لم تبقَ شركةٌ مفعَّلة
        $this->turn($this->ours, false);
        self::assertSame([true, 0], [NotificationLink::withheld($this->insider->fresh(), $bell), $sees($this->insider)]);
        foreach ([$this->ownBooks, $this->theirs] as $company) $this->turn($company, false);
        $this->artisan('hub:connect')->assertSuccessful();
        self::assertSame([], $this->open());
    }

    #[Test]
    public function the_command_looks_every_ten_minutes_and_reads_whether_it_could_be_told_or_not(): void
    {
        [, $source] = $this->late(false);
        $this->artisan('hub:connect')->assertSuccessful();
        self::assertSame(["connect.late:{$source->id}"], array_keys($this->open()));

        DB::table('alert_instances')->update(['status' => 'resolved', 'resolved_at' => now()]);
        $this->travel(9)->minutes();
        $this->artisan('hub:connect')->assertSuccessful();
        self::assertSame([], $this->open());
        $this->travel(2)->minutes();
        $asked = 0;
        DB::connection()->beforeExecuting(static function (string $query) use (&$asked): void {
            if (str_contains($query, 'alert_instances')) throw new \RuntimeException('لا يُكتب تنبيه '.++$asked);
        });
        $this->artisan('hub:connect')->assertSuccessful();
        self::assertSame([1, 'ok'], [$asked, setting('heartbeat.connect.meta')['result']]);
    }

    /**
     * متجرٌ قُرئ ثم لم يأتِ منه شيءٌ منذ يوم.
     *
     * @return array{0: ConnectAccount, 1: ConnectSource, 2: ConnectStream}
     */
    private function late(bool $isTold = true, ?\App\Models\Company $to = null): array
    {
        [$account, $source, $stream] = $this->shopThatIsRead($this->ours, $to);
        $stream->update(['every_minutes' => 60, 'covers' => [[null, '2026-12-22T12:00:00Z']], 'whole_at' => now()->subDay(), 'state' => ConnectStream::WELL, 'next_at' => now()->addDay()]);
        self::assertSame(1, app(Due::class)->work([(string) $source->company_id])['late']);
        if ($isTold) app(Alerts::class)->tell();

        return [$account, $source, $stream];
    }

    /** @return array<string, string> ما لم يُغلق وشدّتُه، بمفتاحه */
    private function open(): array
    {
        return DB::table('alert_instances')->where('domain', Alerts::DOMAIN)->where('status', '<>', 'resolved')->orderBy('dedup_key')->pluck('severity', 'dedup_key')->all();
    }

    /** @return list<string> */
    private function bells(User $who): array
    {
        return HubNotification::query()->where('user_id', $who->id)->where('kind', 'alert')->orderBy('created_at')->orderBy('id')->pluck('text')->all();
    }
}
