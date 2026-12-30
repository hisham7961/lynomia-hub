<?php

namespace Tests\Feature\Connect;

use App\Models\AuditEntry;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectChange;
use App\Models\Connect\ConnectHost;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Life\AccountDesk;
use App\Support\Connect\Life\HostDesk;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Life\NotSo;
use App\Support\Connect\Life\SourceDesk;
use App\Support\Connect\Life\WhatWasTyped;
use App\Support\Connect\Way\Consent;
use App\Support\Fabric\Contracts\SourceScope;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\TestCase;

/**
 * الحسابُ من أوّل كلمةٍ عنه إلى أن تقف مصادرُه عند شركاتها، وما ترفضه كلُّ خطوة. والعناوينُ وتأكيدُ كلمة المرور في اختبار الشاشة.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Connect/TheDeskOfAnAccountTest.php
 */
class TheDeskOfAnAccountTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use RefreshDatabase;

    private const SECRET = 'shp_invented_4f1c9b';

    private AccountDesk $desk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 12:00:00');
        $this->openTheWorld();
        $this->openTheWire();
        $this->provider($this->shape('shape_shop'));
        $this->desk = app(AccountDesk::class);
    }

    #[Test]
    public function an_account_is_described_and_held_against_what_its_connector_asks(): void
    {
        $account = $this->drafted(['shop' => 'my-shop']);
        self::assertSame(['validated', 'my-shop', 1, (string) $this->owner->id], [$account->state, $account->settings['shop'], $account->lock_version, $account->created_by]);

        // ما لم يكتمل بدايةٌ، والخطأُ يُردّ، ومزوّدٌ لا يعرفه أحدٌ ليس حساباً
        self::assertSame('draft', $this->drafted([])->state);
        foreach (['my.shop', 'my-shop/..', 'my shop', "my\u{200b}shop", 'ä', 'a%2eb'] as $wrong) $this->assertNotSo('setting_unfit:shop', fn () => $this->drafted(['shop' => $wrong]));
        $this->assertNotSo('setting_unfit:address', fn () => $this->drafted(['address' => 'x']));
        $this->assertNotSo('unknown_provider', fn () => $this->desk->draft((string) $this->ours->id, 'nobody', 'x', [], $this->owner));
        $this->assertNotSo('name_missing', fn () => $this->desk->draft((string) $this->ours->id, 'shape_shop', '  ', [], $this->owner));
        self::assertSame(['setting_unfit:shop'], WhatWasTyped::unfit($this->shape('shape_shop'), ['shop' => "my-shop\n"]));
        // حسابان عند مزوّدٍ واحدٍ حسابان
        self::assertSame(2, ConnectAccount::query()->count());
    }

    #[Test]
    public function a_secret_goes_in_and_never_comes_out(): void
    {
        $account = $this->drafted(['shop' => 'my-shop']);
        $given = $this->desk->giveSecrets($account, ['token' => ' '.self::SECRET."\n"], now()->addMonths(2)->toImmutable(), 1, $this->owner);
        self::assertSame(['authorised', 2], [$given->state, $given->lock_version]);
        self::assertNull($given->answered_at, 'حقٌّ أُعطي ليس حقّاً يعمل');
        $kept = ConnectSecret::query()->sole();
        self::assertSame([self::SECRET, false, (string) $this->owner->id], [$kept->sealed, $kept->isOver(), $kept->given_by]);
        self::assertStringNotContainsString('shp_', (string) json_encode([$given->load('secrets', 'changes'), DB::table('connect_secrets')->get(), DB::table('connect_changes')->get(), DB::table('audits')->get()], JSON_THROW_ON_ERROR));

        // فوق نظرةٍ أقدمَ إلى الحساب يُردّ، وما لا يكون سرّاً يُردّ
        $this->assertNotSo('changed_meanwhile', fn () => $this->desk->giveSecrets($account, ['token' => 'x'], null, 1, $this->owner));
        foreach ([["a\nb", 'secret_unfit:token'], ['شيء', 'secret_unfit:token'], ['', 'secret_unfit:token']] as [$wrong, $problem]) $this->assertNotSo($problem, fn () => $this->desk->giveSecrets($account, ['token' => $wrong], null, 2, $this->owner));
        $this->assertNotSo('no_such_secret', fn () => $this->desk->giveSecrets($account, ['other' => 'x'], null, 2, $this->owner));
        $this->assertNotSo('ends_in_the_past', fn () => $this->desk->giveSecrets($account, ['token' => 'x'], now()->subMinute()->toImmutable(), 2, $this->owner));

        // آخرُ يحلّ محلَّه، ونصُّ الأوّل يذهب من الجدول
        $this->desk->giveSecrets($account, ['token' => 'shp_second'], null, 2, $this->owner);
        self::assertNull($kept->fresh()->sealed);
        self::assertSame(['replaced', null], ConnectSecret::query()->orderBy('id')->pluck('ended_why')->all());

        $back = $this->desk->takeBackSecrets($account, $this->owner);
        self::assertSame(['needs_authority', 'taken_back'], [$back->state, $back->state_why]);
        self::assertSame(0, ConnectSecret::query()->whereNotNull('sealed')->count());
        self::assertSame(['drafted', 'secret_given', 'secret_given', 'secret_taken_back'], ConnectChange::query()->orderBy('id')->pluck('what')->all());

        // وفي سجلِّ التدقيق قيدٌ لكلٍّ منها، لشركة الحساب، بلا رابطٍ إلى سجلٍّ لا وجودَ له
        $trail = AuditEntry::query()->whereIn('action', [AccountDesk::AUDIT, AccountDesk::AUDIT_RIGHT])->get();
        self::assertSame([4, [(string) $this->ours->id], [null]], [$trail->count(), $trail->pluck('company_id')->unique()->values()->all(), $trail->pluck('record_id')->unique()->values()->all()]);
    }

    /** الحقُّ للمتجر الذي أُعطي له. لو أُشير به إلى آخرَ لرآه صاحبُه */
    #[Test]
    public function another_shop_ends_the_right_that_was_given_for_the_first(): void
    {
        $account = $this->ready();
        $account = $this->desk->change($account, 'اسمٌ آخر', null, 2, $this->owner);
        self::assertSame(['authorised', 'اسمٌ آخر', 1], [$account->state, $account->name, $this->rights()]);
        $account = $this->desk->change($account, null, ['shop' => 'their-shop'], 3, $this->owner);
        self::assertSame(['validated', 0], [$account->state, $this->rights()]);
        $this->assertNotSo('state', fn () => $this->desk->findSources($account, $this->owner));
        self::assertSame([], $this->sent);
    }

    #[Test]
    public function what_stands_in_the_account_is_found_and_a_person_says_whose_it_is(): void
    {
        $account = $this->ready();
        $found = $this->desk->findSources($account, $this->owner);
        self::assertSame([1, 0, ['read_orders', 'read_products'], []], [$found['found'], $found['elsewhere'], $found['reach']['told'], $found['reach']['too_wide']]);
        $row = ConnectSource::query()->sole();
        self::assertSame(['9001', '9001', 'found', (string) $this->ours->id, 'Asia/Kuwait'], [$row->source_key, $row->live_key, $row->state, $row->company_id, $row->zone]);
        $this->assertNotRead($row);

        $given = $this->give($row, $this->ours);
        self::assertSame(['given', (string) $this->ours->id, $row->id], [$given->state, $given->company_id, $given->id]);
        $this->takeIn($given, 'orders', [['key' => '1', 'seen_at' => '2026-12-20T10:00:00Z', 'state' => 'placed', 'placed_at' => '2026-12-20T10:00:00Z', 'currency' => 'KWD', 'total' => '5']]);

        // إلى شركةٍ أخرى: صفٌّ لها، وما قُرئ يبقى لمن قُرئ له
        $moved = $this->give($given, $this->ownBooks, 'Asia/Dubai');
        self::assertNotSame($row->id, $moved->id);
        self::assertSame([ConnectSource::ENDED, null, 'given_elsewhere'], [$row->fresh()->state, $row->fresh()->live_key, $row->fresh()->ended_why]);
        self::assertSame([(string) $this->ours->id], DB::table('fabric_orders')->pluck('company_id')->all());
        self::assertSame([$moved->id], ConnectSource::query()->where('company_id', $this->ownBooks->id)->pluck('id')->all());

        // إن نُظر فيه ثانيةً قيل إنّ شيئاً عند غيرنا
        $again = $this->desk->findSources($account, $this->owner);
        self::assertSame([1, 1], [$again['found'], $again['elsewhere']]);

        $ended = app(SourceDesk::class)->takeBack($moved, $this->owner);
        self::assertSame(['ended', 'given_back'], [$ended->state, $ended->ended_why]);
        self::assertSame([(string) $this->ours->id], ConnectSource::query()->where('state', 'found')->pluck('company_id')->all());
        $this->assertNotSo('source_is_over', fn () => app(SourceDesk::class)->takeBack($moved, $this->owner));
        self::assertSame(['drafted', 'secret_given', 'sources_looked_for', 'source_given', 'source_given', 'sources_looked_for', 'source_given_back'], ConnectChange::query()->orderBy('id')->pluck('what')->all());
    }

    #[Test]
    public function nobody_gives_a_source_to_a_company_they_may_not_give_one_to(): void
    {
        $this->desk->findSources($this->ready(), $this->owner);
        $source = ConnectSource::query()->sole();
        $looks = $this->personWith(['v' => 1], [$this->ours, $this->ownBooks]);

        foreach ([$this->theirs, $this->ownBooks, $this->twoBooks] as $other) $this->assertNotSo('company_out_of_reach', fn () => $this->give($source, $other, by: $this->ofOne));
        // شركةٌ قدرتُها مطفأة، ومن يرى الوحدةَ ولا يحمل المفتاح، ومن لا يدير شركةَ المصدر الآن
        $this->assertNotSo('company_out_of_reach', fn () => $this->give($source, $this->twoBooks, by: $this->insider));
        $this->assertNotSo('company_out_of_reach', fn () => $this->give($source, $this->ours, by: $looks));
        $this->assertNotSo('company_out_of_reach', fn () => $this->give($source, $this->theirs, by: $this->stranger));
        $this->assertNotSo('zone_missing', fn () => $this->give($source, $this->ours, 'Mars/Base', by: $this->ofOne));
        $this->assertNotSo('setting_unfit:currency', fn () => app(SourceDesk::class)->give($source, (string) $this->ours->id, 'UTC', 'kwd', $this->ofOne));
        self::assertSame(1, ConnectSource::query()->where('state', 'found')->count());

        $given = $this->give($source, $this->ours, by: $this->ofOne);
        $this->assertNotSo('company_out_of_reach', fn () => app(SourceDesk::class)->takeBack($given, $this->stranger));
        $this->assertNotSo('company_out_of_reach', fn () => app(SourceDesk::class)->takeBack($given, $looks));
        self::assertSame(ConnectSource::GIVEN, $given->fresh()->state);
    }

    /** من له أن ينظر يجد ولا يغيّر، وشركةٌ لا يعرفها ليست هناك */
    #[Test]
    public function another_company_is_not_there_and_the_key_is_asked_for(): void
    {
        $account = $this->ready();
        $this->desk->findSources($account, $this->owner);
        $source = ConnectSource::query()->sole();
        $looks = $this->personWith(['v' => 1], [$this->ours]);
        $nobody = $this->personWith([], [$this->ours]);

        foreach ([$this->stranger, $nobody] as $one) {
            $this->assertNotThere(fn () => Keepers::account($one, $account->id));
            $this->assertNotThere(fn () => Keepers::account($one, $account->id, isToChange: true));
            $this->assertNotThere(fn () => Keepers::source($one, $source->id));
        }
        self::assertTrue(Keepers::account($looks, $account->id)->is($account));
        $this->assertNotThere(fn () => Keepers::account($looks, $account->id, isToChange: true));
        $this->assertNotThere(fn () => Keepers::source($looks, $source->id));
        self::assertTrue(Keepers::account($this->ofOne, $account->id, isToChange: true)->is($account));
        self::assertTrue(Keepers::source($this->ofOne, $source->id)->is($source));

        // بقدرةٍ مطفأةٍ لا يدير أحدٌ شيئاً، ولو كان المالك
        $this->turn($this->ours, false);
        $this->assertNotThere(fn () => Keepers::account($this->owner, $account->id));
    }

    /** حقٌّ يستطيع أن يكتب هناك يُردّ، ولو لم يكن هنا ما يكتب به */
    #[Test]
    public function a_right_that_reaches_too_far_stops_the_account(): void
    {
        $account = $this->ready();
        $this->provider($this->shape('shape_shop'), ['granted' => [Http::response(['rights' => [['name' => 'read_orders'], ['name' => 'write_orders']]]), Http::response(['rights' => [['name' => 'read_orders']]])]]);
        $stopped = $this->desk->findSources($account, $this->owner);
        self::assertSame(['needs_authority', 'right_too_wide', ['write_orders'], 0], [$stopped['account']->state, $stopped['account']->state_why, $stopped['reach']['too_wide'], ConnectSource::query()->count()]);
        self::assertCount(1, $this->sent, 'لم يُسأل به غيرُ ذلك');
        $this->assertNotSo('state', fn () => $this->desk->findSources($account, $this->owner));

        $now = $this->desk->giveSecrets($account, ['token' => 'shp_narrow'], null, $stopped['account']->lock_version, $this->owner);
        self::assertSame('authorised', $now->state);
        $well = $this->desk->findSources($now, $this->owner);
        self::assertSame([['read_products'], 1], [$well['reach']['missing'], $well['found']]);
        self::assertSame(['read_orders'], ConnectSecret::query()->whereNull('ended_at')->sole()->scopes);
    }

    #[Test]
    public function what_a_provider_answers_is_told_in_words_and_changes_nothing(): void
    {
        $account = $this->ready();
        $this->provider($this->shape('shape_shop'), ['granted' => [Http::response('<html>login</html>', 200, ['Content-Type' => 'text/html'])]]);
        $not = $this->assertNotSo('not_an_answer', fn () => $this->desk->findSources($account, $this->owner));
        self::assertSame('ما ورد ليس رداً يحمل بيانات.', $not->getMessage());
        $now = $account->fresh();
        self::assertSame(['authorised', null, 'not_an_answer'], [$now->state, $now->answered_at, $now->failing_why]);
    }

    #[Test]
    public function a_right_given_on_the_page_of_the_provider(): void
    {
        $this->provider($this->shape('shape_ads'));
        $account = $this->desk->draft((string) $this->ours->id, 'shape_ads', 'إعلانات', [], $this->owner);
        $this->assertNotSo('secrets_of_the_application_first', fn () => $this->desk->consentPage($account, $this->owner));
        self::assertSame('validated', $this->desk->giveSecrets($account, ['client_id' => 'app-1', 'client_secret' => 'shh'], null, 1, $this->owner)->state);
        [$address, $asked] = $this->sentAway($account);
        self::assertSame('https://sign.shape-ads.example/authorize', $address);
        self::assertSame([Consent::wayBack(), 'ads.read', 'app-1', 'code', 'S256', 'offline'], [$asked['redirect_uri'], $asked['scope'], $asked['client_id'], $asked['response_type'], $asked['code_challenge_method'], $asked['access_type']]);
        self::assertStringContainsString($account->id, $asked['state']);

        // غيرُه، ومن جاء بكلمةٍ من عنده، يعودان بلا شيء، والكلمةُ تُستهلك
        $this->assertNotSo('consent_over', fn () => $this->desk->consented($account, $asked['state'], 'c', $this->ofOne));
        $this->assertNotSo('consent_over', fn () => $this->desk->consented($account, $asked['state'], 'c', $this->owner));
        $this->assertNotSo('consent_over', fn () => $this->desk->consented($account, "{$account->id}.x", 'c', $this->owner));
        self::assertSame([], $this->sent);

        // متأخّراً، و«لا» عند المزوّد
        [, $asked] = $this->sentAway($account);
        $this->travel(11)->minutes();
        $this->assertNotSo('consent_over', fn () => $this->desk->consented($account, $asked['state'], 'c', $this->owner));
        [, $asked] = $this->sentAway($account);
        $this->assertNotSo('consent_refused', fn () => $this->desk->consented($account, $asked['state'], null, $this->owner));

        // أكثرُ ممّا طُلب: لا يُحفظ منه شيء
        $this->provider($this->shape('shape_ads'), ['auth' => [Http::response(['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3_600, 'scope' => 'ads.read ads.other'])]]);
        [, $asked] = $this->sentAway($account);
        $this->assertNotSo('more_than_asked', fn () => $this->desk->consented($account, $asked['state'], 'c', $this->owner));
        self::assertSame(2, $this->rights());

        $this->provider($this->shape('shape_ads'));
        [, $asked] = $this->sentAway($account);
        $well = $this->desk->consented($account, $asked['state'], 'the-code', $this->owner);
        self::assertSame('authorised', $well->state);
        $exchanged = $this->sent[0]->data();
        self::assertSame(['authorization_code', 'the-code', Consent::wayBack()], [$exchanged['grant_type'], $exchanged['code'], $exchanged['redirect_uri']]);
        self::assertSame($asked['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $exchanged['code_verifier'], true)), '+/', '-_'), '='));
        self::assertStringNotContainsString('invented-', (string) json_encode([$well->load('secrets', 'changes'), DB::table('audits')->get()], JSON_THROW_ON_ERROR));

        // القصيرُ الذي جاء معه يُستعمل حالاً، ولا يُبدَّل شيءٌ ثانية
        self::assertSame(2, $this->desk->findSources($well, $this->owner)['found']);
        self::assertSame(['/token', '/v9/me', '/v9/accounts'], array_map(static fn ($one): string => (string) parse_url($one->url(), PHP_URL_PATH), $this->sent));
    }

    #[Test]
    public function a_server_of_ones_own_is_asked_for_by_one_and_let_through_by_another(): void
    {
        $hosts = app(HostDesk::class);
        $this->provider($this->shape('shape_prices'));
        $account = $this->desk->draft((string) $this->ours->id, 'shape_prices', 'أسعار', ['address' => 'prices.my-company.example'], $this->insider);
        $this->desk->giveSecrets($account, ['user' => 'reads', 'password' => 'shh'], null, 1, $this->insider);
        $this->assertNotSo('host_not_approved', fn () => $this->desk->findSources($account, $this->insider));
        $host = ConnectHost::query()->sole();
        self::assertSame(['prices.my-company.example', 'asked', (string) $this->insider->id, 'asked'], [$host->host, $host->state, $host->asked_by, $hosts->standingOf($account, $this->shape('shape_prices'))]);
        $this->assertNotSo('not_your_own', fn () => $hosts->decide($host, true, $this->insider));
        self::assertSame([], $this->sent);

        self::assertSame(['approved', (string) $this->owner->id], [$hosts->decide($host, true, $this->owner)->state, $host->fresh()->decided_by]);
        $this->desk->findSources($account, $this->insider);
        self::assertSame(['EUR', 'approved'], [ConnectSource::query()->sole()->currency, $hosts->standingOf($account, $this->shape('shape_prices'))]);
        $this->assertNotSo('already_decided', fn () => $hosts->decide($host, false, $this->owner));
        $this->assertNotSo('host_twice', fn () => $hosts->ask((string) $this->ours->id, 'PRICES.my-company.example', 'ثانية', $this->owner));
        foreach (['10.0.0.1', 'localhost', 'files.local', 'a.example:8080', 'https://a.example', '*.a.example', '[::1]'] as $wrong) $this->assertNotSo('host_unfit', fn () => $hosts->ask((string) $this->ours->id, $wrong, 'x', $this->owner));

        self::assertSame('taken_back', $hosts->takeBack($host, $this->owner)->state);
        self::assertSame('refused', $hosts->standingOf($account, $this->shape('shape_prices')));
        $this->assertNotSo('host_not_approved', fn () => $this->desk->findSources($account, $this->insider));
        // لشركةٍ أخرى الخادمُ نفسُه غيرُ معروف، ويُطلب من جديد
        self::assertSame('asked', $hosts->ask((string) $this->ownBooks->id, 'prices.my-company.example', 'لدفاترنا', $this->insider)->state);
        self::assertSame([HostDesk::AUDIT_ASKED, HostDesk::AUDIT_DECIDED, HostDesk::AUDIT_DECIDED, HostDesk::AUDIT_ASKED], AuditEntry::query()->where('action', 'like', '%خادم لمصدر%')->orderBy('id')->pluck('action')->all());
    }

    /** ما يُقال عن حقٍّ انتهى يوقف الحساب، ويبدأ به شخصٌ من جديد */
    #[Test]
    public function a_right_that_ended_waits_for_a_person(): void
    {
        $account = $this->ready();
        $this->desk->rightEnded($account);
        $now = $this->desk->rightEnded($account);
        self::assertSame(['needs_authority', Refused::AUTHORITY_ENDED, 3], [$now->state, $now->state_why, $now->lock_version]);
        self::assertSame(1, DB::table('connect_changes')->where('what', 'right_ended')->count());

        ConnectAccount::query()->update(['state' => ConnectAccount::DISCONNECTED]);
        $this->assertNotSo('account_is_over', fn () => $this->desk->giveSecrets($account, ['token' => 'x'], null, 3, $this->owner));
    }

    /** @param  array<string, string>  $settings */
    private function drafted(array $settings): ConnectAccount
    {
        return $this->desk->draft((string) $this->ours->id, 'shape_shop', 'متجرنا', $settings, $this->owner);
    }

    private function ready(): ConnectAccount
    {
        return $this->desk->giveSecrets($this->drafted(['shop' => 'my-shop']), ['token' => self::SECRET], null, 1, $this->owner);
    }

    private function give(ConnectSource $source, \App\Models\Company $to, string $zone = 'Asia/Kuwait', ?User $by = null): ConnectSource
    {
        return app(SourceDesk::class)->give($source, (string) $to->id, $zone, null, $by ?? $this->owner);
    }

    /** @return array{0: string, 1: array<string, string>} */
    private function sentAway(ConnectAccount $account): array
    {
        [$address, $query] = explode('?', $this->desk->consentPage($account, $this->owner));
        parse_str($query, $asked);

        return [$address, $asked];
    }

    private function rights(): int
    {
        return ConnectSecret::query()->whereNull('ended_at')->count();
    }

    private function assertNotRead(ConnectSource $source): void
    {
        try {
            SourceScope::of($source);
        } catch (LogicException) {
            $this->addToAssertionCount(1);

            return;
        }
        self::fail('مصدرٌ لا يخصّ أحداً أمكن أن يُقرأ');
    }

    private function assertNotThere(Closure $does): void
    {
        try {
            $does();
        } catch (NotFoundHttpException) {
            $this->addToAssertionCount(1);

            return;
        }
        self::fail('وُجد ما لا يجوز أن يُعرف');
    }
}
