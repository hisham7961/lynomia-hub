<?php

namespace Tests\Feature\Connect;

use App\Models\Company;
use App\Models\Connect\ConnectHookRefusal;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Life\AccountDesk;
use App\Support\Connect\Life\SourceDesk;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Manifest\ManifestCheck;
use App\Support\Connect\Runs\ClockSetBack;
use App\Support\Connect\Runs\Gone;
use App\Support\Connect\Runs\Its;
use App\Support\Platform\CompanyFeatures;
use App\Support\Fabric\FactScope;
use App\Support\Platform\SchemaCache;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\KnocksWithMessages;
use Tests\TestCase;

/** ما يحيط بما في `Review22`: الحدُّ الآخرُ لكلِّ إصلاح، فلا يُصلَح عيبٌ بعيبٍ مقابلَه */
class WhatTheReviewFoundStaysFixedTest extends TestCase
{
    use KnocksWithMessages;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheDoors();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 09:00:00', 'UTC'));
    }

    // ── شركةٌ حُذفت ──

    public function test_شركة_حذفت_لا_تعد_مفعلة_عند_اي_سائل_وتعود_كما_كانت_حين_تسترجع(): void
    {
        $on = fn (): array => [CompanyFeatures::on(FactScope::FEATURE, (string) $this->ours->id), in_array((string) $this->ours->id, CompanyFeatures::onlyEnabled(FactScope::FEATURE), true), in_array((string) $this->ours->id, CompanyFeatures::onlyEnabled(FactScope::FEATURE, [(string) $this->ours->id]), true)];
        $this->turn($this->ours, true);
        $this->assertSame([true, true, true], $on());

        $this->ours->delete();
        $this->assertSame([false, false, false], $on());

        Company::withTrashed()->findOrFail($this->ours->id)->restore();
        $this->assertSame([true, true, true], $on());
    }

    // ── رسالةٌ والقراءةُ مطفأة ──

    public function test_رسالة_والقراءة_مطفأة_تعد_ان_صح_توقيعها_وتجاب_كعنوان_لا_وجود_له(): void
    {
        [, $door, $secret] = $this->doorOf($this->ours);
        $this->turn($this->ours, false);

        $nowhere = $this->knock(str_repeat('x', strlen(basename((string) $door->address))), $secret, '{"id":1}')->assertNotFound()->getContent();
        $off = $this->knock($door, $secret, '{"id":2}', ['X-Shop-Message' => 'm-2'])->assertNotFound()->getContent();
        $this->assertSame($nowhere, $off);
        $this->knock($door, 'not-the-secret', '{"id":3}', ['X-Shop-Message' => 'm-3']);

        $this->assertSame(1, (int) ConnectHookRefusal::query()->where('why', ConnectHookRefusal::TURNED_OFF)->sum('times'));
        $this->assertSame(0, DB::table('connect_deliveries')->count());
    }

    // ── ساعةٌ صُحِّحت ──

    public function test_ساعة_صحيحة_لا_يصلح_فيها_شيء(): void
    {
        [$source] = $this->readFrom($this->ours, as: ['next_at' => now()->addDay(), 'every_minutes' => 1_440, 'mark_at' => now()->addMinutes(2), 'asked_at' => now()]);
        $before = DB::table('connect_streams')->where('connect_source_id', $source->id)->first();

        $this->assertSame(0, app(ClockSetBack::class)->mend([(string) $this->ours->id]));
        $this->assertEquals($before, DB::table('connect_streams')->where('connect_source_id', $source->id)->first());
    }

    public function test_ساعة_صححت_تعيد_العلامة_الى_ما_قبلها_ولا_تنسى_ما_قرئ_حقا(): void
    {
        [$source] = $this->readFrom($this->ours, as: []);
        $at = CarbonImmutable::now();
        $stream = ConnectStream::query()->where('connect_source_id', $source->id)->firstOrFail();
        $stream->update(['mark_at' => $at->addDays(30), 'asked_at' => $at->addDays(30), 'next_at' => $at->addDays(30), 'covers' => [[$at->subDays(20)->toIso8601String(), $at->addDays(30)->toIso8601String()]]]);
        $run = ConnectRun::query()->create(['company_id' => $source->company_id, 'connect_source_id' => $source->id, 'connect_stream_id' => $stream->id, 'connect_account_id' => $source->connect_account_id, 'lane' => ConnectRun::NEWS, 'mode' => 'incremental', 'state' => ConnectRun::WHOLE,
            'since_at' => $at->subHour(), 'began_at' => $at->addDays(30), 'ended_at' => $at->addDays(30)]);

        $this->assertSame(1, app(ClockSetBack::class)->mend([(string) $source->company_id]));

        $now = $stream->refresh();
        $this->assertSame([$at->subHour()->toDateTimeString(), $at->toDateTimeString(), $at->toDateTimeString()], [$now->mark_at?->toDateTimeString(), $now->next_at?->toDateTimeString(), $now->asked_at?->toDateTimeString()]);
        $this->assertCount(1, (array) $now->covers);
        $this->assertTrue(CarbonImmutable::parse($now->covers[0][0])->equalTo($at->subDays(20)) && CarbonImmutable::parse($now->covers[0][1])->equalTo($at->subHour()));
        $this->assertTrue($run->refresh()->ended_at?->lessThanOrEqualTo($at));
        $this->assertSame(0, app(ClockSetBack::class)->mend([(string) $source->company_id]), 'ما أُصلح لا يُصلح ثانية');
    }

    // ── حقٌّ يبلغ ستّين يوماً ──

    public function test_ستون_يوما_بلا_الحق_وعشر_سنين_به_وما_لا_يعرف_لا_يظن_به_اكثر(): void
    {
        $shopify = Manifest::of(require resource_path('connect/shopify.php'));
        [$account] = $this->connected($shopify, $this->ours);
        $back = fn (string $of): int => app(Its::class)->reads($account, $of)->daysBack;
        $says = fn (?array $scopes) => ConnectSecret::query()->where('connect_account_id', $account->id)->whereNull('ended_at')->get()->each->update(['scopes' => $scopes]);

        $says(['read_orders']);
        $this->assertSame([60, 60], [$back('orders'), $back('returns')]);
        // وطلبٌ قديمٌ لا يذكره المزوّدُ بهذا الحقّ لا يُقال إنّه ذهب
        $compares = fn (): bool => Gone::isAsked(new ConnectRun(['mode' => 'reconcile']), app(Its::class)->reads($account, 'orders'));
        $this->assertFalse($compares());
        $says(['read_orders', 'read_all_orders']);
        $this->assertTrue($compares());
        $this->assertSame([3650, 3650], [$back('orders'), $back('returns')]);
        $says(null);
        $this->assertSame(60, $back('orders'));
    }

    /** @return iterable<string, array{0: string, 1: callable(array<string, mixed>): array<string, mixed>, 2: string}> */
    public static function wrongManifests(): iterable
    {
        $days = static fn (mixed $without): callable => static function (array $told) use ($without): array {
            $told['datasets']['orders']['days']['without'] = $without;

            return $told;
        };
        yield 'أكثرُ ممّا يعود به' => ['shopify', $days(['right' => 'x', 'back' => 9999]), 'days.without'];
        yield 'بلا اسم حقّ' => ['shopify', $days(['back' => 60]), 'days.without'];
        yield 'كلمةٌ زائدة' => ['shopify', $days(['right' => 'x', 'back' => 60, 'why' => 'y']), 'days.without'];
        $also = static fn (mixed $also): callable => static function (array $told) use ($also): array {
            $told['datasets']['work_items']['pages']['also_at'] = $also;

            return $told;
        };
        yield 'نمطٌ في أيِّ موضع' => ['github', $also(['asked' => '~^/repos/[^/]+/[^/]+(?=/)~', 'told' => '~/repositories/\d+~']), 'also_at'];
        yield 'نمطٌ واحد' => ['github', $also(['asked' => '~^/repos/[^/]+/[^/]+(?=/)~']), 'also_at'];
    }

    #[DataProvider('wrongManifests')]
    public function test_بيان_يكتبها_خطأ_يرد(string $which, callable $changed, string $at): void
    {
        $told = require resource_path("connect/{$which}.php");
        $this->assertSame([], ManifestCheck::problems($told));
        $faults = ManifestCheck::problems($changed($told));
        $this->assertNotSame([], array_filter($faults, static fn (mixed $one): bool => str_contains((string) json_encode($one, JSON_UNESCAPED_SLASHES), $at)), (string) json_encode($faults));
    }

    // ── الشيفرةُ قبل الترحيل ──

    public function test_المصدر_يحفظ_ويسند_ويعرض_قبل_ان_يرحل_عموده(): void
    {
        if (DB::getDriverName() !== 'sqlite') $this->markTestSkipped('تغييرُ الجداول يُودع معاملةَ الاختبار على MySQL');
        Schema::table('connect_sources', fn ($t) => $t->dropColumn('told'));
        SchemaCache::flush();
        $this->provider($this->shape('shape_shop'));
        $desk = app(AccountDesk::class);
        $account = $desk->draft((string) $this->ours->id, 'shape_shop', 'متجر', ['shop' => 'my-shop'], $this->owner);
        $account = $desk->giveSecrets($account, ['token' => 'shp_invented_4f1c9b'], null, $account->lock_version, $this->owner);

        $desk->findSources($account, $this->owner);
        $desk->findSources($account, $this->owner);
        $found = ConnectSource::query()->where('connect_account_id', $account->id)->sole();
        $this->actingAs($this->owner)->get(route('connect.account', $account->id))->assertOk();
        $given = app(SourceDesk::class)->give($found, (string) $this->ours->id, 'Asia/Kuwait', null, $this->owner);
        app(SourceDesk::class)->takeBack($given, $this->owner);

        $this->assertSame([ConnectSource::ENDED, ConnectSource::FOUND], ConnectSource::query()->where('connect_account_id', $account->id)->orderBy('state')->pluck('state')->all());
    }

    // ── رابطُ الصفحة التالية ──

    /** الرقمُ بدل الاسم مقبول، وما بعده غيرُ ما سُئل عنه مردود */
    public function test_رابط_التالية_لشيء_آخر_يرد(): void
    {
        $github = Manifest::of(require resource_path('connect/github.php'));
        [, $source] = $this->connected($github, $this->ours, ['owner' => 'invented-company'], key: 'till');
        $body = (array) json_decode((string) file_get_contents(base_path('tests/Fixtures/connect/github/work_items-1.json')), true);
        $this->provider($github, ['work_items' => [Http::response($body, 200, ['Link' => '<https://api.github.com/repositories/1300192/pulls?state=all&per_page=100&page=2>; rel="next"'])]]);

        $run = $this->carry(app(\App\Support\Connect\Runs\RunDesk::class)->ask($this->streamOf($source, 'work_items', ['mark_at' => now()->subDays(5)]), \App\Support\Fabric\Contracts\Taking::INCREMENTAL));
        $this->assertNotSame(ConnectRun::WHOLE, $run->state);
    }
}
