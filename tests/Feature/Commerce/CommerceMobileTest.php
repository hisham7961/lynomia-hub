<?php

namespace Tests\Feature\Commerce;

use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use App\Support\Insights\Commerce\CustomerWatch;
use App\Support\Insights\Commerce\StockWatch;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** المخزونُ والعملاءُ من الهاتف: الأرقامُ نفسُها، والإشعارُ يفتحها، والقرارُ من هناك مهمّةٌ واحدة */
class CommerceMobileTest extends TestCase
{
    use InteractsWithMobileAuth, MirrorFixture;

    private const B = '/api/mobile/v1/ops/';

    private const ALL = ['fin' => ['v' => 1], 'clients' => ['v' => 1], 'stock' => ['v' => 1], 'purchases' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1, 'e' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-31 08:25', config('app.timezone')));
        $this->bootMirror();
        $this->supplied();
        Setting::updateOrCreate(['key' => 'commerce.lead_days'], ['value' => '10']);
        Cache::forget('settings:all');
        foreach ([new StockWatch(), new CustomerWatch()] as $w) CompanyFeatures::set($this->owner, $w->feature(), $this->co->id, true, 'تجربة');
        $this->item(11, 'كريم الشمس');
        $this->customer(7, 'صيدليةُ الواحة');
        foreach (['2026-10-02', '2026-10-12', '2026-10-22', '2026-11-01'] as $d) $this->order($d, [[11, '5000', ['quantity' => '45']]]);
        $this->stock(11, '6');
    }

    private function as(User $u): static
    {
        return $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
    }

    public function test_المخزونُ_وصنفُه_والإشعارُ_يفتح_الصنف_والاعتمادُ_مهمّةٌ_واحدة(): void
    {
        $u = $this->reader([$this->co->id], self::ALL);
        (new StockWatch())->check($this->co->id);
        $h = $this->as($u);
        $n = $h->getJson('/api/mobile/v1/notifications')->assertOk()->json('data');
        $n = ($n['items'] ?? $n['notifications'] ?? $n)[0];
        $this->assertSame('stock_item', $n['screen']['name']);
        $h->getJson(self::B . 'stock/item?' . http_build_query($n['screen']['params']))->assertOk()->assertJsonPath('data.name', 'كريم الشمس')->assertJsonPath('data.cover', 3)
            ->assertJsonPath('data.records.levels.0.quantity', '6')->assertJsonPath('data.state_label', 'ينفد قبل وصول التوريد');
        $h->getJson(self::B . 'stock')->assertOk()->assertJsonPath('data.counts.needs', 1)->assertJsonPath('data.items.0.rate', '2')->assertJsonPath('data.items.0.class', 'A')->assertJsonPath('data.followup.proposed', true);
        $h->getJson(self::B . 'stock/item?item=x')->assertNotFound();

        $body = ['company' => $this->co->id];
        $h->postJson(self::B . 'stock/followup', $body, ['Idempotency-Key' => 'k-1'])->assertCreated()->assertJsonPath('data.task.id', Task::sole()->id);
        $h->postJson(self::B . 'stock/followup', $body, ['Idempotency-Key' => 'k-1'])->assertCreated();
        $h->postJson(self::B . 'stock/followup', $body)->assertOk()->assertJsonPath('data.created', false);
        $this->assertSame(1, Task::count());
    }

    public function test_العملاءُ_وقوائمُهم_والرفض(): void
    {
        (new CustomerWatch())->check($this->co->id);
        $h = $this->as($this->reader([$this->co->id], self::ALL));
        $h->getJson(self::B . 'customers')->assertOk()->assertJsonPath('data.lapsed.count', 1)->assertJsonPath('data.lapsed.rows.0.name', 'صيدليةُ الواحة')->assertJsonPath('data.segments.total', '20000.000')
            ->assertJsonPath('data.subscriptions.state', 'none')->assertJsonMissingPath('data.segments.members');
        $h->getJson(self::B . 'customers/list?list=lapsed')->assertOk()->assertJsonPath('data.kind', 'lapsed')->assertJsonPath('data.items.0.last', '2026-11-01');
        $h->getJson(self::B . 'customers/list?list=zz')->assertNotFound();
        $h->postJson(self::B . 'customers/followup/reject', ['company' => $this->co->id])->assertStatus(422);
        $h->postJson(self::B . 'customers/followup/reject', ['company' => $this->co->id, 'reason' => 'موسم'])->assertOk();
        $this->assertSame(0, Task::count());
    }

    public function test_القائمةُ_قبل_اكتمال_الاستيراد_تقول_سببَها_لا_منعَ_الصلاحية(): void
    {
        \DB::table('odoo_sync_cursors')->where('entity', 'partners')->update(['first_completed_at' => null]);
        $u = $this->reader([$this->co->id], self::ALL);
        $res = $this->as($u)->getJson(self::B . 'customers/list?list=lapsed')->assertOk()->assertJsonPath('data.items', [])->assertJsonPath('data.count', 0);
        $this->assertNotSame('ok', $res->json('data.state'));
        $this->assertNotEmpty($res->json('data.reason'));
        $this->actingAs($u)->get(route('companycustomers.records', ['company' => $this->co->id, 'list' => 'lapsed']))->assertOk()->assertSee($res->json('data.reason'))->assertDontSee('لا شيءَ في هذه القائمة الآن');
    }

    public function test_العزل_شركةٌ_أخرى_ودورٌ_بلا_الوحدة_وحسابان_وقدرةٌ_مطفأة(): void
    {
        $other = $this->company('شركة باء');
        $s2 = $this->source($other, 'KWD');
        $this->synced($s2);
        $this->supplied($s2);
        $this->item(11, 'صنفُ باء', true, $s2);
        $this->stock(11, '3', '0', 8, $s2);
        $h = $this->as($this->reader([$other->id], self::ALL));
        foreach (['stock', 'customers', 'customers/list'] as $p) $h->getJson(self::B . $p . '?list=lapsed&company=' . $this->co->id)->assertNotFound();
        foreach (['stock', 'customers'] as $p) $h->postJson(self::B . $p . '/followup', ['company' => $this->co->id])->assertNotFound();
        $h->getJson(self::B . "stock/item?company={$other->id}&item=p:{$this->src->connection_id}:11")->assertNotFound();
        $all = $h->getJson(self::B . 'stock?state=all')->assertOk();
        $this->assertSame(['صنفُ باء'], array_column($all->json('data.items'), 'name'));

        $h = $this->as($this->reader([$this->co->id], ['fin' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1]]));
        $h->getJson(self::B . 'stock')->assertForbidden();
        $h->getJson(self::B . 'overview')->assertOk()->assertJsonPath('data.access.stock', false)->assertJsonPath('data.access.customers', true);
        $blind = $h->getJson(self::B . 'customers')->assertOk()->assertJsonPath('data.names_visible', false)->assertJsonPath('data.lapsed.rows', []);
        $this->assertStringNotContainsString('الواحة', self::text($blind));
        $h->getJson(self::B . 'customers/list?list=lapsed')->assertNotFound();
        $h->postJson(self::B . 'customers/followup', ['company' => $this->co->id])->assertForbidden();

        CompanyFeatures::set($this->owner, 'sources.odoo_supply', $this->co->id, false, 'إيقاف');
        $this->as($this->reader([$this->co->id], self::ALL))->getJson(self::B . 'stock')->assertForbidden();
        $this->assertSame(0, Task::count());
    }

    public function test_إشعارٌ_يسمّي_عميلاً_يُحجب_عمّن_فقد_رؤيةَ_الأسماء(): void
    {
        $u = $this->reader([$this->co->id], self::ALL);
        (new CustomerWatch())->check($this->co->id);
        $h = $this->as($u);
        $this->assertStringContainsString('الواحة', self::text($h->getJson('/api/mobile/v1/notifications')->assertOk()));
        $u->role->forceFill(['matrix' => ['clients' => ['v' => 0]] + $u->role->matrix])->save();
        $this->assertStringNotContainsString('الواحة', self::text($h->getJson('/api/mobile/v1/notifications')->assertOk()));
    }

    public function test_موافقةٌ_مسبقةٌ_على_المهامّ_لا_تُتجاوز(): void
    {
        Setting::updateOrCreate(['key' => 'approval.rules'], ['value' => 'tasks:a']);
        Cache::forget('settings:all');
        (new StockWatch())->check($this->co->id);
        $h = $this->as($this->reader([$this->co->id], self::ALL));
        $h->getJson(self::B . 'stock')->assertOk()->assertJsonPath('data.followup.can_decide', false);
        $h->postJson(self::B . 'stock/followup', ['company' => $this->co->id])->assertForbidden();
        $this->assertSame(0, Task::count());
    }

    /** الجوابُ بحروفه: الجسمُ الخامُ يهرّب العربيةَ (`\u0635`) فلا يُبحث فيه عن اسم */
    private static function text(\Illuminate\Testing\TestResponse $r): string
    {
        return (string) json_encode($r->json(), JSON_UNESCAPED_UNICODE);
    }
}
