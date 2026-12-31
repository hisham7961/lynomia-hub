<?php

namespace Tests\Feature\Connect;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Life\AccountDesk;
use App\Support\Connect\Life\EndingRights;
use App\Support\Connect\Runs\EndOfARight;
use App\Support\Connect\Way\Signing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\LivesWithAnAccount;
use Tests\TestCase;

/**
 * حقٌّ ينتهي فيقف الحسابُ ويقول ذلك، وبحقٍّ جديدٍ يُقرأ من حيث كان. وحقٌّ يبلغ أبعدَ ممّا وُوفق عليه ينتظر شخصاً.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Life/ARightThatEndsAndComesBackTest.php. مهمّةُ التجديد وحدثُه
 * في Premier يحلّ محلَّهما تنبيهٌ واحدٌ في محرّك التنبيه.
 */
class ARightThatEndsAndComesBackTest extends TestCase
{
    use LivesWithAnAccount;
    use RefreshDatabase;

    private AccountDesk $desk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheLife();
        $this->desk = app(AccountDesk::class);
    }

    /** يُلصق ويمضي خطوةً خطوة، أو يُحفظ والمزوّدُ لا يجيب ثمّ يُجرَّب، أو يُعطى على صفحة المزوّد */
    #[Test]
    #[TestWith(['steps'])]
    #[TestWith(['kept'])]
    #[TestWith(['consent'])]
    public function it_is_said_once_that_an_account_reads_again_by_whichever_way_the_new_right_came(string $way): void
    {
        $shape = $this->shape($way === 'consent' ? 'shape_ads' : 'shape_shop');
        [$account] = $way === 'consent' ? $this->connected($shape, $this->ours, key: 'act-1') : $this->shopThatIsRead();
        $this->provider($shape);
        ConnectSecret::query()->where('connect_account_id', $account->id)->whereIn('key', ['token', 'lasting'])->update(['ends_at' => now()->subDay()]);
        self::assertSame([1, 0], [app(EndingRights::class)->work(), app(EndingRights::class)->work()]);
        $stands = fn (): array => [$this->again($account)->state, array_count_values($this->linesOf($account))['right_ended'] ?? 0, array_count_values($this->linesOf($account))['right_renewed'] ?? 0];
        self::assertSame([ConnectAccount::NEEDS_AUTHORITY, 1, 0], $stands());

        if ($way === 'steps') {
            $this->desk->giveSecrets($account, ['token' => self::NEW_KEY], null, $this->lock($account), $this->owner);
            $this->desk->findSources($account, $this->owner);
        } elseif ($way === 'kept') {
            $this->provider($shape, ['orders' => [Http::response([], 503)]]);
            self::assertNotNull($this->renewed($account, self::NEW_KEY)['stopped']);
            $this->provider($shape);
        } else {
            parse_str((string) parse_url($this->desk->consentPage($account, $this->owner), PHP_URL_QUERY), $asked);
            $this->desk->consented($account, $asked['state'], 'the-code', $this->owner);
            $this->desk->findSources($account, $this->owner);
        }

        self::assertSame([1, 0], array_slice($stands(), 1));
        $this->moves()->test($account, null, null, $this->owner);
        self::assertSame([ConnectAccount::TESTED, 1, 0], $stands(), 'قُرئت صفحةٌ ولم يُشغّله أحد');
        $this->moves()->activate($account, $this->lock($account), $this->owner);
        self::assertSame([ConnectAccount::ACTIVE, 1, 1], $stands());

        // إيقافٌ واستئنافٌ بعدها ليسا عودة
        $this->moves()->pause($account, 'إقفالُ الدفاتر', $this->lock($account), $this->owner);
        $this->moves()->resume($account, $this->lock($account), $this->owner);
        self::assertSame([ConnectAccount::ACTIVE, 1, 1], $stands());
    }

    #[Test]
    public function of_two_people_who_renew_at_the_same_moment_one_is_told_that_somebody_was_faster(): void
    {
        [$account] = $this->shopThatIsRead();
        $this->provider($this->shape('shape_shop'));
        $account->update(['state' => ConnectAccount::NEEDS_AUTHORITY, 'state_why' => 'authority_ended']);
        $seen = $this->lock($account);
        self::assertSame(ConnectAccount::ACTIVE, $this->moves()->renew($account, ['token' => self::NEW_KEY], null, $seen, $this->owner)['account']->state);
        $this->assertNotSo('right_holds', fn () => $this->moves()->renew($account, ['token' => 'shp_invented_third_11aa'], null, $seen, $this->insider));
        $this->assertNotSo('changed_meanwhile', fn () => $this->moves()->rotate($account, ['token' => 'shp_invented_third_11aa'], null, $seen, $this->insider));
        self::assertSame(self::NEW_KEY, $this->keyOf($account));
    }

    /** يُقارَن الصفُّ وهو مقفل: من كان يحمله حين دخل الآخرُ يُقال له، لا من قرأ رقماً قديماً وحده */
    #[Test]
    public function the_row_is_compared_while_it_is_held(): void
    {
        [$account] = $this->shopThatIsRead();
        $stale = $this->again($account);
        $this->moves()->pause($this->again($account), 'المتجرُ ينتقل', $stale->lock_version, $this->owner);
        $this->assertNotSo('changed_meanwhile', fn () => $this->moves()->disconnect($stale, 'أُغلق المتجر', $stale->lock_version, $this->owner));
        self::assertSame(ConnectAccount::PAUSED, $this->again($account)->state);
        self::assertNotNull($this->keyOf($account));
    }

    #[Test]
    public function a_new_right_that_does_not_read_is_kept_and_the_account_waits_with_the_reason(): void
    {
        [$account] = $this->shopThatIsRead();
        $this->provider($this->shape('shape_shop'), ['orders' => [Http::response([], 503)]]);
        $told = $this->rotated($account, self::NEW_KEY);
        self::assertSame(['their_fault', ConnectAccount::AUTHORISED], [$told['stopped'], $told['account']->state]);
        self::assertSame(self::NEW_KEY, $this->keyOf($account));
        $this->assertNotSo('test_first', fn () => $this->moves()->activate($account, $this->lock($account), $this->owner));
    }

    #[Test]
    public function a_right_that_reaches_further_than_agreed_waits_for_a_person(): void
    {
        [$account] = $this->shopThatIsRead();
        $this->provider($this->shape('shape_shop'), ['granted' => [self::rights('read_orders', 'read_products')]]);
        self::assertSame(ConnectAccount::ACTIVE, $this->rotated($account, self::NEW_KEY)['account']->state);

        $this->provider($this->shape('shape_shop'), ['granted' => [self::rights('read_orders', 'read_products', 'read_customers', 'read_payouts')]]);
        $more = $this->rotated($account, 'shp_invented_third_11aa');
        self::assertSame([ConnectAccount::NEEDS_AUTHORITY, 'right_beyond'], [$more['account']->state, $more['stopped']]);
        self::assertArrayNotHasKey('orders', $this->played, 'لا يُقرأ شيءٌ بحقٍّ لم يوافق عليه أحد');
        self::assertSame(['read_customers', 'read_payouts'], $this->moves()->beyond($this->again($account)));

        // يُوافَق على القائمة التي عُرضت بعينها
        $this->assertNotSo('changed_meanwhile', fn () => $this->moves()->allow($account, ['read_customers'], $this->lock($account), $this->owner));
        $this->assertNotSo('right_beyond', fn () => $this->moves()->test($account, null, null, $this->owner));
        self::assertSame(ConnectAccount::AUTHORISED, $this->moves()->allow($account, ['read_payouts', 'read_customers'], $this->lock($account), $this->owner)->state);
        $this->assertNotSo('nothing_to_allow', fn () => $this->moves()->allow($account, [], $this->lock($account), $this->owner));
        // والحقوقُ نفسُها مرّةً أخرى لا توقف أحداً
        self::assertSame(ConnectAccount::ACTIVE, $this->moves()->renew($account, null, null, $this->lock($account), $this->owner)['account']->state);
    }

    /** يُعرف يومُه: يبقى يُقرأ حتى يأتي، ثمّ يقف مرّةً واحدة */
    #[Test]
    public function a_right_whose_day_is_known_holds_until_that_day_and_then_stops(): void
    {
        [$account] = $this->shopThatIsRead();
        ConnectSecret::query()->where('connect_account_id', $account->id)->update(['ends_at' => now()->addDays(29)]);
        $look = fn (): array => [app(EndingRights::class)->work(), $this->again($account)->state];
        self::assertSame([0, ConnectAccount::ACTIVE], $look());
        $this->travel(28)->days();
        self::assertSame([0, ConnectAccount::ACTIVE], $look());
        $this->travel(2)->days();
        self::assertSame([1, ConnectAccount::NEEDS_AUTHORITY], $look());
        self::assertSame([0, ConnectAccount::NEEDS_AUTHORITY], $look());
        self::assertSame('authority_ended', $this->again($account)->state_why);
    }

    /** وسّع المزوّدُ المفتاحَ الذي نحمله. إعادةُ المفتاح نفسِه ليست كلمةً من أحدٍ بأنّه يجوز أن يبلغ ذلك */
    #[Test]
    #[TestWith(['write_orders', 'right_too_wide'])]
    #[TestWith(['read_customers', 'right_beyond'])]
    public function a_right_that_was_stopped_for_how_far_it_reaches_is_looked_into_again_when_the_same_key_is_given(string $more, string $why): void
    {
        [$account] = $this->shopThatIsRead();
        $stands = fn (): array => [$this->again($account)->state, $this->again($account)->state_why];
        $this->provider($this->shape('shape_shop'), ['granted' => [self::rights('read_orders', 'read_products')]]);
        self::assertSame(ConnectAccount::ACTIVE, $this->rotated($account, self::NEW_KEY)['account']->state);
        $this->provider($this->shape('shape_shop'), ['granted' => [self::rights('read_orders', 'read_products', $more)]]);
        $this->desk->findSources($account, $this->owner);
        self::assertSame([ConnectAccount::NEEDS_AUTHORITY, $why], $stands());

        $this->desk->giveSecrets($account, ['token' => self::NEW_KEY], null, $this->lock($account), $this->owner);
        $this->assertNotSo('look_for_sources_first', fn () => $this->moves()->test($account, null, null, $this->owner));
        $this->assertNotSo('test_first', fn () => $this->moves()->activate($account, $this->lock($account), $this->owner));
        $this->desk->findSources($account, $this->owner);
        self::assertSame([ConnectAccount::NEEDS_AUTHORITY, $why], $stands());
        self::assertSame($why, $this->renewed($account, self::NEW_KEY)['stopped']);
        self::assertSame([ConnectAccount::NEEDS_AUTHORITY, $why], $stands());
        self::assertArrayNotHasKey('orders', $this->played, 'لا يُقرأ شيءٌ بحقٍّ لم يوافق عليه أحد');
        self::assertSame(['read_orders', 'read_products'], $this->again($account)->rights_allowed);

        // ضُيّق عند المزوّد، فالمفتاحُ نفسُه يعود
        $this->provider($this->shape('shape_shop'), ['granted' => [self::rights('read_orders', 'read_products')]]);
        $well = $this->renewed($account, self::NEW_KEY);
        self::assertSame([null, ConnectAccount::ACTIVE], [$well['stopped'], $well['account']->state]);
    }

    /** بعضُهم لا يقول إلى أين يبلغ الحقُّ إلا حين يعطيه */
    #[Test]
    public function how_far_a_right_reaches_holds_as_it_was_told_with_it(): void
    {
        [$account] = $this->shopThatIsRead();
        $next = $this->aNewerVersion(static function (array $told): array {
            unset($told['auth']['granted'], $told['asks']['granted']);

            return $told;
        });
        $this->desk = app(AccountDesk::class);
        $account->update(['manifest_version' => 2, 'rights_allowed' => ['read_orders', 'read_products']]);
        ConnectSecret::query()->where('connect_account_id', $account->id)->update(['scopes' => json_encode(['read_orders', 'read_products', 'read_customers'])]);
        $this->provider($next, folder: base_path('tests/Fixtures/connect/_shape/shape_shop'));
        $this->desk->findSources($account, $this->owner);
        self::assertSame([ConnectAccount::NEEDS_AUTHORITY, 'right_beyond'], [$this->again($account)->state, $this->again($account)->state_why]);
        self::assertSame(['read_customers'], $this->moves()->beyond($this->again($account)));
    }

    /** حقٌّ جديدٌ لا يُمضي شيئاً أوقفه شخص */
    #[Test]
    public function a_new_right_lets_nothing_go_on_that_somebody_had_paused(): void
    {
        [$account, , $stream] = $this->shopThatIsRead();
        $this->provider($this->shape('shape_shop'));
        $this->moves()->pause($account, 'إقفالُ الدفاتر', $this->lock($account), $this->owner);
        $this->desk->takeBackSecrets($account, $this->owner);
        $told = $this->renewed($account, self::NEW_KEY);
        self::assertSame(['paused_now', ConnectAccount::PAUSED], [$told['stopped'], $told['account']->state]);
        self::assertNotNull($this->again($account)->proven_at, 'وجُرّب الجديدُ مع ذلك');
        self::assertTrue(ConnectStream::query()->findOrFail($stream->id)->next_at->isFuture());
        self::assertSame(ConnectAccount::ACTIVE, $this->moves()->resume($account, $this->lock($account), $this->owner)->state);
        // وما أمضاه شخصٌ يُقرأ كما كان بالحقّ الذي بعده
        $this->desk->takeBackSecrets($account, $this->owner);
        self::assertSame(ConnectAccount::ACTIVE, $this->renewed($account, 'shp_invented_third_11aa')['account']->state);
    }

    /** ما يُقال عن مفتاحٍ لم يعد الحسابُ يحمله لا يُنهي شيئاً */
    #[Test]
    public function what_is_said_of_a_right_that_was_replaced_ends_nothing(): void
    {
        [$account] = $this->shopThatIsRead();
        $old = Signing::rightOf($account);
        $this->desk->giveSecrets($account, ['token' => self::NEW_KEY], null, $this->lock($account), $this->owner);
        self::assertFalse(app(EndOfARight::class)->of($account, $old));
        self::assertSame(ConnectAccount::ACTIVE, $this->again($account)->state);
        self::assertTrue(app(EndOfARight::class)->of($account, Signing::rightOf($account)));
        self::assertSame(ConnectAccount::NEEDS_AUTHORITY, $this->again($account)->state);
    }

    /** @return array{account: ConnectAccount, stopped: ?string, page: array<string, mixed>|null} */
    private function rotated(ConnectAccount $account, string $key): array
    {
        return $this->moves()->rotate($account, ['token' => $key], null, $this->lock($account), $this->owner);
    }

    /** @return array{account: ConnectAccount, stopped: ?string, page: array<string, mixed>|null} */
    private function renewed(ConnectAccount $account, string $key): array
    {
        return $this->moves()->renew($account, ['token' => $key], null, $this->lock($account), $this->owner);
    }

    private static function rights(string ...$all): mixed
    {
        return Http::response(['rights' => array_map(static fn (string $one): array => ['name' => $one], $all)]);
    }

    private function keyOf(ConnectAccount $account): ?string
    {
        return ConnectSecret::query()->where('connect_account_id', $account->id)->where('ended_at', null)->sole()->sealed;
    }
}
