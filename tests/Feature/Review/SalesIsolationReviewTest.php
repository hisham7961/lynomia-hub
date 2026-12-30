<?php

namespace Tests\Feature\Review;

use App\Models\AiProposal;
use App\Models\HubNotification;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Insights\Sales\SalesFollowUp;
use App\Support\Insights\Sales\SalesWatch;
use App\Support\Ops\AlertFindings;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** مراجعةٌ مستقلّة: كلُّ اختبارٍ يصف السلوكَ الصحيح، والساقطُ منها عيبٌ مثبَت */
class SalesIsolationReviewTest extends TestCase
{
    use InteractsWithMobileAuth, MirrorFixture;

    private const FULL = ['fin' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1, 'e' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-09-15 08:10', config('app.timezone')));
        $this->bootMirror();
        CompanyFeatures::set($this->owner, SalesWatch::FEATURE, $this->co->id, true, 'تجربة');
        $this->product(11, 'كريم الشمس');
        $this->product(12, 'شامبو');
        $this->order('2026-08-01', [[11, '700'], [12, '300']]);
        $this->order('2026-09-01', [[11, '600']]);
    }

    private function sharedProductQuery(): array
    {
        $b = $this->company('شركة باء');
        $sb = $this->source($b, 'KWD', 2, $this->src->connection_id);
        $this->product(77, 'سرّ شركة باء');
        $this->order('2026-09-02', [[77, '50']], [], $sb);

        return ['company' => $this->co->id, 'metric' => 'sales.confirmed', 'from' => '2026-08-18', 'to' => '2026-09-14',
            'by' => 'product', 'group' => 'p:' . $this->src->connection_id . ':77'];
    }

    public function test_group_key_does_not_name_another_companys_product_web(): void
    {
        $q = $this->sharedProductQuery();
        $r = $this->actingAs($this->reader([$this->co->id], self::FULL))->get(route('companysales.evidence', $q));
        $this->assertStringNotContainsString('سرّ شركة باء', (string) $r->getContent());
    }

    public function test_group_key_does_not_name_another_companys_product_mobile(): void
    {
        $q = $this->sharedProductQuery();
        $u = $this->reader([$this->co->id], self::FULL);
        $r = $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']))->getJson('/api/mobile/v1/ops/sales/evidence?' . http_build_query($q));
        $this->assertStringNotContainsString('سرّ شركة باء', json_encode($r->json(), JSON_UNESCAPED_UNICODE));
    }

    private function salesAlertsFor(User $u): int
    {
        return AlertFindings::visible(DB::table('alert_instances'), $u)->where('domain', 'sales')->where('status', '!=', 'resolved')->count();
    }

    public function test_alert_does_not_outlive_the_mirror_switch(): void
    {
        SalesWatch::check($this->co->id);
        $u = $this->reader([$this->co->id], self::FULL, ['flags' => ['monitor' => 1]]);
        $this->assertSame(1, $this->salesAlertsFor($u));
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $this->co->id, false, 'أوقفنا العرض');
        $this->artisan('hub:sales-watch');
        $this->actingAs($u)->get(route('companysales.index', ['company' => $this->co->id]))->assertDontSee('كريم الشمس');
        $html = (string) $this->actingAs($u)->get(route('alerts.center'))->assertOk()->getContent();
        $this->assertStringNotContainsString('شامبو', $html, 'أسماءُ المنتجات ما زالت معروضةً بعد إيقاف العرض');
        $this->assertSame(0, $this->salesAlertsFor($u));
    }

    public function test_alert_does_not_outlive_the_watch_switch(): void
    {
        SalesWatch::check($this->co->id);
        CompanyFeatures::set($this->owner, SalesWatch::FEATURE, $this->co->id, false, 'أوقفنا الرصد');
        $this->artisan('hub:sales-watch');
        $this->assertSame('resolved', DB::table('alert_instances')->where('dedup_key', SalesWatch::key($this->co->id))->value('status'));
    }

    public function test_proposal_is_not_approvable_after_the_watch_is_switched_off(): void
    {
        SalesWatch::check($this->co->id);
        $u = $this->reader([$this->co->id], self::FULL);
        $p = AiProposal::where('kind', SalesFollowUp::KIND)->sole();
        CompanyFeatures::set($this->owner, SalesWatch::FEATURE, $this->co->id, false, 'أوقفنا الرصد');
        $this->artisan('hub:sales-watch');
        $this->actingAs($u)->post(route('ai.proposals.apply', $p->id));
        $this->assertSame(0, Task::count(), 'اعتُمد اقتراحُ قدرةٍ مُطفأة');
    }

    public function test_the_company_switch_needs_identity_from_both_doors(): void
    {
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $this->co->id, false, 'إيقاف');
        $this->actingAs($this->owner)->post(route('integrations.odoo.feature'), ['company_id' => $this->co->id, 'enabled' => 1, 'reason' => 'سبب']);
        $this->assertFalse(CompanyFeatures::on(MirrorScope::FEATURE, $this->co->id), 'فُتحت بلا تأكيد هويّة، وشاشةُ القدرات تشترطه');
    }

    /** @return array<string, array{0: string}> */
    public static function withdrawals(): array
    {
        return ['company' => ['company'], 'total hidden' => ['field'], 'module' => ['module']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('withdrawals')]
    public function test_notification_text_after_access_is_withdrawn(string $how): void
    {
        $u = $this->reader([$this->co->id], self::FULL);
        SalesWatch::check($this->co->id);
        $this->assertSame(1, HubNotification::where('user_id', $u->id)->count());
        match ($how) {
            'company' => $u->update(['companies' => [$this->company('شركة باء')->id]]),
            'field' => $u->role->update(['field_rules' => ['fin' => ['total' => 'hide']]]),
            'module' => $u->role->update(['matrix' => ['tasks' => ['v' => 1]]]),
        };
        $u = User::find($u->id);
        $json = $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']))->getJson('/api/mobile/v1/notifications')->assertOk()->json();
        $this->assertStringNotContainsString('شامبو', json_encode($json, JSON_UNESCAPED_UNICODE));
    }

    public function test_absurd_page_number_is_not_a_server_error(): void
    {
        $u = $this->reader([$this->co->id], self::FULL);
        $q = ['company' => $this->co->id, 'metric' => 'sales.confirmed', 'from' => '2026-08-18', 'to' => '2026-09-14', 'page' => '9223372036854775807'];
        $this->assertLessThan(500, $this->actingAs($u)->get(route('companysales.evidence', $q))->getStatusCode());
    }

    public function test_unlinking_the_odoo_company_withdraws_alert_and_proposal(): void
    {
        SalesWatch::check($this->co->id);
        $u = $this->reader([$this->co->id], self::FULL);
        $this->src->forceFill(['company_id' => $this->company('شركة باء')->id])->save();
        $this->artisan('hub:sales-watch');
        $this->assertSame([0, 0], [$this->salesAlertsFor($u), ProposalService::openFor($u)->count()]);
    }

    public function test_incident_opened_from_a_sales_alert_stays_inside_its_company(): void
    {
        SalesWatch::check($this->co->id);
        $id = DB::table('alert_instances')->where('dedup_key', SalesWatch::key($this->co->id))->value('id');
        $this->actingAs($this->owner)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])->post(route('alerts.incident', $id));
        $this->assertSame(0, DB::table('incidents')->count(), 'الحوادثُ تُقرأ في كلِّ شركة: لا يدخلها تنبيهُ شركة');
        $html = (string) $this->get(route('alerts.center'))->assertOk()->assertSee('انخفضت مبيعات')->getContent();
        $this->assertStringNotContainsString(route('alerts.incident', $id), $html, 'زرٌّ يُردّ');
    }
}
