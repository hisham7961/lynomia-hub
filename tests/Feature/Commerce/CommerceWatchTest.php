<?php

namespace Tests\Feature\Commerce;

use App\Models\AiProposal;
use App\Models\HubNotification;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use App\Support\Insights\Commerce\CaseWatch;
use App\Support\Insights\Commerce\CustomerWatch;
use App\Support\Insights\Commerce\StockWatch;
use App\Support\Ops\AlertFindings;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** حالةٌ ⇒ تنبيهٌ واحد ⇒ اقتراحٌ واحدٌ للشركة ⇒ قرارُ إنسان. ويُغلق بزوالها وبالإطفاء، ولا يُحكم على مصدرٍ متوقّف */
class CommerceWatchTest extends TestCase
{
    use MirrorFixture;

    private const TASKS = ['tasks' => ['v' => 1, 'a' => 1, 'e' => 1]];

    private const STOCK = ['fin' => ['v' => 1], 'stock' => ['v' => 1], 'purchases' => ['v' => 1]] + self::TASKS;

    private const NAMES = ['fin' => ['v' => 1], 'clients' => ['v' => 1]] + self::TASKS;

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
        $this->item(12, 'شامبو');
        $this->customer(7, 'صيدليةُ الواحة');
        $this->customer(8, 'عيادةُ النور');
    }

    /** معدّلُه ٢ كلَّ يوم */
    private function selling(int $id, int $customer = 9): void
    {
        $this->order('2026-08-01', [[$id, '1', ['quantity' => '5']]], ['partner_odoo_id' => $customer]);
        $this->order('2026-12-01', [[$id, '1', ['quantity' => '180']]], ['partner_odoo_id' => $customer]);
    }

    /** كلَّ عشرة أيّامٍ ثم صمتٌ شهرين */
    private function stopped(int $customer, string $amount = '5000'): void
    {
        foreach (['2026-10-02', '2026-10-12', '2026-10-22', '2026-11-01'] as $d) $this->order($d, [[99, $amount]], ['partner_odoo_id' => $customer]);
    }

    /** @return array<string, string> مفتاحُ الحالة ⇒ حالُ تنبيهها */
    private function alerts(string $domain): array
    {
        return DB::table('alert_instances')->where('domain', $domain)->orderBy('id')->pluck('status', 'dedup_key')
            ->mapWithKeys(fn ($s, $k) => [substr((string) strrchr((string) $k, ':'), 1) => $s])->all();
    }

    private function visible(User $u, string $domain): int
    {
        return AlertFindings::visible(DB::table('alert_instances'), $u)->where('domain', $domain)->count();
    }

    public function test_كلُّ_صنفٍ_تنبيهٌ_واحد_والاقتراحُ_واحدٌ_مهما_تكرّر_التشغيل(): void
    {
        $this->selling(11);
        $this->selling(12);
        $this->stock(11, '4');
        $u = $this->reader([$this->co->id], self::STOCK);
        $w = new StockWatch();
        $this->assertSame(['outcome' => 'ok', 'open' => 2, 'raised' => 2, 'closed' => 0], $w->check($this->co->id));
        $this->assertSame(['outcome' => 'ok', 'open' => 2, 'raised' => 0, 'closed' => 0], $w->check($this->co->id));
        $this->artisan('hub:commerce-watch')->assertExitCode(0);

        $this->assertSame(['triggered', 'triggered'], array_values($this->alerts('supply')));
        $this->assertSame(2, HubNotification::where('user_id', $u->id)->count());
        $p = AiProposal::where('kind', 'stockout_followup')->sole();
        $this->assertStringContainsString('كريم الشمس: يكفي 2 يوماً', json_decode($p->proposed_value, true)['body']);
        $this->assertStringContainsString('شامبو: نفد', json_decode($p->proposed_value, true)['body']);
        $this->assertSame(0, Task::count(), 'لا مهمّةَ بلا اعتماد');
        $this->assertSame(0, DB::table('odoo_purchase_orders')->count(), 'لا أمرَ شراء');
    }

    public function test_ما_طُلب_ولم_يصل_لا_يُكشف_في_التنبيه_ووصولُه_يُغلقه(): void
    {
        $this->selling(11);
        $this->stock(11, '4');
        $this->purchase('2026-12-20', '2027-01-15', [[11, '314159', '0']]);
        $w = new StockWatch();
        $this->assertSame(1, $w->check($this->co->id)['raised']);
        $a = DB::table('alert_instances')->where('domain', 'supply')->sole();
        $this->assertStringNotContainsString('314159', $a->title . $a->body . AiProposal::sole()->proposed_value);

        $this->stock(11, '400', '0', 9);
        $this->assertSame(['outcome' => 'ok', 'open' => 0, 'raised' => 0, 'closed' => 1], $w->check($this->co->id));
        $this->assertSame(['11' => 'resolved'], $this->alerts('supply'));
        $this->assertSame('superseded', AiProposal::sole()->status);
    }

    public function test_مصدرٌ_متوقّفٌ_لا_يُنبّه_ولا_يُشفي_والإطفاءُ_يُغلق(): void
    {
        $this->selling(11);
        $this->stock(11, '4');
        $w = new StockWatch();
        $w->check($this->co->id);
        $this->supplied(null, '2026-12-20 20:59:59');
        $this->stock(11, '400', '0', 9);
        $this->assertSame('unknown', $w->check($this->co->id)['outcome']);
        $this->assertSame(['triggered', 'open'], [$this->alerts('supply')['11'], AiProposal::sole()->status]);

        CompanyFeatures::set($this->owner, $w->feature(), $this->co->id, false, 'إيقاف');
        $this->artisan('hub:commerce-watch')->assertExitCode(0);
        $this->assertSame(['resolved', 'superseded'], [$this->alerts('supply')['11'], AiProposal::sole()->status]);
        $this->assertSame([], $w->companies());
    }

    public function test_إطفاءُ_المصدر_نفسِه_يُغلق(): void
    {
        $this->selling(11);
        $w = new StockWatch();
        $w->check($this->co->id);
        CompanyFeatures::set($this->owner, 'sources.odoo_supply', $this->co->id, false, 'إيقاف');
        $this->assertSame(['off', 1], [$w->check($this->co->id)['outcome'], count($this->alerts('supply'))]);
        $this->assertSame(['resolved'], array_values($this->alerts('supply')));
    }

    public function test_المفتوحُ_معاً_محدودٌ_والأهمُّ_أوّلاً(): void
    {
        for ($i = 21; $i <= 33; $i++) {
            $this->item($i, "صنف {$i}");
            $this->order('2026-08-01', [[$i, (string) $i, ['quantity' => '5']]], ['partner_odoo_id' => 9]);
            $this->order('2026-12-01', [[$i, (string) $i, ['quantity' => '90']]], ['partner_odoo_id' => 9]);
        }
        $this->assertSame(CaseWatch::MAX_OPEN, (new StockWatch())->check($this->co->id)['open']);
        $this->assertSame(range(33, 24), array_keys($this->alerts('supply')), 'الأكثرُ مبيعاً أوّلاً');
    }

    public function test_عميلٌ_مهمٌّ_توقّف_ثم_اشترى_والصغيرُ_لا_يُنبَّه_عليه(): void
    {
        $this->stopped(7);
        $this->stopped(8, '1');
        $w = new CustomerWatch();
        $this->assertSame(1, $w->check($this->co->id)['raised']);
        $this->assertSame(['7' => 'triggered'], $this->alerts('customers'));
        $a = DB::table('alert_instances')->where('domain', 'customers')->sole();
        $this->assertStringContainsString('صيدليةُ الواحة', $a->title);
        $this->assertStringNotContainsString('5000', $a->title . $a->body);
        $p = AiProposal::where('kind', 'customer_followup')->sole();
        $this->assertStringNotContainsString('الواحة', $p->proposed_value . $p->rationale . $p->current_value, 'نصُّ المهمّة يُسند إلى من قد لا يرى الأسماء');

        $this->order('2026-12-29', [[99, '1']], ['partner_odoo_id' => 7]);
        $w->check($this->co->id);
        $this->assertSame(['7' => 'resolved'], $this->alerts('customers'));
        $this->assertSame('superseded', $p->fresh()->status);
    }

    public function test_توقّفٌ_قديمٌ_ليس_خبراً(): void
    {
        foreach (['2025-10-02', '2025-10-12', '2025-10-22', '2025-11-01'] as $d) $this->order($d, [[99, '5000']], ['partner_odoo_id' => 7]);
        $this->assertSame(0, (new CustomerWatch())->check($this->co->id)['raised']);
    }

    public function test_من_يقرأ_التنبيه_هو_من_يقرأ_شاشتَه_الآن(): void
    {
        $this->selling(11);
        $this->stopped(7);
        $other = $this->company('شركة باء');
        $s2 = $this->source($other, 'KWD');
        $this->synced($s2);
        $this->supplied($s2);
        $readers = ['stock' => $this->reader([$this->co->id], self::STOCK), 'names' => $this->reader([$this->co->id], self::NAMES), 'sales' => $this->reader([$this->co->id], ['fin' => ['v' => 1]] + self::TASKS),
            'module' => $this->reader([$this->co->id], ['stock' => ['v' => 1], 'clients' => ['v' => 1]] + self::TASKS), 'other' => $this->reader([$other->id], self::STOCK + self::NAMES)];
        (new StockWatch())->check($this->co->id);
        (new CustomerWatch())->check($this->co->id);

        $saw = fn (User $u) => [$this->visible($u, 'supply'), $this->visible($u, 'customers'), HubNotification::where('user_id', $u->id)->count()];
        $this->assertSame(['stock' => [1, 0, 1], 'names' => [0, 1, 1], 'sales' => [0, 0, 0], 'module' => [0, 0, 0], 'other' => [0, 0, 0]], array_map($saw, $readers));
        $follow = fn (User $u) => [(new StockWatch())->kind() => \App\Support\Insights\Commerce\CaseFollowUp::of(new StockWatch())->mayDecide($u, $this->co->id), 'c' => \App\Support\Insights\Commerce\CaseFollowUp::of(new CustomerWatch())->mayDecide($u, $this->co->id)];
        $this->assertSame([[true, false], [false, true], [false, false], [false, false], [false, false]], array_values(array_map(fn (User $u) => array_values($follow($u)), $readers)));

        CompanyFeatures::set($this->owner, 'sources.odoo_supply', $this->co->id, false, 'إيقاف');
        $this->assertSame(0, $this->visible($readers['stock']->fresh(), 'supply'), 'أُوقف عرضُ المخزون فلا يُقرأ تنبيهُه وإن لم يُغلق بعد');
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $this->co->id, false, 'إيقاف');
        $this->assertSame(0, $this->visible($readers['names']->fresh(), 'customers'));
    }

    public function test_حسابان_لهما_المعرّفاتُ_نفسُها_تنبيهُ_كلٍّ_لشركته(): void
    {
        $other = $this->company('شركة باء');
        $s2 = $this->source($other, 'KWD');
        $this->synced($s2);
        $this->supplied($s2);
        CompanyFeatures::set($this->owner, 'supply.stockout_watch', $other->id, true, 'تجربة');
        $this->item(11, 'صنفُ باء', true, $s2);
        $this->stock(11, '900', '0', 8, $s2);
        $this->selling(11);
        $this->artisan('hub:commerce-watch')->assertExitCode(0);
        $a = DB::table('alert_instances')->where('domain', 'supply')->sole();
        $this->assertSame([(string) $this->co->id, true], [(string) $a->company_id, str_contains($a->title, 'كريم الشمس')]);
    }

    public function test_الاعتمادُ_مهمّةٌ_واحدة_ولا_اقتراحَ_وهي_مفتوحة_ثم_الجديدُ_وحدَه(): void
    {
        $this->selling(11);
        $w = new StockWatch();
        $w->check($this->co->id);
        $u = $this->reader([$this->co->id], self::STOCK);
        $form = ['company' => $this->co->id, 'title' => 'اتصل بالمورّد'];
        $this->actingAs($u)->get(route('companystock.index', ['company' => $this->co->id]))->assertOk()->assertSee('مهمّةٌ مقترحةٌ تنتظر قرارك');
        $this->actingAs($u)->post(route('companystock.followup'), $form)->assertRedirect(route('m.show', ['tasks', Task::sole()->id]));
        $this->actingAs($u)->post(route('companystock.followup'), $form)->assertRedirect(route('m.show', ['tasks', Task::sole()->id]));
        $this->assertSame([1, 'applied'], [Task::count(), AiProposal::sole()->status]);

        $this->travel(1)->hours();
        $this->selling(12);
        $w->check($this->co->id);
        $this->assertSame(1, AiProposal::count(), 'المهمّةُ قائمة');
        Task::sole()->forceFill(['status' => 'مكتملة'])->save();
        $w->check($this->co->id);
        $new = AiProposal::where('status', 'open')->sole();
        $this->assertStringContainsString('شامبو', $new->proposed_value);
        $this->assertStringNotContainsString('كريم الشمس', $new->proposed_value, 'حُسم أمرُه بالمهمّة السابقة');
    }

    public function test_الرفضُ_بسببٍ_ولا_يعود_للحالة_نفسِها(): void
    {
        $this->stopped(7);
        $w = new CustomerWatch();
        $w->check($this->co->id);
        $u = $this->reader([$this->co->id], self::NAMES);
        $this->actingAs($u)->post(route('companycustomers.followup.reject'), ['company' => $this->co->id])->assertSessionHasErrors('reason');
        $this->actingAs($u)->post(route('companycustomers.followup.reject'), ['company' => $this->co->id, 'reason' => 'موسم'])->assertSessionHas('ok');
        $w->check($this->co->id);
        $this->assertSame(['rejected', 1, 0], [AiProposal::sole()->status, AiProposal::count(), Task::count()]);

        $no = $this->reader([$this->co->id], ['fin' => ['v' => 1]] + self::TASKS);
        $this->actingAs($no)->post(route('companycustomers.followup'), ['company' => $this->co->id])->assertNotFound();
        $this->actingAs($this->reader([], self::NAMES))->post(route('companycustomers.followup'), ['company' => 'x'])->assertNotFound();
        $this->assertSame(0, Task::count());
    }

    public function test_سجلُّ_النشاط_لا_يسمّي_العميلَ_عند_الإقرار(): void
    {
        $this->stopped(7);
        (new CustomerWatch())->check($this->co->id);
        $id = DB::table('alert_instances')->where('domain', 'customers')->sole()->id;
        $this->actingAs($this->owner)->post(route('alerts.ack', $id))->assertSessionHas('ok');
        $this->assertSame('acknowledged', $this->alerts('customers')['7']);
        $this->assertSame(0, DB::table('audits')->where('name', 'like', '%الواحة%')->count());
    }
}
