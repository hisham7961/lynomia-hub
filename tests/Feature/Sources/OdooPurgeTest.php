<?php

namespace Tests\Feature\Sources;

use App\Http\Controllers\Web\OdooConnectionController;
use App\Models\AiProposal;
use App\Models\Company;
use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Models\Project;
use App\Models\Role;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use App\Support\Insights\Books\BooksWatch;
use App\Support\Insights\Commerce\StockWatch;
use App\Support\Insights\Sales\SalesWatch;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Commerce\CustomerBook;
use App\Support\Metrics\Commerce\ProductClasses;
use App\Support\Metrics\Commerce\StockBook;
use App\Support\Metrics\Commerce\Subscriptions;
use App\Support\Metrics\SalesAnswer;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\SalesQuestion;
use App\Support\Metrics\Unavailable;
use App\Support\Ops\AlertEngine;
use App\Support\Ops\Odoo;
use App\Support\Platform\Audit;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\Odoo\ConnectionData;
use App\Support\Sources\Odoo\ConnectionPurge;
use App\Support\Sources\Odoo\DefaultConnection;
use App\Support\Sources\Odoo\MirrorSync;
use App\Support\Sources\Odoo\PrivateRoute;
use App\Support\Sources\Odoo\SourceCheck;
use App\Support\Sources\RemovedSource;
use App\Support\Sources\SourceQuality;
use App\Support\Workforce\TaskOrigin;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\FakesOdooServer;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/**
 * **حذفُ اتصالٍ فيه بياناتٌ قرارٌ لا ضغطة**: يُرفض ويقول كم فيه، ثم خطوةٌ صريحةٌ تمسحه وحدَه، وما بُني عليه يقول إن
 * مصدرَه حُذف.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Odoo/ConnectionRetentionTest.php
 */
class OdooPurgeTest extends TestCase
{
    use FakesOdooServer, MirrorFixture;

    private const ALL = ['fin' => ['v' => 1], 'clients' => ['v' => 1], 'stock' => ['v' => 1], 'purchases' => ['v' => 1], 'entries' => ['v' => 1], 'accounts2' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1, 'e' => 1]];

    private OdooConnection $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-09-15 08:10', config('app.timezone')));
        $this->bootMirror();
        $this->c = OdooConnection::query()->findOrFail($this->src->connection_id);
        $this->c->update(['name' => 'أودو المتجر', 'key_cipher' => 'سرّ-771']);
        $this->product(11, 'كريم الشمس');
        $this->order('2026-08-01', [[11, '700'], [11, '300']]);
        $this->order('2026-09-01', [[11, '600']]);
    }

    private function sure(): static
    {
        return $this->actingAs($this->owner)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
    }

    private function purge(?string $id = null, ?string $name = null)
    {
        return $this->sure()->post(route('integrations.odoo.purge', $id ?? $this->c->id), ['name' => $name ?? $this->c->name]);
    }

    /** @return array<string, int> كلُّ جدولٍ وعددُ صفوف هذا الاتصال فيه */
    private function rowsOf(string $connection): array
    {
        $out = [];
        foreach (array_keys(ConnectionData::TABLES) as $t) $out[$t] = DB::table($t)->where('connection_id', $connection)->count();

        return $out;
    }

    /** ما قرأه طلبٌ سابقٌ في الاختبار لا يبقى: كلُّ قراءةٍ هنا كأنها في طلبها */
    private function anew(): void
    {
        $this->app->instance('request', \Illuminate\Http\Request::create('/'));
    }

    private function sales(User $u, SalesQuestion $q): SalesAnswer
    {
        $this->anew();

        return SalesMetrics::compare($u, $q);
    }

    /** المبيعاتُ والدفاترُ والمخزونُ مفتوحة، ورصدُها كلُّه */
    private function everythingOn(): void
    {
        $this->booksOn();
        $this->supplied();
        foreach ([SalesWatch::FEATURE, BooksWatch::FEATURE, (new StockWatch())->feature()] as $f) CompanyFeatures::set($this->owner, $f, $this->co->id, true, 'تجربة');
        $this->hubSetting('commerce.lead_days', '10');
    }

    /* ───────────── الرفض ───────────── */

    public function test_حذفُ_اتصالٍ_فيه_بيانات_يُرفض_ويقول_كم_فيه(): void
    {
        $this->invoice('2026-09-02', '50', [[11, '50']]);
        $before = $this->rowsOf($this->c->id);
        $this->actingAs($this->owner)->delete(route('integrations.odoo.destroy', $this->c->id))
            ->assertRedirect(route('integrations.odoo', ['purge' => $this->c->id]))->assertSessionHasErrors('conn');
        $why = session('errors')->first('conn');
        foreach (['أوامر البيع: 3', 'بنود الأوامر: 3', 'الفواتير والمرتجعات: 2', 'الأصناف: 1', 'الشركات: 1'] as $n) $this->assertStringContainsString($n, $why);
        $this->assertStringNotContainsString('مواضعُ الاستيراد', $why, 'أثرُ التشغيل ليس بياناتِ مصدر');
        $this->assertNull($this->c->fresh()->deleted_at);
        $this->assertSame($before, $this->rowsOf($this->c->id));
        $this->assertSame(0, DB::table('audits')->where('action', OdooConnectionController::AUDIT_DELETE)->count());

        // ومن أيِّ بابٍ آخر في الشيفرة
        foreach ([fn () => $this->c->delete(), fn () => $this->c->forceDelete(), fn () => OdooConnection::query()->whereKey($this->c->id)->get()->each->delete()] as $try) {
            try {
                $try();
                $this->fail('حُذف اتصالٌ له بيانات');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('بياناتٌ مستوردة', $e->getMessage());
            }
        }
        $this->assertNull($this->c->fresh()->deleted_at);
    }

    public function test_شركةٌ_مربوطةٌ_بلا_سجلاتٍ_بياناتٌ_وأثرُ_التشغيل_وحدَه_لا_يمنع(): void
    {
        $empty = OdooConnection::query()->create(['name' => 'فارغ', 'url' => 'https://empty.example.test', 'db' => 'd', 'username' => 'r', 'active' => true]);
        DB::table('odoo_sync_runs')->insert(['id' => (string) Str::uuid(), 'connection_id' => $empty->id, 'entity' => 'orders', 'status' => 'failed', 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->owner)->delete(route('integrations.odoo.destroy', $empty->id))->assertSessionHasNoErrors();
        $this->assertTrue($empty->fresh()->trashed());

        $linked = OdooConnection::query()->create(['name' => 'مربوط', 'url' => 'https://linked.example.test', 'db' => 'd', 'username' => 'r', 'active' => true]);
        $this->source($this->company('شركة باء'), 'KWD', 1, $linked->id);
        $this->delete(route('integrations.odoo.destroy', $linked->id))->assertSessionHasErrors('conn');
        $this->assertFalse($linked->fresh()->trashed());
    }

    /** جدولٌ يُضاف غداً بمعرّف اتصالٍ ويُنسى في القائمة يُعدّ صفراً ويبقى بعد المسح: يسقط هنا */
    public function test_القائمةُ_تحوي_كلَّ_جدولٍ_فيه_معرّفُ_اتصال(): void
    {
        $has = [];
        foreach (Schema::getTables() as $t) {
            if (DB::getDriverName() !== 'sqlite' && $t['schema'] !== DB::getDatabaseName()) continue;
            if (Schema::hasColumn($t['name'], 'connection_id')) $has[] = $t['name'];
        }
        sort($has);
        $listed = [...array_keys(ConnectionData::TABLES), ...ConnectionData::WRITTEN, 'odoo_private_routes'];   // والإذنُ يسقط مع الاتصال لا مع بياناته
        sort($listed);
        $this->assertSame($listed, $has);
    }

    /* ───────────── الخطوةُ الصريحة ───────────── */

    public function test_المسحُ_يلزمه_تأكيدُ_هويةٍ_واسمُ_الاتصال_ويقول_ما_يفعل(): void
    {
        $page = route('integrations.odoo', ['purge' => $this->c->id]);
        $next = route('stepup.show', ['next' => route('integrations.odoo', ['purge' => $this->c->id], false)]);
        $before = $this->rowsOf($this->c->id);
        $this->actingAs($this->owner)->get($page)->assertRedirect($next);
        $this->post(route('integrations.odoo.purge', $this->c->id), ['name' => $this->c->name])->assertRedirect($next);
        $this->assertSame($before, $this->rowsOf($this->c->id));

        Project::create(['name' => 'مشروعُ المتجر', 'company_id' => $this->co->id, 'meta' => ['odoo' => ['conn' => $this->c->id]]]);
        $seen = $this->sure()->get($page)->assertOk()->assertSee('مسحُ ما استُورد من «أودو المتجر»')->assertSee('أوامر البيع')->assertSee('«شركة ألف»')->assertSee('والمشاريعُ التي تستعمله (1)');
        $this->assertSame(1, substr_count($seen->getContent(), 'id="purge"'));
        foreach (['', 'أودو', 'أودو المتجر٢'] as $wrong) $this->purge(name: $wrong)->assertSessionHasErrors('purge');
        $this->assertSame($before, $this->rowsOf($this->c->id));

        $this->purge()->assertSessionHasNoErrors()->assertSessionHas('ok', fn (string $v) => str_contains($v, 'وحُذف الاتصال'));
        $this->assertSame(0, array_sum($this->rowsOf($this->c->id)));
        $gone = OdooConnection::onlyTrashed()->findOrFail($this->c->id);
        $this->assertNotNull($gone->purged_at);
        $this->assertSame([false, null, [$this->co->id]], [$gone->active, $gone->key_cipher, $gone->purged_companies]);
        $this->assertNull(DB::table('odoo_connections')->where('id', $gone->id)->value('key_cipher'), 'بقي المفتاحُ بعد الحذف');

        $order = DB::table('audits')->where('action', ConnectionPurge::AUDIT_ORDER)->sole();
        $said = json_decode((string) $order->before, true);
        $this->assertSame([$this->owner->id, 'أودو المتجر', $this->co->id, 3], [$order->user_id, $order->name, $order->company_id, $said['rows']['أوامر البيع']]);
        $this->assertSame(1, DB::table('audits')->where('action', ConnectionPurge::AUDIT_DONE)->count());
        // مرّةً ثانية: لا شيءَ يُمسح ولا خطأ
        $this->purge()->assertSessionHasNoErrors()->assertSessionHas('ok', fn (string $v) => str_contains($v, 'لا بياناتَ'));
        $this->assertSame(1, DB::table('audits')->where('action', ConnectionPurge::AUDIT_ORDER)->count());
        $this->get(route('integrations.odoo'))->assertOk()->assertDontSee('أودو المتجر')->assertSee('المصدرُ حُذف لـ«شركة ألف»');
    }

    /** خادمٌ لشركتين: قيدُ كلِّ واحدةٍ بأعدادها، ومدقّقُ إحداهما لا يقرأ عددَ الأخرى ولا يستنتجه من المجموع */
    public function test_قيدُ_المسح_لكلِّ_شركةٍ_بأعدادها_والمجموعُ_بلا_شركة(): void
    {
        $two = $this->company('شركة باء', false);
        $s = $this->source($two, 'KWD', 2, $this->c->id);
        $this->order('2026-09-01', [[11, '70']], [], $s);
        OdooCompany::query()->create(['connection_id' => $this->c->id, 'odoo_id' => 3, 'name' => 'لم تُربط']);
        $third = $this->company('شركة جيم', false);
        $role = Role::create(['name' => 'مدقّق', 'is_owner' => false, 'scope' => 'all', 'flags' => ['audit' => 1], 'matrix' => []]);
        $auditor = fn (array $of) => User::create(['name' => 'مدقّق', 'email' => Str::random(8) . '@example.test', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $of]);
        $this->withSession(['hub.company' => $third->id])->purge()->assertSessionHasNoErrors();

        $each = DB::table('audits')->where('action', ConnectionPurge::AUDIT_ORDER)->orderBy('id')->get()->keyBy('company_id');
        $this->assertEqualsCanonicalizing([$this->co->id, $two->id], $each->keys()->all());
        $rows = fn (object $a) => json_decode((string) $a->before, true)['rows'];
        $this->assertSame([3, 1, 1], [$rows($each[$this->co->id])['أوامر البيع'], $rows($each[$two->id])['أوامر البيع'], $rows($each[$two->id])['الشركات']]);
        $this->assertArrayNotHasKey('الأصناف', $rows($each[$two->id]), 'الأصنافُ مشتركة، فلا تُنسب إلى واحدة');
        $all = DB::table('audits')->where('action', ConnectionPurge::AUDIT_TOTAL)->sole();
        $this->assertSame([null, 4, 3], [$all->company_id, $rows($all)['أوامر البيع'], $rows($all)['الشركات']]);
        $this->assertEqualsCanonicalizing([$this->co->id, $two->id], json_decode((string) $all->before, true)['companies']);
        $this->assertSame('INTEGRATION_CHANGED', $all->category);

        $reads = fn (User $u) => Audit::scopedQuery($u)->whereIn('action', [ConnectionPurge::AUDIT_ORDER, ConnectionPurge::AUDIT_TOTAL, ConnectionPurge::AUDIT_DONE])->orderBy('id')->pluck('company_id')->all();
        $this->assertSame([[$this->co->id], [$two->id], []], [$reads($auditor([$this->co->id])), $reads($auditor([$two->id])), $reads($auditor([$third->id]))]);
        $this->assertCount(4, $reads($auditor([])), 'ومن لا تقيّده شركةٌ يقرأ الكلّ');
    }

    /** لم تُربط به شركة: قيدٌ واحدٌ بلا شركة، ولا يُنسب إلى المختارة في أعلى الشاشة */
    public function test_مسحُ_ما_لا_شركةَ_له_وقيودُ_الاتصال_نفسِه_بلا_شركة(): void
    {
        OdooCompany::query()->where('connection_id', $this->c->id)->update(['company_id' => null]);
        $this->withSession(['hub.company' => $this->co->id])->purge()->assertSessionHasNoErrors();
        $order = DB::table('audits')->where('action', ConnectionPurge::AUDIT_ORDER)->sole();
        $this->assertSame([null, 3], [$order->company_id, json_decode((string) $order->before, true)['rows']['أوامر البيع']]);
        $this->assertSame(0, DB::table('audits')->where('action', ConnectionPurge::AUDIT_TOTAL)->count());

        $body = ['name' => 'خادمٌ جديد', 'url' => 'https://new.example.com', 'db' => 'd', 'username' => 'r@example.com', 'key' => 'k'];
        $this->post(route('integrations.odoo.store'), $body)->assertSessionHasNoErrors();
        $id = (string) OdooConnection::query()->where('name', 'خادمٌ جديد')->sole()->id;
        $this->put(route('integrations.odoo.update', $id), ['db' => 'd2'] + $body)->assertSessionHasNoErrors();
        $this->post(route('integrations.odoo.toggle', $id))->assertSessionHasNoErrors();
        $this->delete(route('integrations.odoo.destroy', $id))->assertSessionHasNoErrors();
        $at = OdooConnectionController::class;
        foreach ([$at::AUDIT_ADD, $at::AUDIT_EDIT, $at::AUDIT_OFF, $at::AUDIT_DELETE, ConnectionPurge::AUDIT_DONE] as $action) $this->assertNull(DB::table('audits')->where('action', $action)->sole()->company_id, $action);
    }

    public function test_مسحُ_اتصالٍ_لا_يمسّ_غيرَه(): void
    {
        $two = $this->company('شركة باء');
        $s = $this->source($two, 'KWD');
        $this->synced($s);
        $this->product(11, 'صنفُ الثاني', $s);
        $this->order('2026-09-01', [[11, '70']], [], $s);
        $other = $this->rowsOf($s->connection_id);
        $row = (array) DB::table('odoo_connections')->where('id', $s->connection_id)->first();

        $this->purge()->assertSessionHasNoErrors();
        $this->assertSame($other, $this->rowsOf($s->connection_id));
        $this->assertEquals($row, (array) DB::table('odoo_connections')->where('id', $s->connection_id)->first());
        $this->assertSame('70.000', $this->sales($this->owner, $this->q('2026-08-20', '2026-09-14', c: $two))->toArray()['current']);
        $this->assertSame(Unavailable::SOURCE_REMOVED, $this->sales($this->owner, $this->q('2026-08-20', '2026-09-14'))->state);
    }

    public function test_ما_يجري_استيرادُه_الآن_لا_يُحذف_ولا_يُمسح(): void
    {
        $before = $this->rowsOf($this->c->id);
        $lock = Cache::lock('odoo-sync:' . $this->c->id, 60);
        $this->assertTrue($lock->get());
        $this->sure()->get(route('integrations.odoo', ['purge' => $this->c->id]))->assertOk()->assertSee('استيرادٌ جارٍ من هذا الاتصال الآن');
        $this->purge()->assertSessionHasErrors('purge');
        $this->assertStringContainsString('فلم يُمسح شيء', session('errors')->first('purge'));
        $this->delete(route('integrations.odoo.destroy', $this->c->id))->assertSessionHasErrors('conn');
        $this->assertSame($before, $this->rowsOf($this->c->id));
        $c = $this->c->fresh();
        $this->assertSame([null, null, true, 'سرّ-771'], [$c->deleted_at, $c->purge_at, $c->active, $c->key_cipher]);
        $this->assertSame(0, DB::table('audits')->where('action', ConnectionPurge::AUDIT_ORDER)->count());
        $lock->release();
        $this->purge()->assertSessionHasNoErrors();
        $this->assertSame(0, array_sum($this->rowsOf($this->c->id)));
    }

    /** نفد وقتُ الشاشة قبل أن ينتهي المسح: خرج من الأرقام كلُّه من أوّل لحظة، ويُكمله المجدول من حيث وقف */
    public function test_ما_لم_يكتمل_مسحُه_خرج_من_الأرقام_ويُكمله_المجدول_على_دفعات(): void
    {
        foreach (array_chunk(range(1, 2300), 100) as $some) {
            DB::table('odoo_partners')->insert(array_map(fn (int $i) => ['id' => (string) Str::uuid(), 'connection_id' => $this->c->id, 'odoo_id' => 50000 + $i, 'name' => 'عميل ' . $i], $some));
        }
        $before = $this->rowsOf($this->c->id);
        $this->assertSame('partial', ConnectionPurge::order($this->c, 0));
        $this->assertSame($before, $this->rowsOf($this->c->id), 'لم يُمحَ صفٌّ بعد');
        $this->assertSame(Unavailable::SOURCE_REMOVED, $this->sales($this->owner, $this->q('2026-08-20', '2026-09-14'))->state);
        $this->actingAs($this->owner)->get(route('integrations.odoo'))->assertOk()->assertSee('يُمسح الآن، وتُكمله المهمّةُ المجدولة')->assertDontSee('امسح ما بقي');

        // ولا يُستورد إليه وهو يُمسح، ولا بنسخةٍ منه قُرئت قبل المسح
        $this->artisan('hub:odoo-sync', ['--connection' => $this->c->id])->expectsOutputToContain('لا استيراد');
        $this->assertSame('off', MirrorSync::run($this->c, 5)['status']);
        $this->assertSame('failed', MirrorSync::discover($this->c)['status']);
        $this->assertSame($before, $this->rowsOf($this->c->id));
        $deletes = [];
        DB::listen(function ($q) use (&$deletes) {
            if (str_starts_with($q->sql, 'delete from') && str_contains($q->sql, 'odoo_partners')) $deletes[] = $q->sql;
        });
        $this->artisan('hub:odoo-sync')->assertSuccessful();
        $this->assertSame(0, array_sum($this->rowsOf($this->c->id)));
        $this->assertGreaterThanOrEqual(3, count($deletes), 'مُحيت دفعةً واحدة');
        $this->assertStringContainsString('limit', $deletes[0]);
        $at = OdooConnection::onlyTrashed()->findOrFail($this->c->id)->purged_at;
        $this->assertNotNull($at);
        $this->travel(5)->minutes();
        $this->artisan('hub:odoo-sync');
        $this->assertEquals($at, OdooConnection::onlyTrashed()->findOrFail($this->c->id)->purged_at);
        $this->assertSame(1, DB::table('audits')->where('action', ConnectionPurge::AUDIT_DONE)->count());
        $this->get(route('integrations.odoo'))->assertOk()->assertDontSee('أودو المتجر');
    }

    /** مطابقةٌ بدأت قبل المسح وانتهت بعده: لا تكتب نتيجةً لما مُسح */
    public function test_مطابقةٌ_جاريةٌ_وقتَ_المسح_لا_يعود_منها_صفّ(): void
    {
        $this->bootOdooServer();
        $c = $this->odooHost('other.example.test');
        $this->odooOrder('other.example.test', 1, '2026-08-01 08:00:00', '40');
        $this->openOdoo($c);
        $this->assertSame('done', MirrorSync::run($c, 20)['status']);
        $this->odooBefore = function (array $call) use ($c): void {
            $this->odooBefore = null;
            $this->assertSame('done', ConnectionPurge::order($c->fresh()));
        };
        SourceCheck::run($c->fresh(), 20);
        $this->assertNull($this->odooBefore, 'لم تُنادَ المطابقةُ أصلاً');
        $this->assertSame(0, array_sum($this->rowsOf($c->id)));
    }

    /** نسخةٌ من الاتصال قُرئت قبل مسحه: لا يكتشف بها أحدٌ شركاتٍ ولا يستورد، ولا يُسأل خادمُه */
    public function test_نسخةٌ_قُرئت_قبل_المسح_لا_تُعيد_إليه_شيئاً(): void
    {
        $this->bootOdooServer();
        $c = $this->odooHost('other.example.test');
        $this->openOdoo($c);
        $this->assertSame('done', MirrorSync::run($c, 20)['status']);
        $stale = OdooConnection::query()->findOrFail($c->id);
        $this->assertSame('done', ConnectionPurge::order($c->fresh()));
        $this->odooCalls = [];
        $this->assertSame('failed', MirrorSync::discover($stale)['status']);
        $this->assertSame('off', MirrorSync::run($stale, 20)['status']);
        $this->assertSame([], $this->odooCalls);
        $this->assertSame(0, array_sum($this->rowsOf($c->id)));
    }

    /** اتصالٌ حُذف قبل وجود هذه الخطوة وبقيت بياناتُه: يُعرض ليُمسح بها، ولا يمسحه شيءٌ من نفسه */
    public function test_ما_حُذف_قديماً_وبقيت_بياناتُه_يُعرض_ليُمسح_ولا_يُمسح_من_نفسه(): void
    {
        DB::table('odoo_connections')->where('id', $this->c->id)->update(['deleted_at' => '2026-05-01 00:00:00']);
        // وما حُذف ولا شيءَ فيه لا يُعرض
        OdooConnection::query()->create(['name' => 'خادمٌ فارغ', 'url' => 'https://empty.example.test', 'db' => 'd', 'username' => 'u', 'key_cipher' => 'k'])->delete();
        $this->assertSame([$this->c->id], array_map(fn (array $x) => $x['c']->id, ConnectionPurge::leftovers()));
        $before = $this->rowsOf($this->c->id);
        $this->artisan('hub:odoo-sync');
        $this->assertSame($before, $this->rowsOf($this->c->id));
        $this->assertSame(Unavailable::SOURCE_REMOVED, $this->sales($this->owner, $this->q('2026-08-20', '2026-09-14'))->state);
        $this->actingAs($this->owner)->get(route('integrations.odoo'))->assertOk()->assertSee('اتصالٌ حُذف وبقي ما استُورد منه محفوظاً')->assertSee(route('integrations.odoo', ['purge' => $this->c->id]));
        $this->sure()->get(route('integrations.odoo', ['purge' => $this->c->id]))->assertOk()->assertSee('الاتصالُ محذوفٌ من قبل');
        $this->purge()->assertSessionHasNoErrors();
        $this->assertSame(0, array_sum($this->rowsOf($this->c->id)));
        $this->assertSame('2026-05-01', OdooConnection::onlyTrashed()->findOrFail($this->c->id)->deleted_at->toDateString());
        $this->assertSame([], ConnectionPurge::leftovers());
        // وبعد أن مُحيت صفوفُه يبقى معروفاً أن مصدرَها حُذف
        $this->assertSame(Unavailable::SOURCE_REMOVED, $this->sales($this->owner, $this->q('2026-08-20', '2026-09-14'))->state);
    }

    /* ───────────── الاتصالُ الافتراضي ───────────── */

    public function test_الافتراضي_يُمسح_مستوردُه_وحدَه_ويبقى_اتصالُه_وبطاقاتُه_وتفاصيلُه(): void
    {
        $this->bootOdooServer();
        $this->odooHost('main.example.test')->forceDelete();
        $this->odooOrder('main.example.test', 1, '2026-09-01 08:00:00', '40');
        $this->odooLine('main.example.test', 1, 1, '40');
        $this->odooOrder('main.example.test', 2, '2026-01-05 08:00:00', '5');
        foreach (['odoo.url' => 'https://main.example.test', 'odoo.db' => 'd', 'odoo.user' => 'r@example.test', 'odoo.key' => 'k'] as $k => $v) $this->hubSetting($k, $v);
        $row = DefaultConnection::adopt();
        $row->forceFill(['page_size' => 120, 'key_ends_on' => '2027-03-01', 'timeout_seconds' => 40])->save();
        $hub = $this->openOdoo($row, 1, $this->company('شركة الافتراضي'));
        MirrorSync::run($row->fresh(), 20);
        $q = $this->q('2026-08-20', '2026-09-14', c: $hub);
        $this->assertSame('40.000', $this->sales($this->owner, $q)->toArray()['current']);

        // زرُّه في قسم الاستيراد، ونموذجُه يظهر مرّةً واحدة
        $this->sure()->get(route('integrations.odoo'))->assertOk()->assertSee(route('integrations.odoo', ['purge' => 'default']));
        $seen = $this->get(route('integrations.odoo', ['purge' => 'default']))->assertOk()->assertSee('ويبقى الاتصالُ الافتراضي وبطاقاتُه كما هي');
        $this->assertSame(1, substr_count($seen->getContent(), 'id="purge"'));
        $this->purge('default', DefaultConnection::NAME)->assertSessionHasNoErrors()->assertSessionHas('ok', fn (string $v) => str_contains($v, 'وبقي الاتصالُ الافتراضي'));

        $this->assertSame(0, array_sum($this->rowsOf($row->id)));
        $this->assertSame(Unavailable::SOURCE_REMOVED, $this->sales($this->owner, $q)->state);
        $this->assertTrue(Odoo::configured());
        $this->assertSame(['19.0', 7], [Odoo::for(null)->serverVersion(), Odoo::for(null)->login()]);
        $new = OdooConnection::adopted();
        $this->assertNotSame($row->id, $new->id);
        $this->assertSame([120, '2027-03-01', 40, true, null, null], [$new->page_size, $new->key_ends_on->toDateString(), $new->timeout_seconds, $new->active, $new->key_cipher, $new->purged_companies]);

        // ويُستورد من جديدٍ إن أُريد، فتعود الأرقام
        $this->openOdoo($new, 1, $hub);
        MirrorSync::run($new->fresh(), 20);
        $this->assertSame('40.000', $this->sales($this->owner, $q)->toArray()['current']);
    }

    /* ───────────── ما بُني عليه ───────────── */

    public function test_كلُّ_رقمٍ_بُني_عليه_يقول_المصدر_حُذف_لا_صفراً(): void
    {
        $this->everythingOn();
        $this->stock(11, '4');
        $u = $this->reader([$this->co->id], self::ALL);
        $q = $this->q('2026-08-20', '2026-09-14');
        $this->assertSame('ok', $this->sales($u, $q)->state);
        $this->purge()->assertSessionHasNoErrors();

        $removed = Unavailable::SOURCE_REMOVED;
        foreach ([[$u, 'القارئ'], [$this->owner, 'المالك']] as [$who, $name]) {
            $answer = $this->sales($who, $q)->toArray();
            $this->assertSame([$removed, null], [$answer['state'], $answer['current'] ?? null], $name);
            $this->assertSame($removed, Books::for($who, $this->co->id)->stop, $name);
            $stock = StockBook::forReader($who, $this->co->id);
            $this->assertSame([$removed, $removed, $removed], [$stock->stock->state, $stock->sales->state, $stock->purchases->state], $name);
            $this->assertSame($removed, CustomerBook::forReader($who, $this->co->id)->coverage->state, $name);
            $this->assertSame($removed, Subscriptions::forReader($who, $this->co->id)->coverage()->state, $name);
            $this->assertStringContainsString('المصدرُ حُذف', json_encode(ProductClasses::forReader($who, $this->co->id), JSON_UNESCAPED_UNICODE), $name);
        }
        // وللعمل المجدول
        $this->assertSame($removed, SalesMetrics::compareForCompany($this->co->id, $q)->state);
        $this->assertSame($removed, Books::forCompany($this->co->id)->stop);
        $this->assertSame($removed, StockBook::forCompany($this->co->id)->stock->state);
        $this->assertSame($removed, CustomerBook::forCompany($this->co->id)->coverage->state);

        // والشاشاتُ نفسُها، والجوال
        $this->actingAs($u);
        foreach (['companysales.index' => ['period' => 'days30'], 'companysales.classes' => [], 'companybooks.index' => [], 'companystock.index' => [], 'companycustomers.index' => []] as $name => $x) {
            $this->get(route($name, ['company' => $this->co->id] + $x))->assertOk()->assertSee('المصدرُ حُذف');
        }
        $this->get(route('sources.quality', ['company' => $this->co->id]))->assertOk()->assertSee(RemovedSource::NOTE);
        $this->assertSame([RemovedSource::NOTE], array_values(array_unique(array_column(SourceQuality::rows($u, $this->co->id), 'state'))));
    }

    /** رُبطت بمصدرٍ آخر: عادت أرقامُها منه، ولم يعد يُقال إن مصدرَها حُذف */
    public function test_من_رُبطت_بغيره_عادت_أرقامُها(): void
    {
        $this->purge()->assertSessionHasNoErrors();
        $this->anew();
        $this->assertNotNull(RemovedSource::at($this->co->id));
        $s = $this->source($this->co, 'KWD', 9);
        $this->synced($s);
        $this->order('2026-09-01', [[11, '12']], [], $s);
        $this->assertNull(RemovedSource::at($this->co->id));
        $this->assertSame('12.000', $this->sales($this->owner, $this->q('2026-08-20', '2026-09-14'))->toArray()['current']);
        $this->actingAs($this->owner)->get(route('integrations.odoo'))->assertOk()->assertDontSee('المصدرُ حُذف لـ');
    }

    /** تنبيهٌ مفتوحٌ على رقمٍ ذهب مصدرُه لم «يتعافَ»: يُغلق بسببه، ويُسحب اقتراحُه، والمهمّةُ التي فتحها إنسانٌ تبقى له */
    public function test_التنبيهُ_يُغلق_بسببه_والاقتراحُ_يُسحب_والمهمةُ_تبقى_وتقول_إن_مصدرَها_حُذف(): void
    {
        $this->everythingOn();
        $this->item(12, 'شامبو');
        $this->order('2026-07-01', [[12, '1', ['quantity' => '180']]]);
        $this->stock(12, '4');
        $u = $this->reader([$this->co->id], self::ALL);
        $this->assertSame('raised', SalesWatch::check($this->co->id)['outcome']);
        $this->assertSame(1, (new StockWatch())->check($this->co->id)['raised']);
        AlertEngine::raise(SourceCheck::key('sales', $this->co->id), ['title' => 'اختلف رقمُ المبيعات عن أودو', 'domain' => SourceCheck::DOMAIN, 'company_id' => $this->co->id, 'recipients' => [$u->id]]);
        $this->actingAs($u)->post(route('companysales.followup'), ['company' => $this->co->id, 'metric' => 'sales.confirmed', 'from' => '2026-08-18', 'to' => '2026-09-14', 'compare' => 'previous', 'title' => 'اتصل بالموزّع', 'assignee_id' => $u->id])->assertRedirect();
        $task = Task::query()->sole();
        $this->assertStringNotContainsString(RemovedSource::NOTE, (string) TaskOrigin::of($task, $u)['label']);
        $told = DB::table('notifications_hub')->count();
        $open = AiProposal::query()->where('status', 'open')->pluck('id')->all();
        $this->assertNotSame([], $open);

        $this->purge()->assertSessionHasNoErrors();

        $rows = DB::table('alert_instances')->whereNull('rule_id')->where('company_id', $this->co->id)->orderBy('id')->get();
        $this->assertCount(3, $rows);
        foreach ($rows as $a) {
            $this->assertSame('resolved', $a->status, $a->title);
            $this->assertStringStartsWith('أُغلق بلا تعافٍ: المصدرُ حُذف', (string) $a->body, $a->title);
        }
        $this->assertSame($told, DB::table('notifications_hub')->count(), 'الإغلاقُ أشعر أحداً');
        $this->assertSame(0, AiProposal::query()->whereIn('id', $open)->where('status', 'open')->count());
        $this->actingAs($this->owner)->get(route('alerts.center', ['status' => 'resolved']))->assertOk()->assertSee('أُغلق بلا تعافٍ')->assertSee('المصدرُ حُذف');

        $this->anew();
        $kept = $task->fresh();
        $this->assertNotNull($kept);
        $this->assertSame([$task->title, $task->status, $u->id], [$kept->title, $kept->status, $kept->assignee_id]);
        $this->assertStringContainsString(RemovedSource::NOTE, TaskOrigin::of($kept, $u)['label']);
        $this->actingAs($u)->get(route('m.show', ['tasks', $kept->id]))->assertOk()->assertSee(RemovedSource::NOTE);

        // والرصدُ المجدول بعده لا يفتح شيئاً ولا يبدّل السبب
        foreach (['hub:sales-watch', 'hub:commerce-watch', 'hub:books-watch', 'hub:odoo-check'] as $cmd) $this->artisan($cmd);
        $this->assertSame(0, DB::table('alert_instances')->whereNull('rule_id')->where('company_id', $this->co->id)->where('status', '!=', 'resolved')->count());
        $this->assertSame(3, DB::table('alert_instances')->whereNull('rule_id')->where('body', 'like', 'أُغلق بلا تعافٍ: المصدرُ حُذف%')->count());
    }

    /** العمليّةُ قُتلت بين المسح والإغلاق: ما كان مفتوحاً يُغلقه الإكمالُ بسببه، والمطابقةُ وحدَها كذلك، ولا يُقال «تعافى» */
    public function test_مسحٌ_انقطع_قبل_الإغلاق_تُغلق_تنبيهاتُه_بسببها(): void
    {
        $this->everythingOn();
        $this->item(12, 'شامبو');
        $this->order('2026-07-01', [[12, '1', ['quantity' => '180']]]);
        $this->stock(12, '4');
        $cut = null;
        DB::listen(function ($q) use (&$cut) {
            if ($cut !== null && preg_match($cut, $q->sql) === 1) throw new \RuntimeException('انقطع');
        });
        $closed = fn () => DB::table('alert_instances')->whereNull('rule_id')->where('company_id', $this->co->id)->orderBy('id')->get()
            ->map(fn (object $a) => [$a->status, str_starts_with((string) $a->body, 'أُغلق بلا تعافٍ: المصدرُ حُذف')])->all();
        $this->assertSame('raised', SalesWatch::check($this->co->id)['outcome']);
        $this->assertSame(1, (new StockWatch())->check($this->co->id)['raised']);
        AlertEngine::raise(SourceCheck::key('books', $this->co->id), ['title' => 'اختلف الدفتر', 'domain' => SourceCheck::DOMAIN, 'company_id' => $this->co->id, 'recipients' => []]);

        // أثناء المحو: المهمّةُ تُكمله وتُغلق الثلاثة
        $cut = '/^delete from .odoo_(?!private_routes)/i';
        rescue(fn () => ConnectionPurge::order($this->c), null, false);
        $cut = null;
        $this->assertTrue($this->c->fresh()->trashed());
        $this->assertSame(['triggered', 'triggered', 'triggered'], array_column($closed(), 0));
        $this->artisan('hub:odoo-sync')->assertSuccessful();
        $this->assertNotNull($this->c->fresh()->purged_at);
        $this->assertSame([['resolved', true], ['resolved', true], ['resolved', true]], $closed());
        $this->assertSame(0, AiProposal::query()->where('status', 'open')->count());

        // وبعده: لا إكمالَ يجري، فتُغلقه المطابقةُ اليوميّة بالسبب نفسِه
        AlertEngine::raise(SourceCheck::key('sales', $this->co->id), ['title' => 'اختلفت المبيعات', 'domain' => SourceCheck::DOMAIN, 'company_id' => $this->co->id, 'recipients' => []]);
        $this->artisan('hub:odoo-check');
        $this->assertSame(['resolved', true], $closed()[3]);
    }

    /** من لا يقرأ أرقامَ الشركة لا يُقال له شيءٌ عن مصدرها: لا من شركةٍ أخرى، ولا بدورٍ بلا الوحدة، ولا وقد أُطفئت القدرة */
    public function test_لا_يُقال_عن_الحذف_لمن_لا_يقرأ_أرقامَ_الشركة(): void
    {
        $this->everythingOn();
        $theirs = $this->reader([$this->company('شركة باء')->id], self::ALL);
        $noModule = $this->reader([$this->co->id], ['clients' => ['v' => 1], 'tasks' => ['v' => 1]]);
        $noBooks = $this->reader([$this->co->id], ['fin' => ['v' => 1]]);
        $q = $this->q('2026-08-20', '2026-09-14');
        $task = Task::create(['title' => 'متابعة', 'company_id' => $this->co->id, 'assignee_id' => $noModule->id, 'status' => 'مفتوحة',
            'meta' => ['origin' => ['kind' => 'sales', 'module' => 'companies', 'record_id' => '', 'link' => '/company-sales?company=' . $this->co->id]]]);
        $answers = fn (User $u) => [$this->sales($u, $q)->state, Books::for($u, $this->co->id)->stop, StockBook::forReader($u, $this->co->id)->stock->state, CustomerBook::forReader($u, $this->co->id)->coverage->state,
            Subscriptions::forReader($u, $this->co->id)->coverage()->state, TaskOrigin::of($task, $u)];
        $no = Unavailable::NOT_PERMITTED;
        $this->purge()->assertSessionHasNoErrors();

        $this->assertSame([Unavailable::NO_SOURCE, Unavailable::NO_BOOKS, Unavailable::NO_SUPPLY, Unavailable::NO_SOURCE, Unavailable::NO_SOURCE], array_slice($answers($theirs), 0, 5));
        $this->assertSame([$no, $no, $no, $no, $no], array_slice($answers($noModule), 0, 5));
        $this->assertSame([Unavailable::SOURCE_REMOVED, $no, $no], array_slice($answers($noBooks), 0, 3));
        $this->anew();
        $this->assertSame([[$this->co->id], []], [RemovedSource::companies($this->owner), RemovedSource::companies(null)]);
        foreach ([$theirs, $noModule] as $u) {
            $this->assertStringNotContainsString(RemovedSource::NOTE, json_encode($answers($u), JSON_UNESCAPED_UNICODE));
            $this->assertSame([], RemovedSource::companies($u));
            $this->anew();
            $this->assertFalse(RemovedSource::toldTo($u, $this->co->id));
            $this->actingAs($u);
            foreach (['companysales.index', 'companybooks.index', 'companystock.index', 'companycustomers.index', 'sources.quality'] as $name) {
                $this->assertStringNotContainsString(RemovedSource::NOTE, (string) $this->get(route($name, ['company' => $this->co->id]))->getContent(), $name);
            }
        }
        // وأُطفئت: كما لو لم يُفعَّل
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $this->co->id, false, 'إيقاف');
        foreach ([$this->owner, $noBooks] as $u) {
            $this->assertSame(Unavailable::NO_SOURCE, $this->sales($u, $q)->state);
            $this->assertFalse(RemovedSource::toldTo($u, $this->co->id));
        }
        $this->assertSame([], RemovedSource::companies($this->owner));
    }

    /** ما سُجّل على الشركة من عمل أصحابها لا يُمسّ: القدراتُ، والمهامّ، وأسعارُ الصرف، والشركةُ نفسُها */
    public function test_عملُ_الناس_لا_يُمسّ(): void
    {
        $this->everythingOn();
        $on = DB::table('company_features')->orderBy('id')->get()->all();
        $this->purge()->assertSessionHasNoErrors();
        $this->assertEquals($on, DB::table('company_features')->orderBy('id')->get()->all());
        $this->assertNotNull(Company::query()->find($this->co->id));
        $this->assertSame(0, OdooCompany::query()->count());
    }

    /** اسمُ شركةٍ معرّفُها جزءٌ من آخر لا يُخلط: المطابقةُ بالمعرّف كاملاً */
    public function test_المعرّفُ_يُقابَل_كاملاً(): void
    {
        $this->purge()->assertSessionHasNoErrors();
        $this->anew();
        $this->assertNotNull(RemovedSource::at($this->co->id));
        foreach ([substr($this->co->id, 0, 20), '%', '_', str_repeat('_', 36), (string) Str::uuid(), ''] as $id) $this->assertNull(RemovedSource::at($id), $id);
    }
}
