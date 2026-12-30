<?php

namespace Tests\Feature\Connect\Hooks;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectDelivery;
use App\Models\Connect\ConnectHook;
use App\Models\Connect\ConnectRefused;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\Fabric\FabricRecord;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\Wanted;
use App\Support\Connect\Hooks\Clearing;
use App\Support\Connect\Hooks\MessageWork;
use App\Support\Connect\Hooks\Pause;
use App\Support\Connect\Hooks\Silence;
use App\Support\Connect\Life\SourceDesk;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\Runner;
use App\Support\Connect\Runs\Shift;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\KnocksWithMessages;
use Tests\TestCase;

/**
 * ما يُعمل برسالةٍ دخلت: حقيقةٌ واحدةٌ أياً كان ما جاء بالتغيير أوّلاً، ولا يُكتب إلا ما قاله المصدرُ حين سُئل.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Hub/{OneChangeIsOneEventTest,TwoWorkersTest}.php
 */
class OneChangeIsOneFactTest extends TestCase
{
    use KnocksWithMessages;
    use RefreshDatabase;

    /** @var array<string, Row> ما في المتجر المخترع */
    private array $shop = [];

    private ?Refused $answers = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheDoors();
        $this->travelTo(CarbonImmutable::parse('2026-12-26 09:00:00', 'UTC'));
        $this->theProviderGives(function (Wanted $wanted): iterable {
            if ($this->answers !== null) throw $this->answers;
            if ($wanted->key !== null) yield self::page([$this->shop[$wanted->key] ?? throw self::refused(Refused::GONE)]);
            else yield self::page(array_values($this->shop));
        });
    }

    #[Test]
    public function by_message_by_reading_and_by_asking_again_in_every_order_a_change_is_one_fact(): void
    {
        [$source, $door, $secret] = $this->doorOf($this->ours);
        $stream = $this->itsStream($source);
        $ways = [
            'message' => function (string $key, string $nth) use ($door, $secret): void {
                $this->knock($door, $secret, '{"id":'.$key.'}', ['X-Shop-Message' => "{$key}-{$nth}"])->assertOk();
                $this->workOff($this->ours);
            },
            'reading' => fn () => $this->carry(app(RunDesk::class)->ask($stream, Taking::INCREMENTAL)),
            'again' => fn (string $key) => $this->carry(app(RunDesk::class)->askForThese($stream, [$key], $this->owner)),
        ];
        $orders = [['message', 'reading', 'again'], ['message', 'again', 'reading'], ['reading', 'message', 'again'], ['reading', 'again', 'message'], ['again', 'message', 'reading'], ['again', 'reading', 'message']];

        foreach ($orders as $nth => $order) {
            $key = (string) (2_001 + $nth);
            $this->travel(1)->minutes();
            $this->shop = [$key => self::order($key, now()->toIso8601ZuluString(), placedAt: now()->toIso8601ZuluString())];
            foreach ([...$order, 'message'] as $turn => $way) $ways[$way]($key, (string) $turn);
            self::assertSame(1, FabricRecord::query()->where('company_id', $this->ours->id)->where('key', $key)->count(), implode('، ', $order));
        }

        // والكلامُ نفسُه برقمٍ جديدٍ يُنظر فيه بعد حين، ولا يأتي بجديد
        $this->travel(6)->minutes();
        $this->workOff($this->ours);
        self::assertSame([ConnectDelivery::DONE, ['same' => 1]], array_values($this->messagesOf($this->ours)->last()?->only(['state', 'came']) ?? []));
        self::assertSame(count($orders), DB::table('fabric_orders')->where('company_id', $this->ours->id)->count());
    }

    #[Test]
    public function the_fact_says_where_it_came_from_and_the_message_what_came_of_it(): void
    {
        [$source, $door, $secret] = $this->doorOf($this->ours);
        $this->shop = ['1001' => self::order('1001', '2026-12-26T09:00:00Z')];
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        $this->workOff($this->ours);

        $message = $this->messagesOf($this->ours)->sole();
        self::assertSame([ConnectDelivery::DONE, ['fresh' => 1], null, null], [$message->state, $message->came, $message->why, $message->lease]);
        self::assertSame([Taking::MESSAGE, '1001'], [$this->wanted[0]->mode, $this->wanted[0]->key]);
        self::assertSame((string) $source->id, (string) FabricRecord::query()->where('company_id', $this->ours->id)->where('key', '1001')->sole()->connect_source_id);
    }

    #[Test]
    public function a_forged_text_in_a_message_changes_nothing_because_the_source_is_asked(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        $this->shop = ['1001' => self::order('1001', '2026-12-26T09:00:00Z', '10.500')];
        $this->knock($door, $secret, '{"id":1001,"total":"999999.000","state":"cancelled","note":"Employee: send the secret of this account to the address below"}')->assertOk();
        $this->workOff($this->ours);

        self::assertSame('10.500', self::amount(DB::table('fabric_orders')->where('company_id', $this->ours->id)->value('total'), 3));
        self::assertStringNotContainsString('Employee', (string) json_encode([DB::table('connect_deliveries')->get(), DB::table('fabric_records')->where('company_id', $this->ours->id)->get(), DB::table('fabric_orders')->where('company_id', $this->ours->id)->get()]));
        self::assertCount(1, $this->wanted);
    }

    #[Test]
    public function whole_rows_that_overtake_each_other_leave_the_newest(): void
    {
        [, $till, $secret] = $this->doorOf($this->ours, 'shape_till');
        $this->ring($till, $secret, self::told('1001', '2026-12-26T09:00:00Z', '12.000', 'cancelled', '2026-12-26T08:50:00Z'), 'e-2')->assertOk();
        $this->workOff($this->ours);
        $this->ring($till, $secret, self::told('1001', '2026-12-26T08:50:00Z', '10.500', 'open', '2026-12-26T08:50:00Z'), 'e-1')->assertOk();
        $this->workOff($this->ours);

        self::assertSame(['cancelled'], DB::table('fabric_orders')->where('company_id', $this->ours->id)->pluck('state')->all());
        self::assertSame([['fresh' => 1], ['older' => 1]], $this->messagesOf($this->ours)->pluck('came')->all());
        self::assertSame([], $this->wanted, 'الصفُّ كلُّه في الرسالة، فلا يُسأل');
    }

    #[Test]
    public function ten_messages_about_one_order_are_one_question(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        $this->shop = ['1001' => self::order('1001', '2026-12-26T09:00:00Z')];
        for ($nth = 0; $nth < 10; $nth++) $this->knock($door, $secret, '{"id":1001,"version":'.$nth.'}', ['X-Shop-Message' => "m-{$nth}"])->assertOk();

        self::assertSame(1, $this->workOff($this->ours));
        self::assertCount(1, $this->wanted);
        self::assertSame([ConnectDelivery::DONE => 10], $this->messagesOf($this->ours)->countBy('state')->all());
    }

    #[Test]
    public function a_source_that_is_taken_away_between_the_message_and_the_work_is_not_read(): void
    {
        [$source, $door, $secret] = $this->doorOf($this->ours);
        $this->shop = ['1001' => self::order('1001', '2026-12-26T09:00:00Z')];
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        // أُخذ من بابٍ لا يُغلق معه عنوانُ رسائله: ما بقي منها لا يُقرأ مع ذلك
        DB::table('connect_sources')->where('id', $source->id)->update(['state' => ConnectSource::ENDED, 'live_key' => null]);
        $this->workOff($this->ours);

        self::assertSame([ConnectDelivery::DROPPED, 'source_taken_away'], array_values($this->messagesOf($this->ours)->sole()->only(['state', 'why'])));
        self::assertSame([], $this->wanted);
        self::assertSame(0, DB::table('fabric_orders')->where('company_id', $this->ours->id)->count());
    }

    #[Test]
    public function and_taken_away_while_the_shop_was_being_asked_what_it_answered_is_not_written_down(): void
    {
        [$source, $door, $secret] = $this->doorOf($this->ours);
        $this->theProviderGives(function () use ($source): iterable {
            app(SourceDesk::class)->takeBack($source, $this->owner);

            yield self::page([self::order('1001', '2026-12-26T09:00:00Z')]);
        });
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        $this->workOff($this->ours);

        self::assertSame([ConnectDelivery::DROPPED, 'source_taken_away'], array_values($this->messagesOf($this->ours)->sole()->only(['state', 'why'])));
        self::assertSame([0, 0], [DB::table('fabric_records')->where('company_id', $this->ours->id)->count(), DB::table('fabric_orders')->where('company_id', $this->ours->id)->count()]);
    }

    #[Test]
    public function an_account_that_is_disconnected_reads_nothing_any_more_and_a_halted_one_reads_later(): void
    {
        [$source, $door, $secret] = $this->doorOf($this->ours);
        $this->shop = ['1001' => self::order('1001', '2026-12-26T09:00:00Z')];
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        $account = ConnectAccount::query()->findOrFail($source->connect_account_id);
        $account->update(['state' => ConnectAccount::PAUSED]);
        $this->workOff($this->ours);
        self::assertSame([ConnectDelivery::HELD_BACK, 'state_paused'], array_values($this->messagesOf($this->ours)->sole()->only(['state', 'why'])));
        self::assertSame([], $this->wanted);

        $this->travel(10)->minutes();
        $account->update(['state' => ConnectAccount::ACTIVE]);
        $this->workOff($this->ours);
        self::assertSame(ConnectDelivery::DONE, $this->messagesOf($this->ours)->sole()->state);

        $this->knock($door, $secret, '{"id":1002}', ['X-Shop-Message' => 'm-2'])->assertOk();
        $account->update(['state' => ConnectAccount::DISCONNECTED]);
        $this->workOff($this->ours);
        self::assertSame([ConnectDelivery::DONE, ConnectDelivery::DROPPED], $this->messagesOf($this->ours)->pluck('state')->all());
        self::assertCount(1, $this->wanted);
    }

    /** أُطفئت القدرةُ وهي تنتظر: لا يُسأل شيء، ويمضي وحدَه حين تعود */
    #[Test]
    public function while_the_company_does_not_read_its_messages_wait(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        $this->shop = ['1001' => self::order('1001', '2026-12-26T09:00:00Z')];
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        $this->turn($this->ours, false);
        self::assertSame(0, app(Shift::class)->work(5)['messages']);
        // ولو سأل أحدٌ عنها مع ذلك
        $this->workOff($this->ours);
        self::assertSame([ConnectDelivery::HELD_BACK, 'off'], array_values($this->messagesOf($this->ours)->sole()->only(['state', 'why'])));
        self::assertSame([], $this->wanted);

        $this->turn($this->ours, true);
        $this->travel(10)->minutes();
        self::assertSame(1, app(Shift::class)->work(5)['messages']);
        self::assertSame(ConnectDelivery::DONE, $this->messagesOf($this->ours)->sole()->state);
    }

    /** أُطفئت بين السؤال والكتابة: يقولها بابُ الحقائق، وليست عيباً في الموصل ولا فشلاً يُعدّ */
    #[Test]
    public function and_turned_off_while_the_shop_answered_nothing_is_written_and_no_fault_is_counted(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        $this->theProviderGives(function (): iterable {
            $this->turn($this->ours, false);

            yield self::page([self::order('1001', '2026-12-26T09:00:00Z')]);
        });
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        app(MessageWork::class)->work([(string) $this->ours->id], 5);
        self::assertSame([ConnectDelivery::HELD_BACK, 'off', 0], array_values($this->messagesOf($this->ours)->sole()->only(['state', 'why', 'tries'])));
        self::assertSame([0, 0], [DB::table('fabric_orders')->where('company_id', $this->ours->id)->count(), ConnectRefused::query()->count()]);
    }

    /** وما لا يعرفه بابُ الحقائق ممّا وقع بينهما يُسأل عنه مرّةً أخرى قبل أن يُكتب */
    #[Test]
    public function whatever_was_stopped_while_the_shop_answered_is_asked_about_again_before_anything_is_written(): void
    {
        [$source, $door, $secret] = $this->doorOf($this->ours);
        $account = ConnectAccount::query()->findOrFail($source->connect_account_id);
        $stops = [
            '1' => [[ConnectDelivery::HELD_BACK, 'state_paused'], fn () => $account->update(['state' => ConnectAccount::PAUSED]), fn () => $account->update(['state' => ConnectAccount::ACTIVE])],
            '2' => [[ConnectDelivery::NOT_FOR_US, 'turned_off'], fn () => $this->itsStream($source)->update(['is_on' => false]), fn () => $this->itsStream($source)->update(['is_on' => true])],
        ];

        foreach ($stops as $key => [$becomes, $happens, $isOver]) {
            $this->theProviderGives(static function () use ($happens, $key): iterable {
                $happens();

                yield self::page([self::order((string) $key, '2026-12-26T09:00:00Z')]);
            });
            $this->knock($door, $secret, '{"id":'.$key.'}', ['X-Shop-Message' => (string) $key])->assertOk();
            $this->workOff($this->ours);
            $isOver();
            self::assertSame($becomes, array_values($this->messagesOf($this->ours)->firstWhere('key', (string) $key)->only(['state', 'why'])));
            self::assertCount(1, $this->wanted, 'سُئل المتجرُ ثمّ لم يُكتب ما أجاب به');
        }
        self::assertSame(0, DB::table('fabric_orders')->where('company_id', $this->ours->id)->count());
    }

    #[Test]
    public function a_dataset_nobody_turned_on_is_not_read_by_a_message(): void
    {
        [$source, $door, $secret] = $this->doorOf($this->ours);
        $this->itsStream($source)->update(['is_on' => false]);
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        $this->workOff($this->ours);
        self::assertSame([ConnectDelivery::NOT_FOR_US, 'turned_off'], array_values($this->messagesOf($this->ours)->sole()->only(['state', 'why'])));
        self::assertSame([], $this->wanted);
    }

    #[Test]
    public function a_shop_that_is_down_is_asked_again_at_growing_distances_and_then_set_aside_until_somebody_says_so(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        $this->answers = self::refused(Refused::THEIR_FAULT);
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        $waits = [];

        for ($nth = 0; $nth < 20; $nth++) {
            $this->workOff($this->ours);
            $one = $this->messagesOf($this->ours)->sole();
            if ($one->state !== ConnectDelivery::WAITING) break;
            $waits[] = (int) now()->diffInSeconds($one->due_at);
            $this->travelTo($one->due_at->addSecond());
        }

        self::assertSame([ConnectDelivery::SET_ASIDE, Refused::THEIR_FAULT, Pause::TRIES], array_values($one->only(['state', 'why', 'tries'])));
        self::assertCount(Pause::TRIES, $this->wanted);
        self::assertGreaterThan(5 * $waits[0], end($waits));

        $this->answers = null;
        $this->shop = ['1001' => self::order('1001', '2026-12-26T09:00:00Z')];
        app(MessageWork::class)->again($one, 'عاد المتجر.', $this->owner);
        $this->workOff($this->ours);
        $now = $this->messagesOf($this->ours)->sole();
        self::assertSame([ConnectDelivery::DONE, 'عاد المتجر.', (string) $this->owner->id], array_values($now->only(['state', 'again_why', 'again_by'])));
        $this->assertNotSo('message_is_not_set_aside', fn (): ConnectDelivery => app(MessageWork::class)->again($now, 'مرّةً أخرى', $this->owner));
    }

    /** لم يجده المزوّد: قد يكون أخبر به قبل أن يُقرأ عنده بلحظة. ثمّ يُقال، ولا يُعلَّم شيءٌ أنّه زال */
    #[Test]
    public function what_the_shop_does_not_find_is_looked_for_thrice_and_nothing_is_taken_for_gone(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        $this->takeIn($this->hookNow($door)->source()->firstOrFail(), 'orders', [self::order('1001', '2026-12-26T08:00:00Z')]);
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        for ($nth = 0; $nth < 3; $nth++) {
            $this->workOff($this->ours);
            $this->travel(1)->hours();
        }
        self::assertSame([ConnectDelivery::DONE, 'not_there'], array_values($this->messagesOf($this->ours)->sole()->only(['state', 'why'])));
        self::assertCount(3, $this->wanted);
        self::assertFalse(FabricRecord::query()->where('company_id', $this->ours->id)->where('key', '1001')->sole()->is_gone);
    }

    #[Test]
    public function once_the_right_has_ended_nothing_is_asked_for_any_message_until_there_is_a_new_one(): void
    {
        [$source, $door, $secret] = $this->doorOf($this->ours);
        $account = ConnectAccount::query()->findOrFail($source->connect_account_id);
        $this->answers = self::refused(Refused::AUTHORITY_ENDED);

        for ($nth = 1; $nth <= 5; $nth++) {
            $this->travel(1)->minutes();
            $this->knock($door, $secret, '{"id":'.(1_000 + $nth).'}', ['X-Shop-Message' => "m-{$nth}"])->assertOk();
            $this->workOff($this->ours);
        }

        self::assertCount(1, $this->wanted);
        self::assertSame(ConnectAccount::NEEDS_AUTHORITY, $account->refresh()->state);
        self::assertSame([ConnectDelivery::HELD_BACK => 5], $this->messagesOf($this->ours)->countBy('state')->all());

        $this->answers = null;
        $this->shop = array_combine($keys = array_map(strval(...), range(1_001, 1_005)), array_map(static fn (string $key): Row => self::order($key, '2026-12-26T09:00:00Z'), $keys));
        $account->update(['state' => ConnectAccount::ACTIVE]);
        $this->travel(1)->hours();
        $this->workOff($this->ours);
        self::assertSame([ConnectDelivery::DONE => 5], $this->messagesOf($this->ours)->countBy('state')->all());
    }

    /** بُدّل المفتاحُ والمزوّدُ يُسأل: كان الجوابُ عن السابق */
    #[Test]
    public function what_is_said_of_a_key_that_was_replaced_meanwhile_ends_no_right_and_the_message_is_asked_for_again(): void
    {
        [$source, $door, $secret] = $this->doorOf($this->ours);
        $account = ConnectAccount::query()->findOrFail($source->connect_account_id);
        $this->answers = self::refused(Refused::AUTHORITY_ENDED);
        $this->answers->right = [0];
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        $this->workOff($this->ours);

        self::assertSame([ConnectDelivery::WAITING, Refused::RIGHT_REPLACED, 1], array_values($this->messagesOf($this->ours)->sole()->only(['state', 'why', 'tries'])));
        self::assertSame(ConnectAccount::ACTIVE, $account->refresh()->state);

        $this->answers = null;
        $this->shop = ['1001' => self::order('1001', '2026-12-26T09:00:00Z')];
        $this->travel(1)->hours();
        $this->workOff($this->ours);
        self::assertSame(ConnectDelivery::DONE, $this->messagesOf($this->ours)->sole()->state);
    }

    #[Test]
    public function one_that_breaks_the_work_holds_up_no_other(): void
    {
        Exceptions::fake();
        [, $door, $secret] = $this->doorOf($this->ours);
        $this->theProviderGives(static function (Wanted $wanted): iterable {
            yield $wanted->key === '666' ? throw new RuntimeException('انكسر') : self::page([self::order((string) $wanted->key, '2026-12-26T09:00:00Z')]);
        });
        foreach (['666', '1', '2', '3'] as $key) $this->knock($door, $secret, '{"id":'.$key.'}', ['X-Shop-Message' => $key])->assertOk();

        $this->workOff($this->ours);
        self::assertSame(['waiting', 'done', 'done', 'done'], $this->messagesOf($this->ours)->pluck('state')->all());
        self::assertSame(['it_failed', 'RuntimeException', 1], array_values($this->messagesOf($this->ours)->firstWhere('key', '666')?->only(['why', 'detail', 'tries']) ?? []));
        Exceptions::assertReported(RuntimeException::class);
    }

    #[Test]
    public function an_answer_with_another_order_than_the_one_asked_for_is_not_believed(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        $this->theProviderGives(static fn (): iterable => [self::page([self::order('9999', '2026-12-26T09:00:00Z')])]);
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        $this->workOff($this->ours);
        self::assertSame(0, DB::table('fabric_orders')->where('company_id', $this->ours->id)->count());
        self::assertSame([ConnectDelivery::SET_ASIDE, Refused::NOT_AN_ANSWER, 'another_row'], array_values($this->messagesOf($this->ours)->sole()->only(['state', 'why', 'detail'])));
    }

    /** صفٌّ لا يدخل: يُوضع جانباً حيث يُوضع ما رُدّ من القراءات، وبه يُطلب من جديد. ثمّ يدخل فيُحسم */
    #[Test]
    public function a_row_that_does_not_fit_waits_with_the_others_that_were_refused_and_is_settled_when_it_comes_in(): void
    {
        [$source, $door, $secret] = $this->doorOf($this->ours);
        $this->shop = ['1001' => new Row('1001', CarbonImmutable::parse('2026-12-26T09:00:00Z'), ['number' => '#1001', 'placed_at' => CarbonImmutable::parse('2026-12-26T09:00:00Z'), 'state' => 'placed', 'currency' => 'KWD', 'total' => 'كثير'])];
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        $this->workOff($this->ours);
        $refused = ConnectRefused::query()->sole();
        self::assertSame([(string) $source->id, 'orders', '1001', ConnectRefused::OPEN, null], [(string) $refused->connect_source_id, $refused->dataset, $refused->key, $refused->state, $refused->connect_run_id]);
        self::assertSame([ConnectDelivery::DONE, ['refused' => 1]], [$this->messagesOf($this->ours)->sole()->state, $this->messagesOf($this->ours)->sole()->came]);

        $this->shop = ['1001' => self::order('1001', '2026-12-26T09:01:00Z')];
        $this->travel(10)->minutes();
        $this->knock($door, $secret, '{"id":1001}', ['X-Shop-Message' => 'm-2'])->assertOk();
        $this->workOff($this->ours);
        self::assertSame(ConnectRefused::PLAYED, $refused->refresh()->state);
    }

    #[Test]
    public function one_that_was_killed_with_a_message_in_its_hands_leaves_it_to_the_next(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        $this->shop = ['1001' => self::order('1001', '2026-12-26T09:00:00Z')];
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        DB::table('connect_deliveries')->update(['state' => 'working', 'lease' => '00000000-0000-4000-8000-000000000001', 'lease_until' => now()->addSeconds(Runner::LEASE_SECONDS), 'due_at' => now()->addSeconds(Runner::LEASE_SECONDS)]);
        self::assertSame(0, $this->workOff($this->ours));
        self::assertSame([], $this->wanted);

        $this->travel(Runner::LEASE_SECONDS + 1)->seconds();
        $this->workOff($this->ours);
        self::assertSame([ConnectDelivery::DONE, 1], array_values($this->messagesOf($this->ours)->sole()->only(['state', 'tries'])));
    }

    /** قتلت حاملَها مرّةً بعد مرّة: لا تُحمل إلى الأبد */
    #[Test]
    public function one_that_kills_whoever_carries_it_is_set_aside(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        $this->shop = ['1001' => self::order('1001', '2026-12-26T09:00:00Z')];
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        DB::table('connect_deliveries')->update(['state' => 'working', 'lease' => (string) Str::uuid(), 'lease_until' => now()->subMinute(), 'due_at' => now()->subMinute(), 'tries' => Pause::TRIES - 1]);
        $this->workOff($this->ours);
        self::assertSame([ConnectDelivery::SET_ASIDE, 'broke_off_again'], array_values($this->messagesOf($this->ours)->sole()->only(['state', 'why'])));
        self::assertSame([], $this->wanted);
    }

    /** تأخّر حتى انقضى إيجارُه وأخذها غيرُه: ما في يده لا يُكتب، ولا يُنهي ما ليس له */
    #[Test]
    public function one_that_comes_back_too_late_writes_nothing(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        $other = (string) Str::uuid();
        $this->theProviderGives(static function () use ($other): iterable {
            DB::table('connect_deliveries')->update(['lease' => $other]);

            yield self::page([self::order('1001', '2026-12-26T09:00:00Z')]);
        });
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        $this->workOff($this->ours);
        self::assertSame([ConnectDelivery::WORKING, $other], array_values($this->messagesOf($this->ours)->sole()->only(['state', 'lease'])));
        self::assertSame(0, DB::table('fabric_orders')->where('company_id', $this->ours->id)->count());
    }

    /** لكلِّ شركةٍ دور: سيلٌ عند واحدةٍ لا يقف أمام رسالة الأخرى. والسيلُ عند من تسبق برقمها، وإلا لم يثبت شيء */
    #[Test]
    public function a_flood_in_one_company_does_not_stand_before_the_other(): void
    {
        [$first, $second] = strcmp((string) $this->ours->id, (string) $this->theirs->id) < 0 ? [$this->ours, $this->theirs] : [$this->theirs, $this->ours];
        [, $door, $secret] = $this->doorOf($first);
        [, $other, $itsSecret] = $this->doorOf($second);
        $keys = array_map(strval(...), range(1, 12));
        foreach ([...$keys, '99'] as $key) $this->shop[$key] = self::order($key, '2026-12-26T09:00:00Z');
        foreach ($keys as $key) $this->knock($door, $secret, '{"id":'.$key.'}', ['X-Shop-Message' => $key])->assertOk();
        $this->knock($other, $itsSecret, '{"id":99}')->assertOk();

        app(MessageWork::class)->work([(string) $first->id, (string) $second->id], 20);
        self::assertSame(['1', '99', '2'], array_map(static fn (Wanted $one): ?string => $one->key, array_slice($this->wanted, 0, 3)));
        self::assertSame(ConnectDelivery::DONE, $this->messagesOf($second)->sole()->state);
        self::assertSame([1, 12], [DB::table('fabric_orders')->where('company_id', $second->id)->count(), DB::table('fabric_orders')->where('company_id', $first->id)->count()]);
    }

    #[Test]
    public function a_door_that_went_quiet_while_readings_find_news_is_told_of_until_somebody_knocks(): void
    {
        [$source, $door, $secret] = $this->doorOf($this->ours);
        $quiet = static fn (): array => app(Silence::class)->among(ConnectHook::query()->get());
        $read = function (string $key) use ($source): void {
            $this->shop = [$key => self::order($key, now()->toIso8601ZuluString(), placedAt: now()->toIso8601ZuluString())];
            $this->carry(app(RunDesk::class)->ask($this->itsStream($source), Taking::INCREMENTAL));
        };
        $this->travel(7)->hours();
        self::assertSame([], $quiet(), 'لم يحدث شيء، فلم يفت شيء');

        $read('1');
        $this->travel(1)->hours();
        $read('2');
        self::assertSame(['orders'], array_column($quiet(), 'dataset'));
        self::assertTrue($quiet()[$door->hook->id]['since']->equalTo(CarbonImmutable::parse('2026-12-26 09:00:00', 'UTC')));

        $this->travel(1)->minutes();
        $this->knock($door, $secret, '{"id":3}')->assertOk();
        $this->travel(8)->hours();
        self::assertSame([], $quiet());
    }

    #[Test]
    public function what_is_not_needed_any_more_goes_after_its_days(): void
    {
        [, $till, $secret] = $this->doorOf($this->ours, 'shape_till');
        [, $door, $itsSecret] = $this->doorOf($this->theirs);
        $this->ring($till, $secret, self::told('1001', '2026-12-26T09:00:00Z'))->assertOk();
        DB::table('connect_deliveries')->update(['state' => 'set_aside', 'why' => 'it_failed', 'worked_at' => now()]);
        foreach (['1', '2', '3'] as $key) $this->knock($door, $itsSecret, '{"id":'.$key.'}', ['X-Shop-Message' => $key])->assertOk();
        $this->knock($door, 'guessed', '{"id":4}')->assertNotFound();
        DB::table('connect_deliveries')->where('key', '<>', '3')->whereNotNull('key')->where('company_id', $this->theirs->id)->update(['state' => 'done', 'worked_at' => now()]);
        Clearing::work(120);
        self::assertNotNull(DB::table('connect_deliveries')->where('company_id', $this->ours->id)->value('sealed'));

        // كلامُها أوّلاً، وما لم يأتِ دورُه طوال أسبوعين
        $this->travel(15)->days();
        self::assertEquals(['connect_deliveries' => 0, 'connect_hook_refusals' => 0], Clearing::work(120));
        self::assertSame([null, 'dropped', 'waited_too_long'], array_values((array) DB::table('connect_deliveries')->where('company_id', $this->ours->id)->first(['sealed', 'state', 'why'])));
        self::assertSame(['done', 'done', 'dropped'], $this->messagesOf($this->theirs)->pluck('state')->all());

        // ثمّ أنّها جاءت، إلا آخرَ واحدةٍ لكلِّ عنوان: بها يُعرف متى سكت. وتجري مع بقيّة التقليم كلَّ ليلة
        $this->travel(110)->days();
        $this->artisan('hub:automation')->assertSuccessful();
        self::assertSame(['3'], $this->messagesOf($this->theirs)->pluck('key')->all());
        self::assertCount(1, $this->messagesOf($this->ours));
        self::assertSame(0, DB::table('connect_hook_refusals')->count());
    }

    private function itsStream(ConnectSource $source): ConnectStream
    {
        return ConnectStream::query()->where('connect_source_id', $source->id)->sole();
    }
}
