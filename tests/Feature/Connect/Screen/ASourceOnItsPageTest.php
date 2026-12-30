<?php

namespace Tests\Feature\Connect\Screen;

use App\Models\AuditEntry;
use App\Models\Connect\ConnectRefused;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\StreamDesk;
use App\Support\Connect\Shown\SourcePage;
use App\Support\Fabric\Contracts\Taking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/**
 * ما يُسأل عنه مصدرٌ ويُطلب منه على صفحته: ما يُقرأ وإلى أين بلغ، وقراءةٌ تُطلب وتوقف وتستمرّ، وصفوفٌ لم تُدخَل.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Runs/ReadingAtItsAddressesTest.php
 */
class ASourceOnItsPageTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use PlaysReadings;
    use RefreshDatabase;

    private ConnectSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 12:00:00');
        $this->openTheReadings();
        [, $this->source] = $this->connected($this->shape('shape_shop'), $this->ours);
        $this->theProviderGives(static fn (): array => [self::page([self::order('1', '2026-12-23T08:10:00Z')], refused: [['key' => '2', 'why' => 'field_missing', 'field' => 'total', 'given' => null]])]);
        $this->actingAs($this->insider)->withSession(['stepup.ok_until' => now()->addHours(9)->timestamp]);
    }

    #[Test]
    public function what_a_source_tells_is_chosen_read_and_told_with_how_far_it_came(): void
    {
        $its = $this->told();
        self::assertSame([['orders', false, null, ['choose']], ['returns', false, null, ['choose']]], array_map(static fn (array $one): array => [$one['dataset'], $one['is_on'], $one['covered'], $one['may']], $its['streams']));
        self::assertSame([10, 60, true], [array_key_first($its['streams'][0]['offers']['every']), $its['streams'][0]['offers']['usual'], $its['streams'][0]['offers']['is_by_days']]);

        $this->ask('choose', ['dataset' => 'orders', 'is_on' => 1, 'every' => 5])->assertSessionHas('err', fn (string $said): bool => str_contains($said, '10'));
        $this->ask('choose', ['dataset' => 'orders', 'is_on' => 1, 'from' => '2026-12-01'])->assertSessionHas('ok');
        $orders = $this->told()['streams'][0];
        self::assertSame([true, 'لا شيء مكتمل بعد', ['choose', 'read_now', 'read_days', 'compare']], [$orders['is_on'], $orders['covered']['said'], $orders['may']]);
        $history = ConnectRun::query()->sole();
        self::assertSame(Taking::FULL, $history->mode);

        $this->ask('read', ['dataset' => 'orders', 'do' => 'days', 'from' => '2026-12-02', 'to' => '2026-12-03'])->assertSessionHas('err');
        $this->ask('read', ['dataset' => 'orders', 'do' => 'days', 'from' => '2026-12-03', 'to' => '2026-12-02'])->assertSessionHas('err');
        $this->ask('read', ['dataset' => 'orders', 'do' => 'replay'])->assertStatus(422);
        $this->ask('read', ['dataset' => 'orders', 'do' => 'news'])->assertSessionHas('ok');
        $run = ConnectRun::query()->where('mode', Taking::INCREMENTAL)->sole();
        self::assertSame((string) $this->insider->id, $run->asked_by);
        $this->screen()->assertSee('طلبها '.$this->insider->name)->assertSee('أوقفها');

        $act = fn (string $do): TestResponse => $this->from(route('connect.source', $this->source->id))->post(route('connect.run', $run->id), ['do' => $do]);
        $act('stop')->assertSessionHas('ok');
        self::assertSame([ConnectRun::STOPPED, 'by_a_person'], [$this->now($run)->state, $this->now($run)->why]);
        $this->screen()->assertSee('أكملها');
        $act('go_on')->assertSessionHas('ok');
        self::assertSame(ConnectRun::QUEUED, $this->now($run)->state);
        $this->carry($run);
        $this->carry($history);
        $act('stop')->assertSessionHas('err');
        $act('begin')->assertStatus(422);

        $told = collect($this->told()['runs'])->firstWhere('id', $run->id);
        self::assertSame(['مكتملة', 1, 1, null], [$told['state'], $told['fresh'], $told['refused'], $told['may']]);
        self::assertSame(['مكتمل', 1], [$this->told()['streams'][0]['covered']['said'], $this->told()['streams'][0]['covered']['kept_aside']]);
        self::assertSame('degraded', $this->healthOf($this->source)->state);
        $this->screen()->assertSee('لم يُدخل منه: صف واحد')->assertSee('جاء فيها');
    }

    #[Test]
    public function what_its_connector_does_not_tell_any_more_is_still_seen_and_can_only_be_turned_off(): void
    {
        $stream = $this->streamOf($this->source, 'payouts');
        $run = ConnectRun::query()->create(['company_id' => $this->ours->id, 'connect_source_id' => $this->source->id, 'connect_stream_id' => $stream->id, 'connect_account_id' => $this->source->connect_account_id, 'lane' => ConnectRun::NEWS, 'mode' => Taking::INCREMENTAL, 'due_at' => now()]);
        $told = fn (): array => collect($this->told()['streams'])->firstWhere('dataset', 'payouts');
        self::assertSame([true, null, ['choose']], [$told()['is_on'], $told()['offers'], $told()['may']]);
        $this->screen()->assertSee('لا تقرأه بعد الآن');

        $this->ask('choose', ['dataset' => 'payouts', 'is_on' => 1, 'every' => 30])->assertSessionHas('err');
        self::assertSame([true, 60], [$this->now($stream)->is_on, $this->now($stream)->every_minutes]);

        $this->ask('choose', ['dataset' => 'payouts', 'is_on' => 0])->assertSessionHas('ok');
        self::assertSame([false, null, []], [$told()['is_on'], $told()['offers'], $told()['may']]);
        self::assertSame([false, null, (string) $this->insider->id], [$this->now($stream)->is_on, $this->now($stream)->next_at, $this->now($stream)->set_by]);
        self::assertSame([ConnectRun::FAILED, 'turned_off'], [$this->now($run)->state, $this->now($run)->why]);
        self::assertSame(1, AuditEntry::query()->where('action', StreamDesk::AUDIT)->count());

        // وما لم يُقرأ قطّ ليس فيه ما يُطفأ
        $this->ask('choose', ['dataset' => 'listings', 'is_on' => 0])->assertSessionHas('err');
    }

    #[Test]
    public function a_row_that_was_turned_down_is_told_in_words_asked_for_again_or_left_out_with_a_reason(): void
    {
        $stream = $this->streamOf($this->source);
        $this->carry(app(RunDesk::class)->ask($stream, Taking::INCREMENTAL));
        $aside = ConnectRefused::query()->sole();
        $this->screen()->assertSee('صفوف لم تُدخل')->assertSee('معلومة لا غنى عنها غير مذكورة.')->assertSee('name="ids[]"', false);
        // ومن يقرأ ولا يدير يراها بلا بابٍ عليها
        $this->actingAs($this->personWith(['v' => 1], [$this->ours]))->get(route('connect.source', $this->source->id))->assertOk()->assertSee('صفوف لم تُدخل')->assertDontSee('name="ids[]"', false);
        $this->actingAs($this->insider);

        $this->ask('again', ['ids' => [$aside->id]])->assertSessionHas('ok');
        $replay = ConnectRun::query()->where('mode', Taking::REPLAY)->sole();
        self::assertSame(['2'], $replay->cursor['keys']);
        $this->ask('again', ['ids' => [$aside->id, 999_999]])->assertNotFound();
        $this->ask('again', ['ids' => []])->assertStatus(422);
        $this->ask('again', ['ids' => range(1, SourcePage::REFUSED + 1)])->assertStatus(422);

        $this->ask('give_up', ['ids' => [$aside->id], 'why' => ' '])->assertSessionHas('err');
        $this->ask('give_up', ['ids' => [$aside->id], 'why' => 'طلبُ تجربة'])->assertSessionHas('ok');
        self::assertSame([ConnectRefused::GIVEN_UP, 'طلبُ تجربة'], [$aside->refresh()->state, $aside->ended_why]);
        $this->ask('give_up', ['ids' => [$aside->id], 'why' => 'طلبُ تجربة'])->assertSessionHas('err');
        $this->ask('again', ['ids' => [$aside->id]])->assertSessionHas('err');
        $this->screen()->assertDontSee('صفوف لم تُدخل');
    }

    /** ما بلغه المصدرُ وما أُسقط منه يُقال كما هو: يومٌ لم يُقرأ كاملاً لا يُسمّى مكتملاً */
    #[Test]
    public function a_hole_is_told_on_the_page_with_its_days(): void
    {
        $stream = $this->streamOf($this->source, as: ['state' => ConnectStream::WELL, 'whole_at' => now()->subHour(), 'covers' => [[null, '2026-12-18T20:59:59Z'], ['2026-12-20T21:00:00Z', '2026-12-23T08:00:00Z']]]);
        $its = collect($this->told()['streams'])->firstWhere('dataset', $stream->dataset);
        self::assertNotSame('مكتمل', $its['covered']['said']);
        // بأيّام المصدر: ما ينتهي عند التاسعة مساءً بالتوقيت العالميّ هو آخرُ يومه
        self::assertSame([['from' => '2026-12-19', 'to' => '2026-12-20']], $its['covered']['holes']);
        $this->screen()->assertSee('لم تُقرأ كاملة:')->assertSee('2026-12-19')->assertSee('2026-12-20');
    }

    /** أيّامٌ تُعاد قراءتُها ومقارنةٌ بما عند المزوّد تُطلبان بحدودهما */
    #[Test]
    public function days_are_read_again_and_compared_as_they_were_asked_for(): void
    {
        $stream = $this->streamOf($this->source);
        $this->ask('read', ['dataset' => 'orders', 'do' => 'compare', 'from' => '2026-12-10', 'to' => '2026-12-12', 'is_believed' => 1])->assertSessionHas('ok');
        $run = ConnectRun::query()->sole();
        self::assertSame([Taking::RECONCILE, '2026-12-10', '2026-12-12', true], [$run->mode, $run->from_day->toDateString(), $run->to_day->toDateString(), $run->is_believed]);
        // يومٌ ليس يوماً، وواحدٌ بلا آخر
        $this->ask('read', ['dataset' => 'orders', 'do' => 'days', 'from' => '2026-02-30', 'to' => '2026-12-12'])->assertStatus(422);
        $this->ask('read', ['dataset' => 'orders', 'do' => 'days', 'from' => '2026-12-10'])->assertSessionHas('err');
        $this->ask('read', ['dataset' => 'returns', 'do' => 'news'])->assertNotFound();
        self::assertTrue($this->now($stream)->is_on);
    }

    #[Test]
    public function a_source_of_another_company_keeps_what_it_has_whatever_is_asked(): void
    {
        [$theirs, $stream] = $this->readFrom($this->theirs, key: 'store-7');
        $run = ConnectRun::query()->create(['company_id' => $this->theirs->id, 'connect_source_id' => $theirs->id, 'connect_stream_id' => $stream->id, 'connect_account_id' => $theirs->connect_account_id, 'lane' => ConnectRun::NEWS, 'mode' => Taking::INCREMENTAL, 'due_at' => now()]);
        $aside = ConnectRefused::query()->create(['company_id' => $this->theirs->id, 'connect_account_id' => $theirs->connect_account_id, 'connect_source_id' => $theirs->id, 'dataset' => 'orders', 'key' => '7', 'why' => 'field_missing', 'field' => 'total', 'first_at' => now(), 'last_at' => now()]);
        $this->get(route('connect.source', $theirs->id))->assertNotFound();
        foreach (['choose' => ['dataset' => 'orders', 'is_on' => 0], 'read' => ['dataset' => 'orders', 'do' => 'news'], 'again' => ['ids' => [$aside->id]], 'give_up' => ['ids' => [$aside->id], 'why' => 'x'], 'give' => ['company' => (string) $this->ours->id, 'zone' => 'Asia/Kuwait'], 'back' => []] as $door => $with) {
            $this->post(route("connect.source.{$door}", $theirs->id), $with)->assertNotFound();
        }
        $this->post(route('connect.run', $run->id), ['do' => 'stop'])->assertNotFound();
        // وصفُّها لا يُترك بعنوان مصدرنا
        $this->ask('give_up', ['ids' => [$aside->id], 'why' => 'x'])->assertNotFound();
        self::assertSame([true, ConnectRun::QUEUED, ConnectRefused::OPEN, (string) $this->theirs->id], [$this->now($stream)->is_on, $this->now($run)->state, $aside->refresh()->state, (string) ConnectSource::query()->findOrFail($theirs->id)->company_id]);
    }

    /** مصدرٌ لشركتنا في حسابِ شركةٍ لا نراها: نقرأ مصدرَنا ولا يُسمّى لنا حسابُهم */
    #[Test]
    public function an_account_of_a_company_the_reader_may_not_see_is_not_named_beside_the_source(): void
    {
        $account = $this->accountOf($this->theirs, 'shape_shop', ['name' => 'حسابٌ لا يُسمّى']);
        $given = $this->giveSource($account, $this->ours, key: 'shared-1');
        $this->get(route('connect.source', $given->id))->assertOk()->assertDontSee('حسابٌ لا يُسمّى')->assertDontSee($account->id);
        $this->actingAs($this->owner)->get(route('connect.source', $given->id))->assertOk()->assertSee('حسابٌ لا يُسمّى');
    }

    /** الشركةُ الجديدةُ تُختار، والقديمةُ تبقى لها صفوفُها. ومن لا يدير الشركتين لا ينقله */
    #[Test]
    public function a_source_goes_to_another_company_by_whoever_manages_both(): void
    {
        $this->turn($this->ownBooks, true);
        $give = fn (string $to, array $with = []): TestResponse => $this->ask('give', ['company' => $to, 'zone' => 'Asia/Kuwait', 'of' => (string) $this->source->id] + $with);
        $give((string) $this->theirs->id)->assertSessionHas('err');
        $give((string) $this->ours->id, ['zone' => 'Mars/Olympus'])->assertSessionHas('err');
        self::assertSame((string) $this->ours->id, (string) $this->source->refresh()->company_id);

        $answer = $give((string) $this->ownBooks->id)->assertSessionHas('ok');
        $now = ConnectSource::query()->where('company_id', $this->ownBooks->id)->sole();
        $answer->assertRedirect(route('connect.source', $now->id));
        self::assertNotSame((string) $this->source->id, (string) $now->id);
        self::assertSame(ConnectSource::ENDED, $this->source->refresh()->state);
        $this->screen()->assertOk()->assertDontSee('ابدأ بقراءته');
        $this->post(route('connect.source.back', $now->id))->assertRedirect(route('connect.index'))->assertSessionHas('ok');
        self::assertNotSame(ConnectSource::GIVEN, $now->refresh()->state);
    }

    /** أوّلَ مرّةٍ تُختار الأنواعُ معاً، وما لا يصحّ منها يردّها كلَّها */
    #[Test]
    public function several_kinds_are_chosen_at_once_or_none_of_them(): void
    {
        $this->screen()->assertSee('name="datasets[]"', false);
        foreach ([['orders', 'listings'], ['returns', 'orders']] as $which => $these) {
            $this->ask('choose', ['datasets' => $these, 'from' => $which === 0 ? '2026-12-01' : '2027-01-20'])->assertSessionHas('err');
            self::assertSame(0, ConnectStream::query()->count());
        }
        self::assertSame(0, DB::table('connect_runs')->count());
        $this->ask('choose', ['datasets' => ['orders', 'returns']])->assertSessionHas('ok');
        self::assertSame(['orders', 'returns'], ConnectStream::query()->orderBy('dataset')->pluck('dataset')->all());
        $this->screen()->assertDontSee('name="datasets[]"', false);
    }

    /** @return array<string, mixed> */
    private function told(): array
    {
        return app(SourcePage::class)->of(ConnectSource::query()->findOrFail($this->source->id), $this->insider);
    }

    private function screen(): TestResponse
    {
        return $this->get(route('connect.source', $this->source->id))->assertOk();
    }

    /** @param  array<string, mixed>  $with */
    private function ask(string $door, array $with): TestResponse
    {
        return $this->from(route('connect.source', $this->source->id))->post(route("connect.source.{$door}", $this->source->id), $with);
    }
}
