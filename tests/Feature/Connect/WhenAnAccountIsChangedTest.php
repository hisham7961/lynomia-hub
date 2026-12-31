<?php

namespace Tests\Feature\Connect;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectChange;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStop;
use App\Support\Connect\Contracts\Page;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Life\AccountDesk;
use App\Support\Connect\Life\SourceDesk;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Runs\Its;
use App\Support\Connect\Runs\Stops;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\TestCase;

/**
 * إعداداتٌ أخرى، أو حقٌّ آخر، أو جوابٌ آخرُ عن مصدر: ما أسنده شخصٌ إلى شركةٍ يحفظ معناه، أو لا يُقرأ.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Connect/WhenAnAccountIsChangedTest.php
 */
class WhenAnAccountIsChangedTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use RefreshDatabase;

    private AccountDesk $desk;

    private Manifest $shop;

    private ConnectAccount $account;

    private ConnectSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 12:00:00');
        $this->openTheWorld();
        $this->openTheWire(clockGoesOn: true);
        $this->desk = app(AccountDesk::class);
        $this->shop = $this->shape('shape_shop');
        // الحسابُ للأولى، وما فيه أُسند إلى غيرها
        [$this->account, $this->source] = $this->connected($this->shop, $this->ours, to: $this->ownBooks);
        $this->provider($this->shop, $this->tells());
    }

    /** متجرٌ آخرُ يجيب برقمٍ آخر، فلا يصل منه شيءٌ إلى الشركة التي أُسند إليها الأوّل */
    #[Test]
    public function an_account_pointed_at_another_shop_brings_nothing_in_for_what_stood_in_the_first(): void
    {
        self::assertNull($this->readOut($this->source, 'orders')['refused']);
        $this->account = $this->desk->change($this->now(), null, ['shop' => 'other-shop'], $this->now()->lock_version, $this->owner);
        $this->account = $this->desk->giveSecrets($this->account, ['token' => 'shp_of_the_other'], null, $this->account->lock_version, $this->owner);
        self::assertSame(ConnectAccount::AUTHORISED, $this->account->state);
        $this->assertHeldBack(ConnectSource::NOT_SEEN_AGAIN);

        // يُنظر فيه فيُوجد المتجرُ الآخرُ بجانبه، والأوّلُ ما زال لا يُقرأ
        $this->provider($this->shop, $this->tells('store-other'));
        $looked = $this->desk->findSources($this->account, $this->owner);
        self::assertSame([1, 0], [$looked['found'], $looked['elsewhere']]);
        self::assertSame([ConnectSource::FOUND, ConnectSource::GIVEN], [$this->stateOf('store-other'), $this->stateOf('store-1')]);
        $this->assertHeldBack(ConnectSource::NOT_THERE);
        self::assertSame(0, DB::table('fabric_orders')->count());

        // أُعيد إلى الأوّل فيُرى من جديد، ويُقرأ لمن أُسند إليه
        $this->account = $this->desk->change($this->now(), null, ['shop' => 'my-shop'], $this->now()->lock_version, $this->owner);
        $this->desk->giveSecrets($this->account, ['token' => 'shp_of_the_first'], null, $this->account->lock_version, $this->owner);
        $this->provider($this->shop, $this->tells());
        self::assertSame(1, $this->desk->findSources($this->now(), $this->owner)['elsewhere']);
        self::assertNull($this->standing()->held_back_at);
        self::assertNull($this->readOut($this->source, 'orders')['refused']);
        self::assertSame((string) $this->ownBooks->id, $this->standing()->company_id);
        self::assertSame(ConnectSource::ENDED, $this->stateOf('store-other'), 'عُرض مرّةً ولم يُسنَد ولم يعد هناك');
    }

    #[Test]
    public function another_right_is_shown_the_sources_before_they_are_read_with_it_and_the_same_one_is_not(): void
    {
        $was = ConnectSecret::query()->where('connect_account_id', $this->account->id)->sole()->sealed;
        $this->desk->giveSecrets($this->account, ['token' => $was], now()->addYear()->toImmutable(), $this->account->lock_version, $this->owner);
        self::assertNull($this->standing()->held_back_at);

        $this->desk->giveSecrets($this->account, ['token' => 'shp_of_somebody'], null, $this->now()->lock_version, $this->owner);
        $this->assertHeldBack(ConnectSource::NOT_SEEN_AGAIN);

        // أُسند إلى شركةٍ أخرى في هذه الأثناء: ليس مؤكّداً هناك أكثر
        $given = app(SourceDesk::class)->give($this->standing(), (string) $this->ours->id, 'Asia/Kuwait', null, $this->owner);
        self::assertSame(ConnectSource::NOT_SEEN_AGAIN, $given->held_back_why);
        self::assertSame('source_held_back', $this->readOut($given, 'orders')['refused']?->detail);

        $this->desk->findSources($this->now(), $this->owner);
        self::assertNull($this->readOut($given, 'orders')['refused']);
    }

    /**
     * حيث رقمُ الحساب ما كتبه شخصٌ لا غير، يجيب كلُّ مفتاحٍ عند ذلك المزوّد تحته. فيلزم قولُ شخصٍ إنّه ما زال هو، ويُسأل عنه
     * مع كلِّ مفتاحٍ بعده.
     *
     * @param  array<string, string>  $settings
     * @param  array<string, mixed>  $answer
     */
    #[Test]
    #[DataProvider('thoseWhoTellNoAccount')]
    public function a_source_whose_provider_never_says_whose_it_is_is_read_on_only_once_a_person_gave_it_again(string $provider, array $settings, string $key, string $secret, array $answer): void
    {
        $manifest = Manifest::of(require resource_path("connect/{$provider}.php"));
        self::assertFalse($manifest->tellsWhoseItIs());
        $company = (string) $this->ownBooks->id;
        [$this->account, $this->source] = $this->connected($manifest, $this->ours, $settings, $this->ownBooks, $key);
        $this->provider($manifest, ['probe' => [Http::response($answer)], 'balances' => [Http::response($answer)], 'charges' => [Http::response($answer)], 'refunds' => [Http::response($answer)], 'disputes' => [Http::response($answer)]], $settings);

        // بالمفتاح نفسِه لا يتغيّر شيء
        $this->desk->findSources($this->now(), $this->owner);
        self::assertNull($this->standing()->held_back_at);

        foreach (['invented-key-of-another-merchant', 'invented-key-of-a-third'] as $other) {
            $this->desk->giveSecrets($this->now(), [$secret => $other], null, $this->now()->lock_version, $this->owner);

            foreach ([1, 2] as $_) {
                self::assertSame(1, $this->desk->findSources($this->now(), $this->owner)['elsewhere']);
                self::assertSame([ConnectSource::GIVEN, ConnectSource::WHOSE_NOT_TOLD], [$this->standing()->state, $this->standing()->held_back_why]);
                self::assertSame('source_held_back', $this->readOut($this->source, array_key_first($manifest->datasets))['refused']?->detail);
            }

            // هو الصفُّ نفسُه، فلا يُقرأ ما قُرئ مرّةً ثانيةً بجانبه
            $again = app(SourceDesk::class)->give($this->standing(), $company, 'UTC', null, $this->owner);
            self::assertSame([$this->source->id, null, $this->source->zone], [$again->id, $again->held_back_at, $again->zone]);
            $this->assertNotSo('same_company', fn () => app(SourceDesk::class)->give($this->standing(), $company, 'UTC', null, $this->owner));
        }

        // استُعيد لأنّه كان حساباً آخر، فيبدأ من جديدٍ حيث يُسند
        $this->desk->giveSecrets($this->now(), [$secret => 'invented-key-of-a-fourth'], null, $this->now()->lock_version, $this->owner);
        $this->desk->findSources($this->now(), $this->owner);
        app(SourceDesk::class)->takeBack($this->standing(), $this->owner);
        $free = ConnectSource::query()->where('connect_account_id', $this->account->id)->where('state', ConnectSource::FOUND)->sole();
        $anew = app(SourceDesk::class)->give($free, (string) $this->ours->id, 'Asia/Kuwait', null, $this->owner);
        self::assertSame([true, null, ConnectSource::ENDED], [$anew->id !== $this->source->id, $anew->held_back_at, $this->standing()->state]);

        // وإن أُعيد إلى الشركة التي كان عندها مضى من حيث وقف، والكلمةُ التي كان ينتظرها قيلت
        $back = app(SourceDesk::class)->give($anew, $company, 'UTC', null, $this->owner);
        self::assertSame([$this->source->id, ConnectSource::GIVEN, null, null, $key], [$back->id, $back->state, $back->held_back_at, $back->held_back_why, $back->live_key]);
        self::assertCount(1, $back->held_before);
    }

    /** @return array<string, array{0: string, 1: array<string, string>, 2: string, 3: string, 4: array<string, mixed>}> */
    public static function thoseWhoTellNoAccount(): array
    {
        return [
            'myfatoorah' => ['myfatoorah', ['country' => 'api', 'name' => 'invented-store-kw'], 'api', 'token', ['IsSuccess' => true, 'Data' => ['Pagination' => ['PagesCount' => 1], 'Items' => [['Amount' => ['BaseCurrency' => 'KWD']]]]]],
            'stripe' => ['stripe', ['account' => 'acct_1Invented0Account'], 'acct_1Invented0Account', 'key', ['object' => 'balance', 'livemode' => true, 'available' => [['amount' => 1, 'currency' => 'kwd']], 'pending' => []]],
            'tabby' => ['tabby', ['country' => 'api.tabby.sa', 'store' => 'invented_store'], 'invented_store', 'key', ['payments' => [], 'pagination' => ['total_count' => 0]]],
            'tamara' => ['tamara', ['name' => 'invented-store-sa'], 'invented-store-sa', 'token', ['total' => 0, 'data' => []]],
        ];
    }

    #[Test]
    public function a_number_that_stands_in_the_answer_or_in_the_question_says_whose_an_account_is(): void
    {
        foreach (['paypal', 'wise', 'mercury', 'shopify', 'trendyol'] as $provider) {
            self::assertTrue(Manifest::of(require resource_path("connect/{$provider}.php"))->tellsWhoseItIs(), $provider);
        }
    }

    /** طُلبت الصفحةُ بحقٍّ وعادت وحقٌّ آخرُ قائم: لا يعرف أحدٌ لمن هي */
    #[Test]
    public function a_page_that_was_on_its_way_while_the_account_changed_is_not_handed_on(): void
    {
        $orders = json_decode((string) file_get_contents(base_path('tests/Fixtures/connect/_shape/shape_shop/orders-1.json')), true);
        $this->provider($this->shop, ['orders' => [function (Request $request) use ($orders) {
            $this->desk->giveSecrets($this->account, ['token' => 'shp_of_somebody'], null, $this->now()->lock_version, $this->owner);

            return Http::response($orders);
        }]]);
        $read = $this->readOut($this->source, 'orders');
        self::assertSame([[], 'source_held_back'], [$read['pages'], $read['refused']?->detail]);

        // وكذلك ما وُجد وهو يتغيّر
        $this->provider($this->shop, ['probe' => [function () {
            $this->desk->giveSecrets($this->account, ['token' => 'shp_of_a_third'], null, $this->now()->lock_version, $this->owner);

            return $this->tells()['probe'][0];
        }], ...array_slice($this->tells(), 1)]);
        $this->assertNotSo('changed_meanwhile', fn () => $this->desk->findSources($this->now(), $this->owner));
        $this->assertHeldBack(ConnectSource::NOT_SEEN_AGAIN);
    }

    #[Test]
    public function what_a_source_means_stays_as_it_was_given_and_what_the_provider_says_now_is_written_down(): void
    {
        $this->source->update(['is_tax_inside' => false]);
        $this->provider($this->shop, $this->tells(more: ['tax_inside' => true, 'zone' => 'Asia/Riyadh', 'name' => 'اسمٌ جديد']));
        $this->desk->findSources($this->account, $this->owner);
        $now = $this->standing();
        self::assertSame(['KWD', false, 'اسمٌ جديد', null, $this->source->zone], [$now->currency, $now->is_tax_inside, $now->name, $now->held_back_at, $now->zone]);
        self::assertEquals([['kept' => ['is_tax_inside' => false], 'told' => ['is_tax_inside' => true], 'source' => $now->id]], $this->saidOtherwise());

        // مبالغُ بعملةٍ أخرى لا تُقال بالتي كانت: يُسنده شخصٌ من جديد
        $this->provider($this->shop, $this->tells(more: ['currency' => 'USD', 'tax_inside' => false]));
        $this->desk->findSources($this->now(), $this->owner);
        self::assertSame(['KWD', ConnectSource::IN_ANOTHER_CURRENCY], [$this->standing()->currency, $this->standing()->held_back_why]);
        $this->assertHeldBack(ConnectSource::IN_ANOTHER_CURRENCY);
        self::assertCount(2, $this->saidOtherwise());

        app(SourceDesk::class)->takeBack($this->standing(), $this->owner);
        $this->desk->findSources($this->now(), $this->owner);
        $free = ConnectSource::query()->where('state', ConnectSource::FOUND)->sole();
        $anew = app(SourceDesk::class)->give($free, (string) $this->ownBooks->id, 'Asia/Kuwait', null, $this->owner);
        self::assertSame(['USD', null], [$anew->currency, $anew->held_back_at]);

        // وحيث لم يُعرف شيءٌ يُؤخذ ما يُقال الآن
        $anew->update(['currency' => null, 'is_tax_inside' => null]);
        $this->desk->findSources($this->now(), $this->owner);
        self::assertSame(['USD', false, null], [$anew->refresh()->currency, $anew->is_tax_inside, $anew->held_back_at]);
    }

    #[Test]
    public function an_account_a_person_ended_stays_ended_whatever_is_sent(): void
    {
        foreach (ConnectAccount::OVER as $state) {
            $this->account->update(['state' => $state]);
            $version = $this->now()->lock_version;
            foreach ([
                fn () => $this->desk->change($this->now(), null, ['shop' => 'other-shop'], $version, $this->owner),
                fn () => $this->desk->change($this->now(), 'ثانية', null, $version, $this->owner),
                fn () => $this->desk->giveSecrets($this->now(), ['token' => 'shp_x'], null, $version, $this->owner),
                fn () => $this->desk->findSources($this->now(), $this->owner),
                fn () => $this->desk->move($this->now(), null, static fn (ConnectAccount $now) => $now->fill(['state' => ConnectAccount::ACTIVE])),
            ] as $does) $this->assertNotSo('account_is_over', $does);
            self::assertSame([$state, 'my-shop'], [$this->now()->state, $this->now()->settings['shop']]);
        }
        self::assertSame([], $this->sent);
    }

    /** كلمةُ صفحة الموافقة تُبدَّل بالقواعد التي يُسأل بها سؤال */
    #[Test]
    public function a_right_is_got_only_while_the_account_may_be_asked_and_a_line_says_that_it_was(): void
    {
        $ads = $this->shape('shape_ads');
        [$this->account] = $this->connected($ads, $this->ours);
        $this->provider($ads);
        $lines = [];
        Log::listen(static function ($line) use (&$lines): void {
            if ($line->message === 'connect.asked') $lines[] = [$line->context['question'], $line->context['outcome']];
        });

        // المزوّدُ يُترك وشأنَه: من عاد يحفظ كلمتَه لوقتٍ آخر
        $word = $this->sentAway();
        $this->account->update(['state' => ConnectAccount::DISCONNECTED]);
        $this->assertNotSo('account_is_over', fn () => $this->back($word));
        $this->account->update(['state' => ConnectAccount::ACTIVE]);
        $this->turn($this->ours, false);
        $this->assertNotSo('off', fn () => $this->back($word));
        $this->turn($this->ours, true);

        $stop = app(Stops::class)->stop((string) $this->ours->id, $this->account, 'نظرةٌ فيه أوّلاً', null, $this->owner);
        $this->assertNotSo('stopped', fn () => $this->back($word));
        $this->assertNotSo('stopped', fn () => $this->desk->consentPage($this->now(), $this->owner));
        self::assertSame([[], []], [$this->sent, $lines]);
        app(Stops::class)->lift(ConnectStop::query()->findOrFail($stop->id), null, $this->owner);
        $this->back($word);
        self::assertSame([[['auth', 'answered']], 1], [$lines, count($this->sent)]);

        // يأخذ دورَه كأيِّ سؤال، ومزوّدٌ تعطّل يُترك بعد مرّات
        $this->provider($ads, ['auth' => [Http::response('oops', 500)]]);
        foreach (range(1, 5) as $_) $this->assertNotSo('their_fault', fn () => $this->back($this->sentAway()));
        $this->assertNotSo('resting', fn () => $this->desk->consentPage($this->now(), $this->owner));
        self::assertSame([5, ['auth', Refused::THEIR_FAULT]], [count($this->sent), Arr::last($lines)]);
        self::assertSame(6, (int) Cache::get("connect:day:{$this->account->id}:".now('UTC')->toDateString()));
        self::assertNull($this->now()->failing_why, 'كلمةٌ رُفضت لا تقول شيئاً عن الحقّ الذي يقرأ به');
    }

    /** ما يعدّه مزوّدٌ من الحقوق يُعرض ويُكتب، والحقُّ نفسُه لا */
    #[Test]
    public function a_right_that_stands_among_the_rights_told_is_written_nowhere(): void
    {
        $secret = "invented-token-of-{$this->account->id}";
        $this->provider($this->shop, ['granted' => [Http::response(['rights' => [['name' => 'read_orders'], ['name' => "write_{$secret}"], ['name' => 'orders.write']]])]]);
        $looked = $this->desk->findSources($this->account, $this->owner);
        self::assertSame([['read_orders', 'orders.write'], ['orders.write']], [$looked['reach']['told'], $looked['reach']['too_wide']]);
        self::assertStringNotContainsString($secret, json_encode([DB::table('connect_changes')->get(), DB::table('audits')->get(), DB::table('connect_secrets')->get()], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $more
     * @return array<string, list<mixed>>
     */
    private function tells(string $key = 'store-1', array $more = []): array
    {
        return ['probe' => [Http::response(['shop' => $more + ['id' => $key, 'name' => 'مخترع', 'currency' => 'KWD', 'zone' => 'Asia/Kuwait', 'tax_inside' => null]])], 'granted' => [Http::response(['rights' => [['name' => 'read_orders'], ['name' => 'read_products']]])]];
    }

    private function now(): ConnectAccount
    {
        return ConnectAccount::query()->findOrFail($this->account->id);
    }

    private function standing(): ConnectSource
    {
        return ConnectSource::query()->findOrFail($this->source->id);
    }

    private function stateOf(string $key): string
    {
        return ConnectSource::query()->where('source_key', $key)->sole()->state;
    }

    private function assertHeldBack(string $why): void
    {
        [$sent, $now] = [count($this->sent), $this->standing()];
        self::assertSame([ConnectSource::GIVEN, $why], [$now->state, $now->held_back_why]);
        self::assertSame('source_held_back', app(Its::class)->whyNot($now, new ConnectAccount(['origin' => $this->account->origin])), 'لا تبدأ قراءةٌ منه ولا تستمرّ');
        $read = $this->readOut($this->source, 'orders');
        self::assertSame([0, 'source_held_back', $sent], [array_sum(array_map(static fn (Page $page): int => count($page->rows), $read['pages'])), $read['refused']?->detail, count($this->sent)]);
    }

    /** @return list<array<string, mixed>> */
    private function saidOtherwise(): array
    {
        return ConnectChange::query()->where('what', 'source_says_otherwise')->orderBy('id')->get()->map(static fn (ConnectChange $one): array => (array) $one->facts)->all();
    }

    private function sentAway(): string
    {
        parse_str((string) parse_url($this->desk->consentPage($this->now(), $this->owner), PHP_URL_QUERY), $asked);

        return $asked['state'];
    }

    private function back(string $word): ConnectAccount
    {
        return $this->desk->consented($this->now(), $word, 'the-code', $this->owner);
    }
}
