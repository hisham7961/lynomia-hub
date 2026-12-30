<?php

namespace Tests\Feature\Connect;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectChange;
use App\Models\Connect\ConnectEvidence;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\User;
use App\Support\Connect\Contracts\Page;
use App\Support\Connect\Contracts\ReadsASource;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\Wanted;
use App\Support\Connect\Life\AccountDesk;
use App\Support\Connect\Life\Proof;
use App\Support\Connect\Life\SourceDesk;
use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\LivesWithAnAccount;
use Tests\TestCase;

/**
 * الحسابُ من أوّل صفحةٍ منه إلى آخر يوم: يُجرَّب ويُشغَّل ويُوقَف ويُستأنَف ويُفصَل، ولا يتقدّم إلا بما قُرئ حقّاً.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Life/FromTheFirstPageToTheLastDayTest.php، بلا العناوين:
 * تفحصها اختباراتُ الشاشة. وملفُّ التشخيص والعملُ بنسخٍ أخرى لم يُنقلا.
 */
class FromTheFirstPageToTheLastDayTest extends TestCase
{
    use LivesWithAnAccount;
    use RefreshDatabase;

    private AccountDesk $desk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheLife();
        $this->provider($this->shape('shape_shop'));
        $this->desk = app(AccountDesk::class);
    }

    #[Test]
    public function an_account_is_described_given_its_right_tried_and_switched_on(): void
    {
        $account = $this->desk->draft((string) $this->ours->id, 'shape_shop', 'متجرٌ مخترع', ['shop' => 'my-shop'], $this->owner);
        $this->assertNotSo('not_before_a_right', fn () => $this->moves()->test($account, null, null, $this->owner));
        $account = $this->desk->giveSecrets($account, ['token' => self::NEW_KEY], null, $account->lock_version, $this->owner);
        $this->assertNotSo('needs_a_source', fn () => $this->moves()->test($account, null, null, $this->owner));
        $this->desk->findSources($account, $this->owner);
        app(SourceDesk::class)->give(ConnectSource::query()->sole(), (string) $this->ours->id, 'Asia/Kuwait', null, $this->owner);
        $this->assertNotSo('test_first', fn () => $this->moves()->activate($account, $this->lock($account), $this->owner));

        ['account' => $tried, 'page' => $page, 'change' => $change] = $this->moves()->test($account, null, null, $this->owner);
        self::assertSame([ConnectAccount::TESTED, 'orders'], [$tried->state, $page['dataset']]);
        self::assertGreaterThan(0, $page['taken']);
        self::assertNotSame([], $page['rows']);
        self::assertSame(0, DB::table('fabric_records')->count(), 'صفحةُ التجربة لا تُحفظ في مكان');

        $this->assertNotSo('changed_meanwhile', fn () => $this->moves()->activate($tried, $tried->lock_version - 1, $this->owner));
        $on = $this->moves()->activate($tried, $tried->lock_version, $this->owner);
        self::assertSame(ConnectAccount::ACTIVE, $on->state);
        $this->assertNotSo('active_already', fn () => $this->moves()->activate($on, $on->lock_version, $this->owner));

        // من نظر يقول إنّه صحيح. وحسابُ التجربة عند المزوّد لا يُثبت حقيقيّاً
        foreach ([1, 2] as $_) $this->confirm($on, $change, isTrial: true);
        $proof = ConnectEvidence::query()->sole();
        self::assertSame([ConnectEvidence::SANDBOX, 'orders', (string) $this->owner->id, $this->shape('shape_shop')->digest()], [$proof->kind, $proof->dataset, $proof->confirmed_by, $proof->manifest_digest]);
        self::assertStringNotContainsString(self::NEW_KEY, (string) json_encode([$page, $on->load('changes', 'secrets', 'sources'), DB::table('audits')->get()], JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function a_box_that_may_stay_empty_is_left_empty_and_one_that_is_needed_is_not(): void
    {
        $this->aNewerVersion(static fn (array $told): array => [...$told, 'settings' => [...$told['settings'], ['key' => 'zone', 'names' => ['en' => 'Zone', 'ar' => 'المنطقة'], 'is' => 'zone', 'optional' => true]]]);
        $this->desk = app(AccountDesk::class);
        // النموذجُ يرسل كلَّ خاناته، والفارغةُ تصل فارغة
        $account = $this->desk->draft((string) $this->ours->id, 'shape_shop', 'الأوّل', ['shop' => 'my-shop', 'zone' => ''], $this->owner);
        self::assertSame(['validated', ['shop' => 'my-shop']], [$account->state, $account->settings]);
        $renamed = $this->desk->change($account, 'الثاني', ['shop' => 'my-shop', 'zone' => null], 1, $this->owner);
        self::assertSame(['الثاني', 'validated'], [$renamed->name, $renamed->state]);
        $this->assertNotSo('setting_unfit:shop', fn () => $this->desk->change($account, null, ['shop' => '', 'zone' => ''], 2, $this->owner));
        $this->assertNotSo('setting_unfit:zone', fn () => $this->desk->change($account, null, ['shop' => 'my-shop', 'zone' => 'Mars/Base'], 2, $this->owner));
    }

    #[Test]
    public function what_was_read_too_long_ago_or_came_empty_proves_nothing(): void
    {
        [$account] = $this->shopThatIsRead();
        $this->provider($this->shape('shape_shop'), ['orders' => [Http::response(['orders' => []])]]);
        $empty = $this->tried($account);
        self::assertSame(0, $empty['page']['taken']);
        $this->assertNotSo('nothing_to_confirm', fn () => $this->confirm($account, $empty['change']));

        $this->provider($this->shape('shape_shop'));
        $change = $this->tried($account)['change'];
        $this->travel(25)->hours();
        $this->assertNotSo('page_is_old', fn () => $this->confirm($account, $change));
        self::assertSame(0, ConnectEvidence::query()->count());
    }

    #[Test]
    public function a_page_of_a_trial_proves_a_trial_and_none_is_proof_once_the_account_is_another(): void
    {
        [$account] = $this->shopThatIsRead();
        $account->update(['settings' => ['shop' => 'sandbox']]);
        // آخرُ صفحةٍ من القائمة: الأولى تقود إلى عنوان المتجر الحقيقيّ
        $this->provider($this->shape('shape_shop'), ['orders' => [self::fromFile(base_path('tests/Fixtures/connect/_shape/shape_shop'), 'orders', 2)]]);
        $change = $this->tried($account)['change'];
        $this->confirm($account, $change);
        self::assertSame(ConnectEvidence::SANDBOX, ConnectEvidence::query()->sole()->kind, 'ولو قال الشخصُ إنّه حقيقيّ');

        $this->desk->change($account, null, ['shop' => 'my-shop'], $this->lock($account), $this->owner);
        $this->assertNotSo('changed_since_it_came', fn () => $this->confirm($account, $change));

        // وكذلك بحقٍّ آخر، وبسطرٍ ليس تجربة، وبسطر حسابٍ آخر
        $this->provider($this->shape('shape_shop'));
        [$second] = $this->shopThatIsRead($this->theirs);
        $change = $this->tried($second)['change'];
        $this->assertNotSo('nothing_was_read', fn () => $this->confirm($account, $change));
        $given = $this->desk->giveSecrets($second, ['token' => self::NEW_KEY], null, $this->lock($second), $this->owner);
        $this->assertNotSo('changed_since_it_came', fn () => $this->confirm($second, $change));
        $this->assertNotSo('nothing_was_read', fn () => $this->confirm($given, ConnectChange::query()->where('what', 'secret_given')->sole()->id));
        self::assertSame(1, ConnectEvidence::query()->count());
    }

    #[Test]
    public function only_whoever_had_a_page_brought_and_saw_its_rows_says_that_it_is_right(): void
    {
        [$account] = $this->shopThatIsRead();
        // يربط ولا يرى صفوفَ متاجرها: ما جاء لا يُعرض عليه، فلا يقول عنه شيئاً
        $who = $this->onlyConnects();
        $unseen = $this->tried($account, by: $who)['change'];
        $this->assertNotSo('page_not_seen', fn () => $this->confirm($account, $unseen, by: $who));

        $seen = $this->tried($account)['change'];
        $this->assertNotSo('page_not_seen', fn () => $this->confirm($account, $seen, by: $who));
        self::assertSame(ConnectEvidence::LIVE, $this->confirm($account, $seen)->kind);
        self::assertSame((string) $this->owner->id, ConnectEvidence::query()->sole()->confirmed_by);
    }

    /** ما في مصدرِ شركةٍ أخرى لا يُعرض على من يدير الحسابَ وحدَه */
    #[Test]
    public function rows_of_another_company_are_not_shown_to_whoever_holds_the_account(): void
    {
        [$account] = $this->shopThatIsRead($this->ours, $this->ownBooks);
        ['page' => $page, 'change' => $change] = $this->tried($account);
        self::assertFalse(app(Proof::class)->isShownTo($this->owner, $account, $page['source'], 'orders'));
        $this->assertNotSo('page_not_seen', fn () => $this->confirm($account, $change));
    }

    /** بعضُهم يكتب تقريراً أوّلاً. طلبُه لا يُثبت شيئاً، ومن جرّب ثانيةً لا يطلب آخر */
    #[Test]
    public function a_report_that_is_not_ready_proves_nothing_and_is_asked_for_again_where_it_stands(): void
    {
        [$account] = $this->shopThatIsRead();
        $account->update(['state' => ConnectAccount::AUTHORISED, 'proven_at' => null]);
        $reader = new class implements ReadsASource
        {
            /** @var list<array<string, mixed>|null> */
            public array $from = [];

            public function pages(ConnectSource $source, string $dataset, Wanted $wanted): Generator
            {
                $this->from[] = $wanted->cursor;

                yield count($this->from) < 3 ? new Page([], [], ['at' => ['report' => 'r1']], false, isWaiting: true) : new Page([], [], null, true);
            }
        };
        $this->app->instance(ReadsASource::class, $reader);

        foreach ([1, 2] as $_) {
            $this->assertNotSo('report_not_ready', fn () => $this->tried($account));
            self::assertSame([ConnectAccount::AUTHORISED, null], [$this->again($account)->state, $this->again($account)->proven_at]);
        }

        $this->assertNotSo('test_first', fn () => $this->moves()->activate($account, $this->lock($account), $this->owner));
        self::assertSame(ConnectAccount::TESTED, $this->tried($account)['account']->state);
        $this->tried($account);
        self::assertSame([null, ['at' => ['report' => 'r1']], ['at' => ['report' => 'r1']], null], $reader->from);
    }

    #[Test]
    public function an_account_that_goes_on_stands_as_it_stood_before_the_pause(): void
    {
        [$account, $source] = $this->shopThatIsRead();
        $account->update(['state' => ConnectAccount::TESTED]);
        $this->paused($account);
        self::assertSame([ConnectAccount::TESTED, null], [$this->resumed($account)->state, $this->again($account)->state_why]);
        $this->moves()->activate($account, $this->lock($account), $this->owner);

        // كان يُقرأ، وفي هذه الأثناء أُخذ ما يقرؤه من شركته
        $this->paused($account);
        app(SourceDesk::class)->takeBack($source, $this->owner);
        self::assertSame([ConnectAccount::TESTED, 'needs_a_source'], [$this->resumed($account)->state, $this->again($account)->state_why]);
        $this->assertNotSo('needs_a_source', fn () => $this->moves()->activate($account, $this->lock($account), $this->owner));
        app(SourceDesk::class)->give(ConnectSource::query()->where('state', ConnectSource::FOUND)->sole(), (string) $this->ours->id, 'Asia/Kuwait', null, $this->owner);
        self::assertNull($this->again($account)->state_why);
        self::assertSame(ConnectAccount::ACTIVE, $this->moves()->activate($account, $this->lock($account), $this->owner)->state);
    }

    #[Test]
    public function a_paused_account_asks_nothing_and_goes_on_only_while_its_right_holds(): void
    {
        [$account, , $stream] = $this->shopThatIsRead();
        $seen = $account->lock_version;
        $this->assertNotSo('reason_missing', fn () => $this->moves()->pause($account, ' ', $seen, $this->owner));
        $this->assertNotSo('key_in_reason', fn () => $this->moves()->pause($account, 'المفتاح ghp_0123456789abcdefghijklmnopqrstuvwxyzAB', $seen, $this->owner));
        $this->assertNotSo('reason_too_long', fn () => $this->moves()->pause($account, str_repeat('س', 301), $seen, $this->owner));
        $this->assertNotSo('not_paused', fn () => $this->resumed($account));
        self::assertSame(ConnectAccount::PAUSED, $this->paused($account)->state);
        $this->assertNotSo('paused_now', fn () => $this->tried($account));
        $this->assertNotSo('paused_now', fn () => $this->paused($account));
        self::assertSame([], $this->sent);

        self::assertSame(ConnectAccount::ACTIVE, $this->resumed($account)->state);
        self::assertTrue(ConnectStream::query()->findOrFail($stream->id)->next_at->lessThanOrEqualTo(now()), 'ما فات يُسأل عنه حالاً');

        $this->paused($account);
        ConnectSecret::query()->where('connect_account_id', $account->id)->update(['ends_at' => now()->subMinute()]);
        self::assertSame(ConnectAccount::NEEDS_AUTHORITY, $this->resumed($account)->state);
        self::assertSame(['activated', 'paused', 'resumed', 'paused', 'resumed'], $this->linesOf($account));
    }

    #[Test]
    public function an_account_that_is_ended_forgets_its_right_and_keeps_what_it_brought(): void
    {
        [$account, $source, $stream] = $this->shopThatIsRead($this->ours, $this->ownBooks);
        $this->takeIn($source, 'orders', [['key' => '1', 'seen_at' => '2026-12-20T10:00:00Z', 'state' => 'placed', 'placed_at' => '2026-12-20T10:00:00Z', 'currency' => 'KWD', 'total' => '5']]);
        $over = $this->moves()->disconnect($account, 'أُغلق المتجر', $account->lock_version, $this->owner);
        self::assertSame(ConnectAccount::DISCONNECTED, $over->state);

        $secret = ConnectSecret::query()->sole();
        self::assertNull(DB::table('connect_secrets')->value('sealed'));
        self::assertNotNull($secret->ended_at);
        self::assertSame([ConnectSource::ENDED, 'disconnected', null], [$source->fresh()->state, $source->fresh()->ended_why, $source->fresh()->live_key]);
        self::assertSame([false, null], [$stream->fresh()->is_on, $stream->fresh()->next_at]);
        self::assertSame([(string) $this->ownBooks->id], DB::table('fabric_orders')->pluck('company_id')->all(), 'ما قُرئ يبقى لمن قُرئ له');

        $lock = $over->lock_version;
        foreach ([
            fn () => $this->tried($account),
            fn () => $this->moves()->pause($account, 'ثانية', $lock, $this->owner),
            fn () => $this->moves()->activate($account, $lock, $this->owner),
            fn () => $this->moves()->disconnect($account, 'ثانية', $lock, $this->owner),
            fn () => $this->moves()->renew($account, ['token' => self::NEW_KEY], null, $lock, $this->owner),
        ] as $does) $this->assertNotSo('account_is_over', $does);
        // وفي سجلّ الشركة التي كان المصدرُ لها أنّه انتهى، ولا يسمّي السطرُ من يملك الحساب
        $told = DB::table('audits')->where('action', SourceDesk::AUDIT_ENDED)->get();
        self::assertSame([(string) $this->ownBooks->id], $told->pluck('company_id')->all());
        self::assertStringNotContainsString((string) $this->ours->id, (string) $told->sole()->after);
    }

    #[Test]
    public function a_connector_that_is_not_kept_up_leads_its_accounts_to_another(): void
    {
        [$account] = $this->shopThatIsRead();
        [$other] = $this->connected($this->shape('shape_ads'), $this->ours);
        [$foreign] = $this->connected($this->shape('shape_ads'), $this->theirs);
        $retire = fn (?ConnectAccount $to): ConnectAccount => $this->moves()->retire($account, $to, $this->lock($account), $this->owner);
        $this->assertNotSo('connector_is_kept_up', fn () => $retire(null));
        $this->aNewerVersion(static fn (array $told): array => ['retired' => ['en' => 'The shop closed its interface.', 'ar' => 'أغلق المتجر واجهته.', 'to' => 'shape_ads']] + $told);
        $this->desk = app(AccountDesk::class);

        // الحسابُ على النسخة التي قبلها، ويُقال له ذلك
        self::assertSame(1, $account->manifest_version);
        self::assertSame('shape_ads', $this->desk->retired($account)?->leadsTo());
        foreach ([$account, $foreign] as $wrong) $this->assertNotSo('goes_on_with_none', fn () => $retire($wrong));
        self::assertSame(ConnectAccount::RETIRED, $retire($other)->state);
        self::assertSame(['activated', 'retired'], $this->linesOf($account));
        // وموصلٌ أُغلق لا يبدأ عليه حساب
        $this->assertNotSo('unknown_provider', fn () => $this->desk->draft((string) $this->ours->id, 'shape_shop', 'جديد', ['shop' => 'my-shop'], $this->owner));
    }

    /** ما يقوله السجلُّ: ما فُعل ومن فعله، ولا قيمةَ لسرٍّ ولا لإعداد */
    #[Test]
    public function every_move_leaves_a_line_with_who_did_it_and_no_secret(): void
    {
        [$account] = $this->shopThatIsRead();
        $told = $this->moves()->rotate($account, ['token' => self::NEW_KEY], null, $account->lock_version, $this->owner);
        self::assertSame([null, ConnectAccount::ACTIVE], [$told['stopped'], $told['account']->state]);
        $this->paused($account);
        $this->moves()->disconnect($account, 'أُغلق المتجر', $this->lock($account), $this->owner);
        self::assertSame(['activated', 'secret_given', 'sources_looked_for', 'tested', 'activated', 'right_renewed', 'paused', 'disconnected'], $this->linesOf($account));
        self::assertSame([(string) $this->owner->id], ConnectChange::query()->pluck('by')->unique()->values()->all());
        $written = (string) json_encode([DB::table('connect_changes')->get(), DB::table('audits')->get(), DB::table('connect_accounts')->get(), DB::table('connect_secrets')->get()], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::NEW_KEY, $written);
        self::assertStringNotContainsString("invented-token-of-{$account->id}", $written);
    }

    /** @return array{account: ConnectAccount, page: array<string, mixed>, change: int} */
    private function tried(ConnectAccount $account, ?User $by = null): array
    {
        return $this->moves()->test($account, null, null, $by ?? $this->owner);
    }

    private function confirm(ConnectAccount $account, int $change, bool $isTrial = false, ?User $by = null): ConnectEvidence
    {
        return app(Proof::class)->confirm($account, ConnectChange::query()->findOrFail($change), $isTrial, $by ?? $this->owner);
    }

    private function paused(ConnectAccount $account): ConnectAccount
    {
        return $this->moves()->pause($account, 'المتجرُ ينتقل', $this->lock($account), $this->owner);
    }

    private function resumed(ConnectAccount $account): ConnectAccount
    {
        return $this->moves()->resume($account, $this->lock($account), $this->owner);
    }
}
