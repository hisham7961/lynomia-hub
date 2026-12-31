<?php

namespace Tests\Feature\Connect\Screen;

use App\Models\Company;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectHost;
use App\Models\Connect\ConnectRefused;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Life\AccountDesk;
use App\Support\Connect\Life\SourceDesk;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\Stops;
use App\Support\Connect\Runs\StreamDesk;
use App\Support\Connect\Shown\AccountPage;
use App\Support\Connect\Shown\Connected;
use App\Support\Connect\Shown\SourcePage;
use App\Support\Connect\Shown\Steps;
use App\Support\Connect\Shown\WhatIsConnected;
use App\Support\Fabric\Contracts\Taking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\LivesWithAnAccount;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/**
 * ما تقوله صفحةُ «الموصلات» عن كلِّ حساب، والطريقُ إلى ربط واحدٍ كما هو في كلِّ خطوةٍ منه.
 *
 * أودو في شاشته «جودة المصادر»، وأسماءُ من يحمل أيَّ حقٍّ في شاشة الأدوار، والملفّاتُ لفريقها: حالاتُها في الأصل ليست هنا.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Center/WhatIsConnectedTest.php
 */
class WhatIsConnectedTest extends TestCase
{
    use LivesWithAnAccount;
    use PlaysReadings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheLife();
        $this->provider($this->shape('shape_shop'));
    }

    #[Test]
    public function a_system_is_called_well_only_after_a_reading_that_came_to_its_end(): void
    {
        [$account, , $stream] = $this->shopThatIsRead();
        $account->update(['answered_at' => now()]);
        $one = $this->row($account);
        self::assertSame(['unknown', 'never', false, false], [$one->state, $one->why, $one->isWell(), $one->needsSomebody()]);
        self::assertNull($one->until);
        self::assertSame(1, $one->missing['never']);
        $this->page()->assertSee('غير معروف بعد')->assertSee('لم تكتمل بعد: 1')->assertDontSee('>سليم<', false);

        $this->reads($stream);
        $one = $this->row($account);
        self::assertSame(['healthy', null, []], [$one->state, $one->why, $one->missing]);
        self::assertTrue($one->isWell());
        self::assertSame(route('connect.account', $account->id), $one->place());
        $this->page()->assertSee('>سليم<', false)->assertSee('مكتمل حتى')->assertDontSee('ينتظر خطوة');
    }

    /** قُرئ نوعٌ كاملاً ولم يأتِ دورُ غيره: لا يقال إنّه لم يُقرأ شيء، ولا إنّه بخير */
    #[Test]
    public function what_was_read_in_part_says_which_part(): void
    {
        [$account, $source, $stream] = $this->shopThatIsRead();
        $this->reads($stream);
        $this->streamOf($source, 'products');
        $one = $this->row($account);
        self::assertSame(['unknown', 'not_all_yet', 'wait', false], [$one->state, $one->why, $one->next, $one->isWell()]);
        self::assertNotNull($one->lastWholeAt);
        self::assertNull($one->until, 'لا يُقال «مكتمل حتى» عن حسابٍ فيه نوعٌ لم يكتمل');
        $this->page()->assertSee('بعض ما اختير لم تكتمل قراءته الأولى بعد.')->assertDontSee('ولم تكتمل أي قراءة بعد');
    }

    #[Test]
    public function what_needs_somebody_stands_first_with_the_one_next_step(): void
    {
        [$ends, , $stream] = $this->shopThatIsRead();
        $this->reads($stream);
        $draft = $this->accountOf($this->ours, 'shape_ads', ['name' => 'إعلاناتٌ مخترعة', 'state' => ConnectAccount::DRAFT]);
        self::assertFalse($this->row($ends)->needsSomebody());
        ConnectSecret::query()->where('connect_account_id', $ends->id)->update(['ends_at' => now()->addDays(6)->addHours(22)]);

        $all = $this->all();
        self::assertSame([true, true], array_map(static fn (Connected $one): bool => $one->needsSomebody(), $all));
        self::assertSame(['renew_the_right', 'finish_connecting'], [$this->row($ends)->next, $this->row($draft)->next]);
        // اليومُ يومُ المنشأة: اثنتان وعشرون ساعةً بعد ظهر غرينتش بعد منتصف الليل في الكويت
        $this->page()->assertSeeInOrder(['ينتظر خطوة', 'تنتهي الصلاحية', '2026-12-30', 'جدّد الصلاحية'])->assertSee('أكمل الربط');

        // ولا يُسكت عنه حيث اختلّ غيرُه
        app(Stops::class)->stop((string) $this->ours->id, $ends, 'يُجرد المتجر', null, $this->owner);
        $one = $this->row($ends);
        self::assertSame(['halted', 'let_go_on'], [$one->state, $one->next]);
        self::assertSame('2026-12-30', $one->rightEndsAt?->setTimezone('Asia/Kuwait')->toDateString());
        self::assertSame(route('connect.index').'#stops', $one->place());
        $this->page()->assertSeeInOrder(['القراءة موقوفة: حساب «'.$ends->name.'»', 'يُجرد المتجر', 'انظر في الإيقاف']);
    }

    #[Test]
    public function the_end_of_a_right_is_seen_a_week_before_although_nothing_was_read_yet(): void
    {
        [$waits] = $this->shopThatIsRead();
        self::assertSame('wait', $this->row($waits)->next);
        ConnectSecret::query()->where('connect_account_id', $waits->id)->update(['ends_at' => now()->addDays(6)]);
        self::assertSame(['unknown', 'renew_the_right'], [$this->row($waits)->state, $this->row($waits)->next]);
    }

    #[Test]
    public function a_company_sees_its_own_and_of_an_account_of_another_only_the_source_it_was_given(): void
    {
        [$account, $source] = $this->shopThatIsRead($this->ours, $this->ownBooks);
        $account->update(['name' => 'متجرُ الشركة الأخرى']);
        $foreign = $this->accountOf($this->theirs, 'shape_shop', ['name' => 'متجرُ الغرباء']);
        self::assertSame([$account->id], array_column($this->all($this->ours), 'account'));

        $theirs = $this->row($account, $this->ownBooks);
        self::assertSame([false, $source->name, route('connect.source', $source->id), null], [$theirs->isOurs, $theirs->name, $theirs->place(), $theirs->told()['account_id']]);
        // من لا يرى إلا الشركةَ التي أُسند إليها لا يقرأ اسمَ الحساب ولا يفتحه
        $reader = $this->personWith(['v' => 1, 'connect' => 1], [$this->ownBooks]);
        $this->actingAs($reader)->get(route('connect.index'))->assertOk()->assertSee($source->name)->assertSee('من حساب شركة أخرى')->assertDontSee('متجرُ الشركة الأخرى')->assertDontSee($foreign->name)
            ->assertDontSee(route('connect.account', $account->id));
        $this->get(route('connect.account', $account->id))->assertNotFound();
        $this->get(route('connect.source', $source->id))->assertOk()->assertDontSee('متجرُ الشركة الأخرى')->assertDontSee(route('connect.account', $account->id));
        // ومن يراهما يراه في كلتيهما باسم كلٍّ منهما
        $this->actingAs($this->insider)->get(route('connect.index'))->assertOk()->assertSee('متجرُ الشركة الأخرى')->assertSee($source->name)->assertSee($this->ownBooks->name_ar)->assertDontSee($foreign->name);
    }

    #[Test]
    public function what_nobody_lets_us_read_is_never_called_well_however_well_it_was_read_before(): void
    {
        [$account, , $stream] = $this->shopThatIsRead($this->ours, $this->ownBooks);
        $this->reads($stream);
        self::assertSame('healthy', $this->row($account, $this->ownBooks)->state);
        app(Stops::class)->stop((string) $this->ownBooks->id, null, 'يُجرد المتجر', null, $this->owner);
        $this->travel(9)->days();
        $one = $this->row($account, $this->ownBooks);
        // هي من أوقفته، فهي من تتركه يمضي
        self::assertSame(['halted', 'let_go_on', 1, false], [$one->state, $one->next, $one->missing['halted'], $one->isWell()]);

        [$held, $source, $orders] = $this->shopThatIsRead();
        $this->reads($orders);
        $source->update(['held_back_at' => now(), 'held_back_why' => ConnectSource::NOT_SEEN_AGAIN]);
        $one = $this->row($held);
        self::assertSame(['halted', 'source_held_back', 'look_into_the_account'], [$one->state, $one->why, $one->next]);

        // وبجانب ما يُقرأ هو جزءٌ ناقص
        $beside = $this->giveSource($held, $this->ours, key: '9002');
        $this->reads($this->streamOf($beside));
        self::assertSame(['degraded', 'source_held_back'], [$this->row($held)->state, $this->row($held)->why]);
    }

    #[Test]
    public function an_account_whose_sources_belong_to_other_companies_waits_for_nothing_here_and_counts_nothing_of_theirs(): void
    {
        [$account, , $stream] = $this->shopThatIsRead($this->ours, $this->ownBooks);
        $this->reads($stream);
        $one = $this->row($account);
        self::assertSame([Connected::NOT_HERE, 'not_here', null, [], []], [$one->state, $one->why, $one->next, $one->missing, $one->sources]);
        $reader = $this->onlyConnects();
        $this->actingAs($reader)->get(route('connect.index'))->assertOk()->assertSee('لا يُقرأ لهذه الشركة')->assertDontSee('ينتظر خطوة');
        $chosen = fn (): array => app(AccountPage::class)->of($this->again($account), $reader)['steps']['chosen'];
        self::assertSame(Steps::DONE, $chosen()['state']);
        self::assertStringContainsString('لا مصدر منه ينتمي إلى هذه الشركة', $chosen()['says']);

        // وحقُّه ما زال على هذه الشركة أن تجدّده: الآخرون يقرؤون به
        ConnectSecret::query()->where('connect_account_id', $account->id)->update(['ends_at' => now()->addDays(5)]);
        self::assertSame('renew_the_right', $this->row($account)->next);

        // ومتى كان لها مصدرٌ منه صار لها ما تختاره، وعُدّ وحدَه
        $own = $this->giveSource($account, $this->ours, key: '9002');
        self::assertSame(Steps::NOW, $chosen()['state']);
        $this->streamOf($own);
        self::assertSame(Steps::DONE, $chosen()['state']);
        self::assertStringContainsString('نوع واحد', $chosen()['says']);
    }

    #[Test]
    public function what_only_the_holder_of_an_account_can_put_right_is_asked_of_nobody_else_and_its_right_is_not_spoken_of(): void
    {
        [$account, $source, $stream] = $this->shopThatIsRead($this->ours, $this->ownBooks);
        $this->reads($stream);
        ConnectSecret::query()->where('connect_account_id', $account->id)->update(['ends_at' => now()->addDays(5)]);
        $its = fn (): Connected => $this->row($account, $this->ownBooks);
        $reader = $this->personWith(['v' => 1, 'connect' => 1], [$this->ownBooks]);
        self::assertSame(['healthy', false, null], [$its()->state, $its()->needsSomebody(), $its()->rightEndsAt]);
        $this->actingAs($reader)->get(route('connect.index'))->assertOk()->assertDontSee('الصلاحية');

        $stop = app(Stops::class)->stop((string) $this->ours->id, $account, 'يُجرد المتجر', null, $this->owner);
        self::assertSame(['halted', 'the_holder_acts', null, 1], [$its()->state, $its()->why, $its()->next, $its()->missing['halted']]);
        self::assertSame('let_go_on', $this->row($account)->next);
        // والإيقافُ إيقافُ شركةٍ لا يراها: لا سببُه ولا من أوقفه
        $this->get(route('connect.index'))->assertDontSee('يُجرد المتجر')->assertDontSee('ينتظر خطوة');

        app(Stops::class)->lift($stop, null, $this->owner);
        $this->again($account)->forceFill(['failing_since' => now(), 'failing_why' => 'authority_ended'])->save();
        self::assertSame(['failing', 'the_holder_acts', null], [$its()->state, $its()->why, $its()->next]);
        $this->get(route('connect.index'))->assertDontSee('الصلاحية');
        self::assertSame('renew_the_right', $this->row($account)->next);

        $this->again($account)->forceFill(['state' => ConnectAccount::NEEDS_AUTHORITY, 'failing_since' => null, 'failing_why' => null])->save();
        $page = app(SourcePage::class)->of($source->refresh(), $reader);
        self::assertSame('لا يُقرأ الآن الحساب الذي يوجد فيه هذا المصدر، ولا يغيّر ذلك إلا الشركة صاحبة الحساب.', $page['why_not']);
        self::assertNull($page['account']);
    }

    #[Test]
    public function the_day_a_system_goes_back_to_is_told_by_the_clock_of_its_source(): void
    {
        [$account, $source, $stream] = $this->shopThatIsRead();
        // أوّلُ كانون الأوّل يبدأ في الكويت التاسعةَ مساءَ ما قبله بغرينتش، وفي نيويورك الخامسةَ فجراً
        foreach (['Asia/Kuwait' => ['2026-11-30T21:00:00Z', '2026-12-23'], 'America/New_York' => ['2026-12-01T05:00:00Z', '2026-12-22']] as $zone => [$begins, $lastDay]) {
            $source->update(['zone' => $zone]);
            $stream->update(['from_day' => '2026-12-01', 'covers' => [[$begins, '2026-12-23T04:30:00Z']], 'whole_at' => now()]);
            self::assertSame('2026-12-01', $this->row($account)->told()['complete_from'], $zone);
            $covered = app(SourcePage::class)->of($source->refresh(), $this->owner)['streams'][0]['covered'];
            self::assertSame(['2026-12-01', $lastDay], [$covered['from']->toDateString(), $covered['to']->toDateString()], $zone);
        }
    }

    #[Test]
    public function with_nothing_connected_the_page_says_so_and_leads_to_the_first_step(): void
    {
        $this->actingAs($this->ofOne)->get(route('connect.index'))->assertOk()->assertSee('لم يُربط حساب بعد')->assertSee(route('connect.catalogue'));
        // ومن يقرأ ولا يغيّر لا يُقاد إلى بابٍ ليس له
        $this->actingAs($this->personWith(['v' => 1], [$this->ours]))->get(route('connect.index'))->assertOk()->assertSee('لم يُربط حساب بعد')->assertDontSee('ستُقاد خطوة خطوة')->assertDontSee('أوقف القراءة');
    }

    #[Test]
    public function each_step_of_connecting_says_what_is_done_what_that_proves_and_what_comes_next(): void
    {
        $desk = app(AccountDesk::class);
        $account = $desk->draft((string) $this->ours->id, 'shape_shop', 'متجرٌ مخترع', [], $this->owner);
        self::assertSame(['described' => 'now', 'right' => 'later', 'looked' => 'later', 'whose' => 'later', 'tried' => 'later', 'chosen' => 'later', 'on' => 'later'], $this->steps($account));

        $account = $desk->change($account, null, ['shop' => 'my-shop'], $account->lock_version, $this->owner);
        self::assertSame(['described' => 'done', 'right' => 'now'], array_slice($this->steps($account), 0, 2));
        $account = $desk->giveSecrets($account, ['token' => self::NEW_KEY], null, $account->lock_version, $this->owner);
        self::assertSame(['right' => 'done', 'looked' => 'now'], array_slice($this->steps($account), 1, 2));
        self::assertStringContainsString('ويُعرف هل تعمل عند النظر في الحساب', app(AccountPage::class)->of($account, $this->owner)['steps']['right']['says']);
        self::assertSame([], $this->sent, 'إلى هنا لم يُسأل المزوّدُ شيئاً');

        $desk->findSources($account, $this->owner);
        self::assertSame(['looked' => 'done', 'whose' => 'now'], array_slice($this->steps($account), 2, 2));
        $found = app(SourceDesk::class)->give(ConnectSource::query()->sole(), (string) $this->ours->id, 'Asia/Kuwait', null, $this->owner);
        self::assertSame(['whose' => 'done', 'tried' => 'now'], array_slice($this->steps($account), 3, 2));
        $this->moves()->test($this->again($account), null, null, $this->owner);
        self::assertSame(['tried' => 'done', 'chosen' => 'now', 'on' => 'later'], array_slice($this->steps($account), 4));
        app(StreamDesk::class)->choose($found, 'orders', true, null, null, $this->owner);
        self::assertSame(['chosen' => 'done', 'on' => 'now'], array_slice($this->steps($account), 5));
        $this->moves()->activate($this->again($account), $this->lock($account), $this->owner);
        self::assertSame(['done'], array_values(array_unique($this->steps($account))));
    }

    #[Test]
    public function a_server_somebody_named_waits_for_a_second_person_and_the_way_goes_on_beside_it(): void
    {
        $typed = array_map(static fn (array $one): string => (string) ($one['example'] ?? $one['one_of'][0]), $this->shape('shape_prices')->settings);
        $account = app(AccountDesk::class)->draft((string) $this->ours->id, 'shape_prices', 'أسعارُنا', $typed, $this->owner);
        $host = ConnectHost::query()->sole();
        self::assertSame(['server' => 'waits', 'right' => 'now'], array_slice($this->steps($account), 1, 2));
        $host->update(['state' => ConnectHost::APPROVED, 'decided_by' => $this->insider->id, 'decided_at' => now()]);
        self::assertSame('done', $this->steps($account)['server']);
    }

    #[Test]
    public function what_a_page_of_an_account_tells_beside_comes_in_words_and_of_that_account_alone(): void
    {
        [$one, $source] = $this->shopThatIsRead();
        $other = $this->accountOf($this->ours, 'shape_shop');
        ConnectRefused::query()->create(['company_id' => $this->ours->id, 'connect_account_id' => $one->id, 'connect_source_id' => $source->id, 'dataset' => 'orders', 'key' => '7', 'why' => 'field_missing', 'field' => 'total', 'first_at' => now(), 'last_at' => now()]);
        $page = app(AccountPage::class);
        self::assertSame(['طلبات المتجر', 1], array_values(Arr::only($page->of($one, $this->owner)['aside'][0], ['dataset', 'count'])));
        self::assertSame([], $page->of($other, $this->owner)['aside']);
        self::assertSame('الإجمالي', app(SourcePage::class)->of($source, $this->owner)['refused'][0]['field']);
        $this->actingAs($this->owner)->get(route('connect.source', $source->id))->assertOk()->assertSee('صفوف لم تُدخل')->assertSee('الإجمالي')->assertDontSee('field_missing');
    }

    /** @return list<Connected> */
    private function all(Company ...$companies): array
    {
        return app(WhatIsConnected::class)->of(array_map(static fn (Company $one): string => (string) $one->id, $companies === [] ? [$this->ours] : $companies));
    }

    private function row(ConnectAccount $account, ?Company $company = null): Connected
    {
        $found = array_values(array_filter($this->all($company ?? $this->ours), static fn (Connected $one): bool => $one->account === (string) $account->id));
        self::assertCount(1, $found);

        return $found[0];
    }

    private function page(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->owner)->get(route('connect.index', ['company' => $this->ours->id]))->assertOk();
    }

    private function reads(ConnectStream $stream): void
    {
        $this->carry(app(RunDesk::class)->ask($this->now($stream), Taking::INCREMENTAL));
    }

    /** @return array<string, string> */
    private function steps(ConnectAccount $account): array
    {
        return array_map(static fn (array $one): string => $one['state'], app(AccountPage::class)->of($this->again($account), $this->owner)['steps']);
    }
}
