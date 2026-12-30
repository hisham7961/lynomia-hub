<?php

namespace Tests\Feature\Connect\Screen;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectBudget;
use App\Models\Connect\ConnectDelivery;
use App\Models\Connect\ConnectHook;
use App\Models\Connect\ConnectHost;
use App\Models\Connect\ConnectRefused;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStop;
use App\Models\Connect\ConnectStorage;
use App\Models\Connect\ConnectStream;
use App\Models\Role;
use App\Models\User;
use App\Support\Connect\Life\HookDesk;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\Stops;
use App\Support\Fabric\Contracts\Taking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as Way;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\LivesWithAnAccount;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/**
 * كلُّ بابٍ في «الموصلات» ومن يفتحه: من لا يرى الوحدة، ومن يراها ولا يدير، وحسابُ عميل، وشركةٌ أخرى، وقدرةٌ مطفأة، ومن لم
 * يؤكّد هويّتَه. والقائمةُ تُقارن بالمسارات نفسِها: بابٌ جديدٌ لا يُذكر هنا يُسقط الاختبار.
 */
class WhoMayOpenWhichDoorTest extends TestCase
{
    use LivesWithAnAccount;
    use PlaysReadings;
    use RefreshDatabase;

    /** ما يمسّ حقّاً أو يفصل أو يعتمد أو يعيد ما قُرئ */
    private const ASKS_WHO = ['account.right', 'account.consent', 'account.act#disconnect', 'account.act#retire', 'account.act#allow', 'account.budget#approve', 'account.storage#approve', 'source.read#days', 'source.read#compare', 'source.door', 'source.door.secret', 'host#approve', 'host#take_back', 'stop.everywhere', 'stop.lift#everywhere'];

    private ConnectAccount $account;

    private ConnectSource $source;

    private ConnectStream $stream;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheLife();
        $this->provider($this->shape('shape_shop'));
        [$this->account, $this->source, $this->stream] = $this->shopThatIsRead();
    }

    #[Test]
    public function every_door_is_listed_here(): void
    {
        $doors = collect(Route::getRoutes()->getRoutes())->filter(static fn (Way $one): bool => str_starts_with((string) $one->getName(), 'connect.') && in_array('POST', $one->methods(), true))->map(static fn (Way $one): string => substr((string) $one->getName(), 8))->unique()->sort()->values()->all();
        self::assertSame($doors, collect(array_keys($this->doors()))->map(static fn (string $one): string => explode('#', $one)[0])->unique()->sort()->values()->all());
        self::assertSame([], array_diff(self::ASKS_WHO, array_keys($this->doors())));
    }

    #[Test]
    public function without_the_module_nothing_opens_and_nothing_is_changed(): void
    {
        $before = $this->everything();
        foreach ([$this->personWith([], [$this->ours]), $this->personWith([], [$this->ours], ['crm' => ['v' => 1, 'e' => 1]])] as $who) {
            $this->actingAs($who);
            foreach ($this->pages() as $page) $this->get($page)->assertForbidden();
            foreach ($this->doors() as $name => $door) self::assertSame(403, $this->knock($door)->status(), $name);
        }
        // ومن حُدّ بمشاريعَ أو بعملاءَ لا يرى ما هو على مستوى الشركة كلِّها، ولو أُعطي دورُه المفتاح
        $ofProjects = $this->personWith(['v' => 1, 'connect' => 1], [$this->ours]);
        $ofProjects->role->update(['scope' => 'proj']);
        $ofClients = $this->personWith(['v' => 1, 'connect' => 1], [$this->ours]);
        $ofClients->update(['clients' => [(string) Str::uuid()]]);
        foreach ([$ofProjects, $ofClients] as $who) {
            $this->actingAs($who->fresh());
            foreach ($this->pages() as $page) $this->get($page)->assertForbidden();
            foreach ($this->doors() as $name => $door) self::assertSame(403, $this->knock($door)->status(), $name);
        }
        // وحسابُ العميل يُردّ قبلها: لا يعرف أنّ في الخادم صفحاتٍ غيرَ بوابته، ولو أُعطي دورُه المفتاح
        $client = $this->client();
        self::assertSame([false, [], [], false], [Keepers::sees($client), Keepers::companies($client), Keepers::readers($client), Keepers::mayRead($client, 'account', (string) $this->account->id)]);
        $this->actingAs($client);
        foreach ($this->pages() as $page) $this->get($page)->assertNotFound();
        foreach ($this->doors() as $name => $door) self::assertSame(404, $this->knock($door)->status(), $name);
        self::assertSame($before, $this->everything());
    }

    #[Test]
    public function whoever_sees_the_module_reads_and_changes_nothing(): void
    {
        $before = $this->everything();
        $this->actingAs($this->personWith(['v' => 1], [$this->ours]));
        foreach ($this->pages() as $page) $this->get($page)->assertOk();
        // ٤٠٣ قبل أن يُسأل عن هويّته وقبل أن يُنظر أهو موجود
        foreach ($this->doors() as $name => $door) self::assertSame(403, $this->knock($door)->status(), $name);
        foreach ($this->pages() as $page) self::assertStringNotContainsString('action="'.url('/admin/connect'), $this->get($page)->getContent(), $page);
        self::assertSame($before, $this->everything());
    }

    #[Test]
    public function another_company_does_not_know_that_it_is_there(): void
    {
        $before = $this->everything();
        $this->actingAs($this->stranger)->confirmed();
        $this->get(route('connect.index'))->assertOk()->assertDontSee($this->account->name)->assertDontSee($this->source->name)->assertDontSee($this->ours->name_ar);
        $this->get(route('connect.index', ['company' => $this->ours->id]))->assertNotFound();
        $this->get(route('connect.account', $this->account->id))->assertNotFound();
        $this->get(route('connect.source', $this->source->id))->assertNotFound();
        foreach ($this->doors() as $name => $door) {
            // ما للتنصيب كلِّه للمالك وحدَه، فجوابُه لغيره ٤٠٣
            self::assertSame(in_array($name, ['stop.everywhere', 'stop.lift#everywhere'], true) ? 403 : 404, $this->knock($door)->status(), $name);
        }
        self::assertSame($before, $this->everything());
    }

    #[Test]
    public function where_the_ability_is_switched_off_nothing_opens_for_anybody(): void
    {
        $before = $this->everything();
        $this->turn($this->ours, false);
        foreach ([$this->insider, $this->owner] as $who) {
            $this->actingAs($who)->confirmed();
            $this->get(route('connect.account', $this->account->id))->assertNotFound();
            $this->get(route('connect.source', $this->source->id))->assertNotFound();
            $this->get(route('connect.index'))->assertOk()->assertDontSee($this->account->name);
            foreach ($this->doors() as $name => $door) if (! str_contains($name, 'everywhere')) self::assertSame(404, $this->knock($door)->status(), $name);
        }
        self::assertSame($before, $this->everything());
        // ومن ليست لشركاته كلِّها تُقاد إلى حيث تُفعَّل، ومن لا يملك ذلك يُقال له من يملكه
        foreach ([$this->ownBooks, $this->theirs] as $company) $this->turn($company, false);
        $this->actingAs($this->owner)->get(route('connect.index'))->assertOk()->assertSee('فعّلها لشركة');
        $this->actingAs($this->insider)->get(route('connect.index'))->assertOk()->assertSee('التفعيل للمالك')->assertDontSee('فعّلها لشركة');
    }

    /** من له الحقُّ يُسأل من هو قبل أن يقع شيء، ومن أكّد تُفتح له. وما يُغلق ولا يفتح لا يسأل */
    #[Test]
    public function what_opens_gives_or_ends_asks_who_is_there_first(): void
    {
        foreach ($this->doors() as $name => $door) {
            $asks = in_array($name, self::ASKS_WHO, true);
            DB::beginTransaction();
            $this->actingAs($this->owner)->withSession(['stepup.ok_until' => 0]);
            $before = $this->everything();
            $answer = $this->knock($door);
            $isAsked = str_contains((string) $answer->headers->get('Location'), route('stepup.show'));
            self::assertSame($asks, $isAsked, $name.': '.$answer->status().' '.$answer->headers->get('Location'));
            if ($asks) {
                self::assertSame($before, $this->everything(), $name);
                $this->confirmed();
                self::assertStringNotContainsString(route('stepup.show'), (string) $this->knock($door)->headers->get('Location'), $name);
            }
            DB::rollBack();
        }
    }

    /**
     * الأبوابُ كلُّها وما يُرسل إليها. وما بعد `#` فعلٌ من أفعال الباب نفسِه.
     *
     * @return array<string, array{string, array<string, mixed>}>
     */
    private function doors(): array
    {
        static $made = [];
        $its = $made[$this->account->id] ??= $this->things();
        $at = static fn (string $name, mixed $id = null): string => route("connect.{$name}", $id);
        $a = (string) $this->account->id;
        $s = (string) $this->source->id;
        $seen = $this->lock($this->account);
        $ours = (string) $this->ours->id;

        return [
            'account.store' => [$at('account.store'), ['company' => $ours, 'provider' => 'shape_shop', 'name' => 'آخر', 'settings' => ['shop' => 'other-shop']]],
            'account.change' => [$at('account.change', $a), ['name' => 'اسمٌ آخر', 'seen' => $seen]],
            'account.right' => [$at('account.right', $a), ['secrets' => ['token' => self::NEW_KEY], 'seen' => $seen]],
            'account.right.end' => [$at('account.right.end', $a), []],
            'account.consent' => [$at('account.consent', $a), []],
            'account.look' => [$at('account.look', $a), []],
            'account.test' => [$at('account.test', $a), []],
            'account.confirm' => [$at('account.confirm', $a), ['change' => 0]],
            'account.act#pause' => [$at('account.act', $a), ['do' => 'pause', 'why' => 'يُجرد', 'seen' => $seen]],
            'account.act#resume' => [$at('account.act', $a), ['do' => 'resume', 'seen' => $seen]],
            'account.act#activate' => [$at('account.act', $a), ['do' => 'activate', 'seen' => $seen]],
            'account.act#disconnect' => [$at('account.act', $a), ['do' => 'disconnect', 'why' => 'انتقل', 'seen' => $seen]],
            'account.act#retire' => [$at('account.act', $a), ['do' => 'retire', 'seen' => $seen]],
            'account.act#allow' => [$at('account.act', $a), ['do' => 'allow', 'rights' => ['write_orders'], 'seen' => $seen]],
            'account.budget#propose' => [$at('account.budget', $a), ['do' => 'propose', 'amount' => '5', 'why' => 'كل يوم']],
            'account.budget#approve' => [$at('account.budget', $a), ['do' => 'approve', 'budget' => $its['budget']]],
            'account.budget#refuse' => [$at('account.budget', $a), ['do' => 'refuse', 'budget' => $its['budget']]],
            'account.budget#end' => [$at('account.budget', $a), ['do' => 'end']],
            'account.storage#approve' => [$at('account.storage', $a), ['do' => 'approve', 'storage' => $its['storage'], 'host' => 'reports.example.com']],
            'account.storage#refuse' => [$at('account.storage', $a), ['do' => 'refuse', 'storage' => $its['storage'], 'host' => 'reports.example.com']],
            'source.give' => [$at('source.give', $s), ['company' => (string) $this->ownBooks->id, 'zone' => 'Asia/Kuwait']],
            'source.back' => [$at('source.back', $s), []],
            'source.choose' => [$at('source.choose', $s), ['dataset' => 'orders', 'is_on' => 0]],
            'source.read#news' => [$at('source.read', $s), ['dataset' => 'orders', 'do' => 'news']],
            'source.read#days' => [$at('source.read', $s), ['dataset' => 'orders', 'do' => 'days', 'from' => '2026-12-01', 'to' => '2026-12-05']],
            'source.read#compare' => [$at('source.read', $s), ['dataset' => 'orders', 'do' => 'compare', 'from' => '2026-12-01', 'to' => '2026-12-05']],
            'source.again' => [$at('source.again', $s), ['ids' => [$its['refused']]]],
            'source.give_up' => [$at('source.give_up', $s), ['ids' => [$its['refused']], 'why' => 'لا تلزم']],
            'source.door' => [$at('source.door', $s), []],
            'source.door.secret' => [$at('source.door.secret', $s), ['door' => $its['door'], 'seen' => 1]],
            'source.door.act#pause' => [$at('source.door.act', $s), ['door' => $its['door'], 'seen' => 1, 'do' => 'pause']],
            'source.door.act#open' => [$at('source.door.act', $s), ['door' => $its['door'], 'seen' => 1, 'do' => 'open']],
            'source.door.act#close' => [$at('source.door.act', $s), ['door' => $its['door'], 'seen' => 1, 'do' => 'close']],
            'source.message.again' => [$at('source.message.again', [$s, $its['message']]), ['why' => 'عاد المتجر']],
            'run' => [$at('run', $its['run']), ['do' => 'stop']],
            'stop' => [$at('stop'), ['company' => $ours, 'what' => 'company', 'why' => 'جرد']],
            'stop.everywhere' => [$at('stop.everywhere'), ['why' => 'صيانة']],
            'stop.lift' => [$at('stop.lift', $its['stop']), []],
            'stop.lift#everywhere' => [$at('stop.lift', $its['everywhere']), []],
            'host.ask' => [$at('host.ask'), ['company' => $ours, 'host' => 'books.example.com', 'why' => 'دفاترنا']],
            'host#approve' => [$at('host', $its['host']), ['do' => 'approve']],
            'host#refuse' => [$at('host', $its['host']), ['do' => 'refuse']],
            'host#take_back' => [$at('host', $its['allowed']), ['do' => 'take_back']],
        ];
    }

    /** @return array<string, mixed> أرقامُ ما تشير إليه الأبواب */
    private function things(): array
    {
        [$ours, $account] = [(string) $this->ours->id, (string) $this->account->id];
        $host = static fn (string $host, array $as): int => ConnectHost::query()->create(['company_id' => $ours, 'host' => $host, 'live_host' => $host, 'why' => 'مخترع', 'asked_at' => now()] + $as)->id;
        $run = app(RunDesk::class)->ask($this->stream, Taking::INCREMENTAL);
        // إيقافان انقضى وقتُهما: قائمان في الجدول ولا يمنعان ما يُجرَّب هنا
        $stop = app(Stops::class)->stop($ours, null, 'جرد', now()->addMinute()->toImmutable(), $this->owner);
        $everywhere = app(Stops::class)->stop(null, null, 'صيانة', now()->addMinute()->toImmutable(), $this->owner);
        ConnectStop::query()->update(['until' => now()->subMinute()]);
        $door = app(HookDesk::class)->make($this->source, $this->owner)->hook->id;
        $message = ConnectDelivery::query()->create(['company_id' => $ours, 'connect_hook_id' => $door, 'connect_source_id' => (string) $this->source->id, 'once' => str_repeat('a', 64), 'digest' => str_repeat('b', 64), 'kind' => 'orders/updated', 'bytes' => 2, 'dataset' => 'orders', 'key' => '7', 'state' => ConnectDelivery::SET_ASIDE, 'received_at' => now()])->id;

        return [
            'door' => $door, 'message' => $message,
            'budget' => ConnectBudget::query()->create(['company_id' => $ours, 'connect_account_id' => $account, 'version' => 1, 'amount' => '5', 'currency' => 'USD', 'why' => 'x', 'proposed_by' => (string) $this->insider->id, 'proposed_at' => now()])->id,
            'storage' => ConnectStorage::query()->create(['company_id' => $ours, 'connect_account_id' => $account, 'host' => 'reports.example.com', 'state' => ConnectStorage::ASKED, 'seen_at' => now()])->id,
            'refused' => ConnectRefused::query()->create(['company_id' => $ours, 'connect_account_id' => $account, 'connect_source_id' => (string) $this->source->id, 'dataset' => 'orders', 'key' => '7', 'why' => 'field_missing', 'field' => 'total', 'first_at' => now(), 'last_at' => now()])->id,
            'host' => $host('asked.example.com', ['state' => ConnectHost::ASKED, 'asked_by' => (string) $this->insider->id]),
            'allowed' => $host('allowed.example.com', ['state' => ConnectHost::APPROVED, 'asked_by' => (string) $this->insider->id, 'decided_by' => (string) $this->owner->id, 'decided_at' => now()]),
            'run' => (string) $run->id, 'stop' => $stop->id, 'everywhere' => $everywhere->id,
        ];
    }

    /** @return list<string> */
    private function pages(): array
    {
        return [route('connect.index'), route('connect.catalogue'), route('connect.provider', 'shape_shop'), route('connect.account', $this->account->id), route('connect.source', $this->source->id)];
    }

    /** @param  array{string, array<string, mixed>}  $door */
    private function knock(array $door): TestResponse
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

        return $this->from(route('connect.index'))->post($door[0], $door[1]);
    }

    /** @return array<string, string> ما في جداول المحرّك، ليُعرف أنّ شيئاً لم يتغيّر */
    private function everything(): array
    {
        $this->doors();
        $of = [];
        foreach ([ConnectAccount::class, ConnectSecret::class, ConnectSource::class, ConnectStream::class, ConnectRun::class, ConnectHost::class, ConnectStorage::class, ConnectBudget::class, ConnectStop::class, ConnectRefused::class, ConnectHook::class, ConnectDelivery::class] as $model) {
            $of[class_basename($model)] = md5((string) json_encode(DB::table((new $model)->getTable())->orderBy('id')->get()));
        }

        return $of;
    }

    /** عميلٌ أُعطي دورُه الوحدةَ والمفتاحَ معاً */
    private function client(): User
    {
        $role = Role::create(['name' => 'عميل مخترع', 'scope' => 'all', 'flags' => [], 'matrix' => ['apis' => ['v' => 1, 'connect' => 1]]]);

        return User::create(['name' => 'عميل مخترع', 'email' => 'client@example.test', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'account_type' => 'client', 'password_changed_at' => now(), 'companies' => [(string) $this->ours->id]]);
    }

    private function confirmed(): static
    {
        return $this->withSession(['stepup.ok_until' => now()->addHours(2)->timestamp]);
    }
}
