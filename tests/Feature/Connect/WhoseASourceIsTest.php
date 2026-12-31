<?php

namespace Tests\Feature\Connect;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Connect\ConnectChange;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\User;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Life\SourceDesk;
use App\Support\Fabric\Contracts\SourceScope;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\TestCase;

/**
 * ما وُجد عند مزوّدٍ للشركة التي سمّاها له شخص، ولا يُقرأ الشيءُ الواحدُ مرّتين.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Connect/WhoseASourceIsTest.php. قيودُ PostgreSQL على الصفّ لا
 * تنتقل: يفرضها هنا المكتبُ والفريدُ في القاعدة.
 */
class WhoseASourceIsTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use RefreshDatabase;

    private SourceDesk $desk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 12:00:00');
        $this->openTheWorld();
        $this->openTheWire();
        $this->desk = app(SourceDesk::class);
    }

    #[Test]
    public function a_reader_finds_the_accounts_and_sources_of_their_companies_and_of_no_other(): void
    {
        [$mine, $strange] = [$this->accountOf($this->ours), $this->accountOf($this->theirs)];
        [$given, $other] = [$this->giveSource($mine, $this->ours, key: '7'), $this->giveSource($strange, $this->theirs, key: '7')];

        self::assertTrue(Keepers::account($this->insider, $mine->id)->is($mine));
        self::assertTrue(Keepers::source($this->insider, $given->id)->is($given));
        foreach ([fn () => Keepers::account($this->insider, $strange->id), fn () => Keepers::source($this->insider, $other->id), fn () => Keepers::account(null, $mine->id)] as $does) {
            try {
                $does();
                self::fail('رآه من ليس له');
            } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $not) {
                self::assertSame(404, $not->getStatusCode());
            }
        }
    }

    #[Test]
    public function an_account_of_one_company_can_hold_a_source_of_another_and_each_sees_its_own(): void
    {
        $held = $this->accountOf($this->ours);
        [$first, $second] = [$this->giveSource($held, $this->ours, key: 'act_1'), $this->giveSource($held, $this->ownBooks, key: 'act_2')];
        self::assertSame([(string) $this->ours->id, (string) $this->ownBooks->id], [SourceScope::of($first)->company, SourceScope::of($second)->company]);
        // من يدير شركةَ الحساب وحدَها لا يدير ما أُسند منه إلى غيرها
        self::assertTrue(Keepers::source($this->ofOne, $first->id)->is($first));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        Keepers::source($this->ofOne, $second->id);
    }

    #[Test]
    public function a_source_nobody_gave_to_a_company_brings_nothing_in(): void
    {
        foreach ([['state' => ConnectSource::FOUND], ['state' => ConnectSource::ENDED, 'ended_at' => now(), 'ended_why' => 'given_back']] as $nth => $as) {
            $source = $this->giveSource($this->accountOf($this->ours), $this->ours, key: (string) $nth, as: $as);
            try {
                SourceScope::of($source);
                self::fail('مصدرٌ لا يخصّ شركةً صار له مدى');
            } catch (LogicException) {
                self::assertNotSame(ConnectSource::GIVEN, $source->state);
            }
        }
    }

    #[Test]
    public function the_same_thing_stands_once_in_an_account_and_may_begin_again_once_it_ended(): void
    {
        $account = $this->accountOf($this->ours);
        $first = $this->giveSource($account, $this->ours, key: 'act_1');
        try {
            $this->giveSource($account, $this->ownBooks, key: 'act_1');
            self::fail('قام مرّتين في وقتٍ واحد');
        } catch (QueryException $said) {
            self::assertStringContainsString('connect_sources', $said->getMessage());
        }
        // رقمُ المزوّد يفرّق بين الحرف الكبير والصغير
        $this->giveSource($account, $this->ours, key: 'ACT_1');

        $first->update(['state' => ConnectSource::ENDED, 'live_key' => null, 'ended_at' => now()]);
        $again = $this->giveSource($account, $this->ownBooks, key: 'act_1');
        self::assertSame([2, (string) $this->ownBooks->id], [ConnectSource::query()->get()->where('source_key', 'act_1')->count(), $again->company_id]);
    }

    /** مفتاحٌ يسمّي شيئاً واحداً عند المزوّد أيّاً كان السائل: لا يُقرأ من حسابين، ولو كانا لشركتين */
    #[Test]
    public function one_thing_is_read_through_one_account(): void
    {
        $mine = $this->giveSource($this->accountOf($this->ours, 'shopify'), $this->ours, key: '9001');
        $second = $this->giveSource($this->accountOf($this->ownBooks, 'shopify'), $this->ownBooks, key: '9001', as: ['state' => ConnectSource::FOUND]);
        $not = $this->assertNotSo('read_already', fn () => $this->give($second, $this->ownBooks));
        self::assertSame([$mine->id], $not->sources);
        $this->assertNotSo('read_already', fn () => $this->give($second, $this->ownBooks, isAnother: true));

        // متجرٌ آخرُ برقمٍ آخر، ولو كان اسمُه واحداً
        $third = $this->giveSource($this->accountOf($this->ownBooks, 'shopify'), $this->ownBooks, key: '9002', as: ['state' => ConnectSource::FOUND, 'name' => $mine->name]);
        self::assertSame(ConnectSource::GIVEN, $this->give($third, $this->ownBooks)->state);
        // ومتى أُعيد الأوّلُ أُسند الثاني
        $this->desk->takeBack($mine, $this->owner);
        self::assertSame(ConnectSource::GIVEN, $this->give($second, $this->ownBooks)->state);
    }

    /** وحيث لا يسمّيه المفتاحُ يُعرض ما يشبهه أوّلاً، ويقول شخصٌ إنّه غيرُه */
    #[Test]
    public function what_is_called_the_same_is_shown_before_it_is_given(): void
    {
        self::assertNotTrue($this->shape('shape_shop')->isOneEverywhere());
        $mine = $this->giveSource($this->accountOf($this->ours), $this->ours, key: 'a', as: ['name' => 'متجر البيت']);
        $second = $this->giveSource($this->accountOf($this->ownBooks), $this->ownBooks, key: 'b', as: ['state' => ConnectSource::FOUND, 'name' => ' متجر البيت ']);
        self::assertSame([$mine->id], $this->assertNotSo('looks_like_one', fn () => $this->give($second, $this->ownBooks))->sources);
        self::assertSame(ConnectSource::GIVEN, $this->give($second, $this->ownBooks, isAnother: true)->state);

        // بعملةٍ أخرى ليس هو
        $third = $this->giveSource($this->accountOf($this->ownBooks), $this->ownBooks, key: 'c', as: ['state' => ConnectSource::FOUND, 'name' => 'متجر البيت', 'currency' => 'USD']);
        self::assertSame(ConnectSource::GIVEN, $this->give($third, $this->ownBooks)->state);
    }

    /** ما قُرئ من حسابٍ انتهى ثمّ ظهر من آخر: يقول شخصٌ أهو هو، فيُستكمل من حيث وقف ولا يُعدّ شيءٌ مرّتين */
    #[Test]
    public function what_was_read_through_an_account_that_is_over_goes_on_where_it_stopped(): void
    {
        $was = $this->giveSource($this->accountOf($this->ours), $this->ours, key: 'store', as: ['name' => 'متجرنا', 'zone' => 'Asia/Kuwait']);
        $stream = ConnectStream::query()->create(['company_id' => $this->ours->id, 'connect_source_id' => $was->id, 'dataset' => 'orders', 'is_on' => true, 'every_minutes' => 60, 'mark_at' => now()->subHour(), 'covers' => [[null, '2026-12-22']], 'asked_at' => now()->subHour(), 'whole_at' => now()->subHour()]);
        $this->desk->takeBack($was, $this->owner);
        ConnectSource::query()->where('state', ConnectSource::FOUND)->update(['state' => ConnectSource::ENDED, 'live_key' => null]);

        $now = $this->giveSource($this->accountOf($this->ours), $this->ours, key: 'store', as: ['name' => 'متجرنا', 'state' => ConnectSource::FOUND]);
        self::assertSame([$was->id], $this->assertNotSo('was_read_before', fn () => $this->give($now, $this->ours))->sources);
        $this->assertNotSo('was_read_before', fn () => $this->give($now, $this->ours, goesOnFrom: $now->id));

        $on = $this->give($now, $this->ours, goesOnFrom: $was->id);
        self::assertSame([$was->id, $now->connect_account_id, ConnectSource::GIVEN, 'store'], [$on->id, $on->connect_account_id, $on->state, $on->live_key]);
        self::assertSame([ConnectSource::ENDED, 'given_again', null], [$now->fresh()->state, $now->fresh()->ended_why, $now->fresh()->live_key]);
        self::assertTrue($stream->fresh()->is_on, 'أيّامُه وعملتُه كما كانت، فيُستكمل');
        self::assertCount(1, $on->held_before);

        // وبمنطقةٍ أخرى تتغيّر حدودُ أيّامه، فيُقرأ كلُّه من جديدٍ حين يختاره شخص
        $this->desk->takeBack($on, $this->owner);
        $free = ConnectSource::query()->where('state', ConnectSource::FOUND)->sole();
        $again = $this->give($free, $this->ours, zone: 'Asia/Dubai');
        self::assertSame([$was->id, 'Asia/Dubai', false, null, null, null], [$again->id, $again->zone, $stream->fresh()->is_on, $stream->fresh()->mark_at, $stream->fresh()->covers, $stream->fresh()->whole_at]);
        self::assertCount(2, $again->held_before);
    }

    /** صفٌّ أُسند ولم يُقرأ لا يسبق الذي قُرئ: لو استمرّ هو لبقي ما في ذاك وقُرئ كلُّه ثانيةً، والمتجرُ نفسُه مرّتين مالٌ يُعدّ مرّتين */
    #[Test]
    public function the_row_it_was_read_in_goes_on_and_not_one_that_was_given_and_never_read(): void
    {
        [$idle, $read, $free] = $this->givenThenReadThroughAnother('shopify', '9001');
        self::assertSame($read->id, $this->give($free, $this->ours)->id);
        self::assertSame([ConnectSource::ENDED, (string) $free->connect_account_id], [$idle->fresh()->state, $read->fresh()->connect_account_id]);

        // وحيث لا يسمّيه المفتاحُ يُسأل عنه شخص، ولو كان لهذا الحساب صفٌّ لم يُقرأ
        [$idle, $read, $free] = $this->givenThenReadThroughAnother('shape_shop', 'a');
        self::assertSame([$read->id], $this->assertNotSo('was_read_before', fn () => $this->give($free, $this->ours))->sources);
        self::assertSame($idle->id, $this->give($free, $this->ours, isAnother: true)->id);
        $this->desk->takeBack($idle->fresh(), $this->owner);
        $free = ConnectSource::query()->where('state', ConnectSource::FOUND)->where('connect_account_id', $idle->connect_account_id)->sole();
        self::assertSame($read->id, $this->give($free, $this->ours, goesOnFrom: $read->id)->id);
    }

    /** @return array{ConnectSource, ConnectSource, ConnectSource} ما أُسند من حسابٍ ولم يُقرأ، والذي قُرئ من آخر، وهو نفسُه ينتظر في الأوّل. وكلُّه في ثانيةٍ واحدة */
    private function givenThenReadThroughAnother(string $provider, string $key): array
    {
        $idle = $this->giveSource($this->accountOf($this->ours, $provider), $this->ours, key: $key);
        $this->desk->takeBack($idle, $this->owner);
        $read = $this->giveSource($this->accountOf($this->ours, $provider), $this->ours, key: $key);
        ConnectStream::query()->create(['company_id' => $this->ours->id, 'connect_source_id' => $read->id, 'dataset' => 'orders', 'is_on' => true, 'every_minutes' => 60, 'asked_at' => now()]);
        $this->desk->takeBack($read, $this->owner);

        return [$idle, $read, ConnectSource::query()->where('state', ConnectSource::FOUND)->where('connect_account_id', $idle->connect_account_id)->sole()];
    }

    /** لكلِّ شركةٍ يمسّها الإسنادُ قيدٌ في سجلّها، ولا يسمّي قيدٌ منها غيرَها */
    #[Test]
    public function each_company_has_its_line_on_the_trail_and_none_names_the_others(): void
    {
        $account = $this->accountOf($this->ours);
        $source = $this->giveSource($account, $this->ours, key: 'store', as: ['state' => ConnectSource::FOUND]);
        $given = $this->give($source, $this->ownBooks);
        $lines = AuditEntry::query()->where('action', SourceDesk::AUDIT)->get();
        self::assertEqualsCanonicalizing([(string) $this->ours->id, (string) $this->ownBooks->id], $lines->pluck('company_id')->all());
        foreach ($lines as $line) {
            foreach ([$this->ours, $this->ownBooks] as $one) self::assertStringNotContainsString((string) $one->id, (string) json_encode($line->after, JSON_UNESCAPED_UNICODE));
        }
        // وسطرُ الحساب عند من يملكه
        self::assertSame([(string) $this->ours->id], ConnectChange::query()->where('what', 'source_given')->pluck('company_id')->all());
        self::assertSame((string) $this->ours->id, $given->held_by);
    }

    private function give(ConnectSource $source, Company $to, string $zone = 'Asia/Kuwait', ?User $by = null, bool $isAnother = false, ?string $goesOnFrom = null): ConnectSource
    {
        return $this->desk->give($source, (string) $to->id, $zone, null, $by ?? $this->owner, $isAnother, $goesOnFrom);
    }
}
