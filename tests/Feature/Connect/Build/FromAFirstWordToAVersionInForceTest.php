<?php

namespace Tests\Feature\Connect\Build;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectManifest;
use App\Models\Connect\ConnectProposal;
use App\Models\User;
use App\Support\Connect\Build\Steps;
use App\Support\Connect\Build\VersionDesk;
use App\Support\Connect\Build\Words;
use App\Support\Connect\Build\Writers;
use App\Support\Connect\Build\WrittenManifests;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Registry\Connectors;
use App\Support\Platform\SchemaCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\WritesConnectors;
use Tests\TestCase;

/**
 * موصلٌ من أوّل اسمٍ له إلى نسخةٍ يُقرأ بها، وما يقف في طريقه.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Builder/FromAFirstWordToAVersionInForceTest.php
 */
class FromAFirstWordToAVersionInForceTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use RefreshDatabase;
    use WritesConnectors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheBuilder();
    }

    #[Test]
    public function it_is_written_step_by_step_and_each_fault_stands_at_its_place(): void
    {
        $one = $this->builder()->begin((string) $this->ours->id, 'desk', ['en' => 'Invented desk', 'ar' => 'مكتب مخترع'], $this->insider);
        self::assertGreaterThan(5, count(Steps::problems($one->told)));
        $told = self::small();
        $orders = $told['datasets']['orders'];
        $only = static fn (string ...$words): array => ['datasets' => ['orders' => array_intersect_key($orders, array_flip($words))]];
        foreach ([
            'host' => ['hosts' => ['desk']], 'sign_in' => ['auth' => $told['auth']], 'account' => ['probe' => $told['probe'], 'sources' => $told['sources']],
            'questions' => $only('ask', 'rows'), 'pages' => $only('pages'), 'fields' => $only('map'), 'changes' => $only('by', 'days'), 'rhythm' => ['limits' => $told['limits']] + $only('every_minutes'),
            'system' => array_intersect_key($told, ['names' => 1, 'area' => 1, 'api' => 1]),
        ] as $step => $part) $one = $this->builder()->put($one, $step, $part, $one->lock_version, $this->insider);

        self::assertSame([['at' => 'hosts.0', 'why' => 'not_a_host', 'step' => 'host']], Steps::problems($one->told));
        $not = $this->assertNotBuilt('fault:hosts.0:not_a_host', fn () => $this->handedIn($one));
        self::assertStringContainsString('الخوادم، #1: يلزم الاسم الدقيق', $not->getMessage());
        // ما في الخطوات الأخرى يبقى كما هو
        $one = $this->builder()->put($one, 'host', ['hosts' => $told['hosts']], $one->refresh()->lock_version, $this->insider);
        self::assertSame([], Steps::problems($one->told));
        $this->assertNotBuilt('changed_meanwhile', fn () => $this->builder()->put($one, 'host', [], $one->lock_version - 1, $this->second));
        $version = $this->handedIn($one);
        self::assertSame([ConnectManifest::WAITING, 1, [(string) $this->insider->id]], [$version->state, $version->version, $version->authors]);
        self::assertSame(ConnectProposal::WRITTEN, $one->refresh()->state);
        $this->assertNotBuilt('closed_already', fn () => $this->builder()->put($one, 'host', [], $one->lock_version, $this->insider));
    }

    #[Test]
    public function whoever_wrote_any_of_it_cannot_approve_it_and_somebody_else_can(): void
    {
        $one = $this->begun();
        $this->builder()->put($one, 'rhythm', ['limits' => ['every_ms' => 200], 'datasets' => ['orders' => ['every_minutes' => ['least' => 30, 'usual' => 60]]]], $one->lock_version, $this->second);
        $version = $this->handedIn($one);
        foreach ([$this->insider, $this->second] as $writer) {
            self::assertSame(Words::problem('you_prepared_it'), VersionDesk::unapprovable($writer, $version));
            try {
                $this->approved($version, $writer);
                self::fail('اعتمدها من كتب فيها');
            } catch (\App\Support\Connect\Build\NotBuilt $not) {
                self::assertSame(Words::problem('you_prepared_it'), $not->getMessage());
            }
        }
        self::assertNull($this->newest($version));
        self::assertNotNull(VersionDesk::unapprovable($this->stranger, $version));
        self::assertSame(ConnectManifest::IN_FORCE, $this->approved($version)->state);
        self::assertSame(1, $this->newest($version));
        // ومن كتب من خلف الباب أنّه اعتمد لا يُقرأ بما اعتمد
        self::behindTheDoor($version, ['decided_by' => $this->second->id]);
        self::assertNull($this->newest($version));
    }

    /** لا استثناءَ للمالك هنا: ما يُعتمد يقول إلى أيِّ خادمٍ يذهب حقّ */
    #[Test]
    public function the_owner_does_not_approve_what_the_owner_wrote_and_two_accounts_of_one_person_are_one(): void
    {
        $version = $this->handedIn($this->begun(by: $this->owner), $this->owner);
        self::assertSame(Words::problem('you_prepared_it'), VersionDesk::unapprovable($this->owner, $version));
        $this->approver->forceFill(['password_set_by' => $this->owner->id])->save();
        self::assertNotNull(VersionDesk::unapprovable($this->approver->refresh(), $version), 'من وُضعت كلمةُ مروره بيد الكاتب ليس شخصاً ثانياً');
        self::assertNull(VersionDesk::unapprovable($this->second, $version));
    }

    #[Test]
    public function a_company_of_one_person_keeps_its_draft_and_is_told_why(): void
    {
        $alone = (string) $this->ownBooks->id;
        self::assertFalse(Writers::hasAnother($alone, [(string) $this->insider->id, (string) $this->owner->id]));
        $one = $this->begun(company: $this->ownBooks, by: $this->owner);
        $this->insider->update(['status' => 'موقوف']);
        $not = $this->assertNotBuilt('no_second_person', fn () => $this->handedIn($one, $this->owner));
        self::assertStringContainsString('مسودة', $not->getMessage());
        self::assertSame(ConnectProposal::OPEN, $one->refresh()->state);
        self::assertSame(0, ConnectManifest::query()->count());

        // حسابٌ ثانٍ وضع المالكُ كلمةَ مروره ليس شخصاً ثانياً
        $this->insider->forceFill(['status' => 'نشط', 'password_set_by' => $this->owner->id])->save();
        $this->assertNotBuilt('no_second_person', fn () => $this->handedIn($one, $this->owner));
        $this->insider->forceFill(['password_set_by' => null])->save();
        self::assertSame(ConnectManifest::WAITING, $this->handedIn($one, $this->owner)->state);
    }

    #[Test]
    public function a_version_never_changes_and_one_changed_behind_the_door_is_read_by_nobody(): void
    {
        $version = $this->inForce();
        foreach ([['told' => ['hosts' => ['api.other.example']] + $version->told], ['authors' => []], ['digest' => str_repeat('a', 64)]] as $as) {
            try {
                $version->fill($as)->save();
                self::fail('تغيّرت نسخة');
            } catch (LogicException) {
                $version->refresh();
            }
        }
        try {
            $version->delete();
            self::fail('حُذفت نسخة');
        } catch (LogicException) {
        }
        $account = $this->accountOf($this->ours, $version->key, ['origin' => ConnectAccount::WRITTEN]);
        self::assertSame(['api.desk.example'], app(Manifests::class)->of($account)->hosts);
        $other = ['hosts' => ['api.other.example']] + $version->told;
        self::behindTheDoor($version, ['told' => json_encode($other)]);
        self::assertNull($this->newest($version));
        // ولو بُدّلت بصمتُها معها: بصمةُ ما اعتُمد غيرُها
        self::behindTheDoor($version, ['digest' => WrittenManifests::digestOf($other)]);
        self::assertNull($this->newest($version));
        $this->expectException(Refused::class);
        app(Manifests::class)->of($account);
    }

    #[Test]
    public function what_was_changed_between_the_page_and_the_answer_is_not_approved(): void
    {
        $version = $this->handedIn($this->begun());
        $seen = VersionDesk::seen($version, null);
        self::behindTheDoor($version, ['told' => json_encode(['hosts' => ['api.other.example']] + $version->told)]);
        self::assertSame(Words::problem('not_as_written'), VersionDesk::unapprovable($this->approver, $version->refresh()));
        self::behindTheDoor($version, ['told' => json_encode($version->told), 'digest' => WrittenManifests::digestOf($version->told)]);
        $this->assertNotBuilt('changed_since_it_was_shown', fn () => VersionDesk::approve($version, $seen, $this->approver));
        self::assertSame(ConnectManifest::WAITING, $version->refresh()->state);
    }

    /** من رآها مقارنةً بالثانية لا يعتمدها فوق الأولى */
    #[Test]
    public function what_it_is_held_against_is_part_of_what_was_shown(): void
    {
        $first = $this->inForce();
        $second = $this->approved($this->nextOf($first, 'host', ['hosts' => ['api.desk.example', 'files.desk.example']]));
        $third = $this->nextOf($second, 'host', ['hosts' => ['api.desk.example', 'files.desk.example', 'more.desk.example']]);
        $seen = VersionDesk::seen($third, VersionDesk::before($third));
        VersionDesk::goBack($second, $this->approver);
        $this->assertNotBuilt('changed_since_it_was_shown', fn () => VersionDesk::approve($third, $seen, $this->approver));
        self::assertSame(1, VersionDesk::before($third)?->version);
        $this->approved($third);
        self::assertSame([3, 1], [$this->newest($first), $third->refresh()->over]);
    }

    #[Test]
    public function the_next_version_takes_over_only_when_it_is_approved_and_going_back_is_one_step(): void
    {
        $first = $this->inForce();
        $next = $this->builder()->goOnFrom($first, $this->insider);
        $this->assertNotBuilt('nothing_changed', fn () => $this->handedIn($next));
        $second = $this->handedIn($this->builder()->put($next, 'host', ['hosts' => ['api.desk.example', 'files.desk.example']], $next->lock_version, $this->insider));
        self::assertSame(1, $this->newest($first));
        $this->approved($second);
        self::assertSame([2, ConnectManifest::REPLACED], [$this->newest($first), $first->refresh()->state]);

        self::assertSame(1, VersionDesk::wouldGoBackTo($second->refresh())?->version);
        self::assertSame([1, ConnectManifest::IN_FORCE], [VersionDesk::goBack($second, $this->approver)->version, $first->refresh()->state]);
        self::assertSame([1, ConnectManifest::LEFT], [$this->newest($first), $second->refresh()->state]);
        $this->assertNotBuilt('nothing_before_it', fn () => VersionDesk::goBack($first, $this->approver));
        // حسابٌ عليها يبقى عليها: ينقله شخصٌ لا هذا
        $account = $this->accountOf($this->ours, $first->key, ['origin' => ConnectAccount::WRITTEN, 'manifest_version' => 2]);
        self::assertSame(2, app(Manifests::class)->of($account)->version);
        VersionDesk::stop($second, $this->insider);
        $this->expectException(Refused::class);
        app(Manifests::class)->of($account);
    }

    /** ما أُوقف لا يُعاد برجوعٍ إليه */
    #[Test]
    public function one_that_was_stopped_is_not_gone_back_to(): void
    {
        $first = $this->inForce();
        $second = $this->approved($this->nextOf($first, 'host', ['hosts' => ['api.desk.example', 'files.desk.example']]));
        VersionDesk::stop($first, $this->insider);
        self::assertNull(VersionDesk::wouldGoBackTo($second));
        $this->assertNotBuilt('nothing_before_it', fn () => VersionDesk::goBack($second, $this->approver));
        self::assertSame([2, ConnectManifest::STOPPED], [$this->newest($first), $first->refresh()->state]);
    }

    #[Test]
    public function another_company_reads_by_it_only_once_the_owner_shares_it(): void
    {
        $version = $this->inForce();
        self::assertNull($this->newest($version, (string) $this->theirs->id));
        $catalogue = fn (): bool => isset(app(Connectors::class)->all([(string) $this->theirs->id])[$version->key]);
        self::assertFalse($catalogue());
        self::assertTrue(isset(app(Connectors::class)->all([(string) $this->ours->id])[$version->key]));
        $this->assertNotBuilt('not_shared', fn () => VersionDesk::share($version, true, $this->approver));
        VersionDesk::share($version, true, $this->owner);
        self::assertSame(1, $this->newest($version, (string) $this->theirs->id));
        self::assertTrue($catalogue());
        // ولا يفتحها ولو شُوركت: من كتبها ولماذا لشركتها
        self::assertSame([], Writers::readers($this->stranger, [(string) $this->ours->id]));
        $this->mayBuild($this->theirs, false);
        self::assertNull($this->newest($version, (string) $this->theirs->id));
        $this->mayBuild($this->theirs, true);
        VersionDesk::share($version, false, $this->owner);
        self::assertNull($this->newest($version, (string) $this->theirs->id));
    }

    #[Test]
    public function one_that_waits_can_be_taken_back_and_a_second_one_cannot_wait_beside_it(): void
    {
        $version = $this->handedIn($this->begun());
        $this->assertNotBuilt('name_taken', fn () => $this->begun());
        $next = $this->builder()->put($d = $this->builder()->goOnFrom($version, $this->second), 'host', ['hosts' => ['x.desk.example']], $d->lock_version, $this->second);
        // كلماتُ من كتبها ولم يعتمدها أحدٌ بعد
        self::assertEqualsCanonicalizing([(string) $this->insider->id, (string) $this->second->id], $next->authors);
        $this->assertNotBuilt('one_open_already', fn () => $this->builder()->goOnFrom($version, $this->second));
        $this->assertNotBuilt('one_waits_already', fn () => $this->handedIn($next, $this->second));
        self::assertSame(ConnectManifest::WITHDRAWN, VersionDesk::turnDown($version, 'أخطأت في الخادم', $this->insider)->state);
        $second = $this->handedIn($next, $this->second);
        self::assertSame(ConnectManifest::REFUSED, VersionDesk::turnDown($second, 'الخادم غير معروف', $this->approver)->state);
        $this->assertNotBuilt('decided_already', fn () => VersionDesk::turnDown($second, 'مرة أخرى', $this->approver));
        self::assertSame(Words::problem('decided_already'), VersionDesk::unapprovable($this->approver, $second->refresh()));
    }

    #[Test]
    public function nothing_is_given_where_it_is_switched_off_or_not_yet_migrated(): void
    {
        $version = $this->inForce();
        self::assertSame(1, $this->newest($version));
        $this->mayBuild($this->ours, false);
        self::assertNull($this->newest($version));
        self::assertSame([], Writers::readers($this->insider, [(string) $this->ours->id]));
        $this->mayBuild($this->ours, true);
        Schema::drop('connect_proposals');
        Schema::drop('connect_manifests');
        SchemaCache::flush();
        self::assertNull(app(Manifests::class)->newest('shipped', 'nobody', (string) $this->ours->id));
        self::assertSame([], (new WrittenManifests)->ofAll(null));
        self::assertNotNull(Writers::denied($this->owner));
    }

    /** ما كُتب فيه لا يُسجَّل في التدقيق: الخطوةُ وحدَها */
    #[Test]
    public function the_trail_tells_who_and_which_step_and_nothing_that_was_written(): void
    {
        $this->inForce();
        $trail = DB::table('audits')->whereIn('action', ['كتابة موصل', 'نسخة موصل'])->orderBy('id')->get();
        self::assertGreaterThanOrEqual(3, $trail->count());
        self::assertStringNotContainsString('desk.example', (string) json_encode($trail));
        self::assertSame((string) $this->approver->id, (string) $trail->where('action', 'نسخة موصل')->last()->user_id);
    }

    private function newest(ConnectManifest $version, ?string $company = null): ?int
    {
        return app(Manifests::class)->newest(ConnectAccount::WRITTEN, $version->key, $company ?? (string) $this->ours->id)?->version;
    }
}
