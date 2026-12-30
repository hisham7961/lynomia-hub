<?php

namespace Tests\Feature\Sales;

use App\Models\AiProposal;
use App\Models\HubNotification;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Insights\Sales\SalesFollowUp;
use App\Support\Insights\Sales\SalesWatch;
use App\Support\Ops\AlertFindings;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** المسارُ كلُّه: انخفاضٌ ⇒ تنبيهٌ واحد ⇒ اقتراحٌ ⇒ قرارُ إنسان ⇒ مهمّةٌ واحدة */
class SalesDeclineTest extends TestCase
{
    use MirrorFixture;

    private const FULL = ['fin' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1, 'e' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-09-15 08:10', config('app.timezone')));
        $this->bootMirror();
        CompanyFeatures::set($this->owner, SalesWatch::FEATURE, $this->co->id, true, 'تجربة');
        $this->product(11, 'كريم الشمس');
        $this->product(12, 'شامبو');
    }

    /** آخرُ ٢٨ يوماً: ١٨ آب ← ١٤ أيلول، وقبلها ٢١ تموز ← ١٧ آب */
    private function decline(string $now = '600'): void
    {
        $this->order('2026-08-01', [[11, '700'], [12, '300']]);
        $this->order('2026-09-01', [[11, $now]]);
    }

    private function alert(): ?object
    {
        return DB::table('alert_instances')->where('dedup_key', SalesWatch::key($this->co->id))->first();
    }

    private function form(array $x = []): array
    {
        return $x + ['company' => $this->co->id, 'metric' => 'sales.confirmed', 'from' => '2026-08-18', 'to' => '2026-09-14', 'compare' => 'previous'];
    }

    public function test_decline_raises_one_alert_and_one_proposal_however_often_it_runs(): void
    {
        $this->decline();
        $reader = $this->reader([$this->co->id], self::FULL);

        $this->assertSame(['outcome' => 'raised', 'pct' => '-40.00', 'metric' => 'sales.confirmed'], SalesWatch::check($this->co->id));
        $this->assertSame('updated', SalesWatch::check($this->co->id)['outcome']);
        $this->artisan('hub:sales-watch')->assertExitCode(0);

        $this->assertSame(1, DB::table('alert_instances')->where('domain', 'sales')->count());
        $this->assertSame(1, HubNotification::where('user_id', $reader->id)->count());
        $this->assertSame(1, AiProposal::where('kind', SalesFollowUp::KIND)->count());
        $this->assertSame(0, Task::count(), 'لا مهمّةَ بلا اعتماد');
        $a = $this->alert();
        $this->assertStringContainsString('40.0%', $a->title);
        $this->assertStringContainsString('«شامبو» (توقّف بيعُه)', $a->body);
        $this->assertStringNotContainsString('600', $a->title . $a->body);
    }

    public function test_small_change_does_not_alert_and_the_threshold_is_the_setting(): void
    {
        $this->decline('900');
        $this->assertSame('fine', SalesWatch::check($this->co->id)['outcome']);
        $this->assertNull($this->alert());
        \App\Models\Setting::updateOrCreate(['key' => 'sales.watch_drop_pct'], ['value' => '10']);
        \Illuminate\Support\Facades\Cache::forget('settings:all');
        $this->assertSame('raised', SalesWatch::check($this->co->id)['outcome']);
    }

    public function test_unknown_figures_neither_raise_nor_settle(): void
    {
        $this->decline();
        SalesWatch::check($this->co->id);
        DB::table('odoo_sync_cursors')->update(['complete_through_utc' => null, 'first_completed_at' => null]);
        $this->assertSame('unknown', SalesWatch::check($this->co->id)['outcome']);
        $this->assertSame('triggered', $this->alert()->status);
        $this->assertSame('open', AiProposal::sole()->status);
    }

    public function test_recovery_settles_the_alert_and_withdraws_the_proposal(): void
    {
        $this->decline();
        SalesWatch::check($this->co->id);
        $this->order('2026-09-10', [[12, '350']]);
        $this->assertSame('fine', SalesWatch::check($this->co->id)['outcome']);
        $this->assertSame('resolved', $this->alert()->status);
        $this->assertSame('superseded', AiProposal::sole()->status);
        $this->assertSame(0, ProposalService::accuracy(SalesFollowUp::KIND)['decisions'], 'الشفاءُ ليس رفضاً');
    }

    public function test_feature_off_does_nothing(): void
    {
        $this->decline();
        CompanyFeatures::set($this->owner, SalesWatch::FEATURE, $this->co->id, false, 'إيقاف');
        $this->assertSame('off', SalesWatch::check($this->co->id)['outcome']);
        $this->assertNull($this->alert());
    }

    public function test_approval_creates_one_task_and_a_second_click_returns_it(): void
    {
        $this->decline();
        SalesWatch::check($this->co->id);
        $u = $this->reader([$this->co->id], self::FULL);
        $mate = $this->reader([$this->co->id], self::FULL);

        $this->actingAs($u)->get(route('companysales.index', ['company' => $this->co->id, 'period' => 'days30']))->assertOk()
            ->assertSee('مهمّةٌ مقترحةٌ تنتظر قرارك')->assertSee('اعتمد وأنشئ المهمّة');
        $this->actingAs($u)->post(route('companysales.followup'), $this->form(['title' => 'اتصل بالموزّع', 'assignee_id' => $mate->id, 'due' => '2026-09-20']))->assertRedirect();
        $this->actingAs($mate)->post(route('companysales.followup'), $this->form())->assertRedirect(route('m.show', ['tasks', Task::sole()->id]));

        $t = Task::sole();
        $this->assertSame([$this->co->id, $mate->id, '2026-09-20'], [$t->company_id, $t->assignee_id, substr((string) $t->due, 0, 10)]);
        $this->assertStringContainsString('اتصل بالموزّع', $t->title);
        $this->assertStringNotContainsString('600', $t->title . $t->description);
        $this->assertStringContainsString('/company-sales?', $t->meta['origin']['link']);
        $p = AiProposal::sole();
        $this->assertSame(['applied', $t->id, $u->id], [$p->status, $p->applied_value, $p->decided_by]);
        SalesWatch::check($this->co->id);
        $this->assertSame(1, AiProposal::count(), 'المهمّةُ قائمةٌ فلا اقتراحَ ثانياً');
        $this->actingAs($u)->get(route('companysales.index', ['company' => $this->co->id, 'period' => 'days30']))->assertSee('المتابعةُ جارية');
        $this->assertDatabaseHas('audits', ['action' => ProposalService::AUDIT_APPLY]);
    }

    public function test_rejection_needs_a_reason_and_is_not_repeated_in_the_same_episode(): void
    {
        $this->decline();
        SalesWatch::check($this->co->id);
        $u = $this->reader([$this->co->id], self::FULL);
        $this->actingAs($u)->post(route('companysales.followup.reject'), ['company' => $this->co->id])->assertSessionHasErrors('reason');
        $this->actingAs($u)->post(route('companysales.followup.reject'), ['company' => $this->co->id, 'reason' => 'موسم'])->assertSessionHas('ok');
        SalesWatch::check($this->co->id);

        $this->assertSame(['rejected', 'موسم'], [AiProposal::sole()->status, AiProposal::sole()->reject_reason]);
        $this->assertSame(0, Task::count());
    }

    public function test_a_new_episode_brings_a_new_proposal(): void
    {
        $this->decline();
        SalesWatch::check($this->co->id);
        SalesFollowUp::reject($this->reader([$this->co->id], self::FULL), $this->co->id, 'موسم');
        DB::table('alert_instances')->update(['status' => 'resolved', 'resolved_at' => now()->subDays(30)]);
        $this->assertSame('raised', SalesWatch::check($this->co->id)['outcome']);
        $this->assertSame(1, AiProposal::where('status', 'open')->count());
    }

    public function test_permission_lost_between_seeing_and_deciding_stops_it(): void
    {
        $this->decline();
        SalesWatch::check($this->co->id);
        $u = $this->reader([$this->co->id], self::FULL);
        $p = AiProposal::sole();
        $this->assertTrue(ProposalService::canAct($u, $p));

        $u->role->update(['matrix' => ['fin' => ['v' => 1], 'tasks' => ['v' => 1]]]);
        $u = User::find($u->id);
        $this->actingAs($u)->post(route('companysales.followup'), $this->form())->assertSessionHas('err');
        $this->actingAs($u)->post(route('ai.proposals.apply', $p->id))->assertNotFound();
        $u->role->update(['matrix' => ['tasks' => ['v' => 1, 'a' => 1]]]);
        $this->actingAs(User::find($u->id))->post(route('companysales.followup'), $this->form())->assertForbidden();
        $this->assertSame([0, 'open'], [Task::count(), $p->fresh()->status]);
    }

    public function test_other_companies_and_narrow_accounts_see_none_of_it(): void
    {
        $this->decline();
        $other = $this->company('شركة باء');
        $stranger = $this->reader([$other->id], self::FULL);
        $masked = $this->reader([$this->co->id], self::FULL, ['field_rules' => ['fin' => ['total' => 'hide']]]);
        SalesWatch::check($this->co->id);

        foreach ([$stranger, $masked] as $u) {
            $this->assertSame(0, HubNotification::where('user_id', $u->id)->count());
            $this->assertCount(0, ProposalService::openFor($u));
            $this->assertFalse(ProposalService::canAct($u, AiProposal::sole()));
            $this->assertSame(0, AlertFindings::visible(DB::table('alert_instances'), $u)->where('domain', 'sales')->count());
        }
        $this->actingAs($stranger)->post(route('companysales.followup'), $this->form())->assertNotFound();
    }

    public function test_assignee_must_see_the_company(): void
    {
        $this->decline();
        SalesWatch::check($this->co->id);
        $u = $this->reader([$this->co->id], self::FULL);
        $stranger = $this->reader([$this->company('شركة باء')->id], self::FULL);
        $this->actingAs($u)->post(route('companysales.followup'), $this->form(['assignee_id' => $stranger->id]))->assertSessionHasErrors('assignee_id');
        $this->assertSame([0, 'open'], [Task::count(), AiProposal::sole()->status]);
    }

    public function test_generic_inbox_shows_and_applies_it_too(): void
    {
        $this->decline();
        SalesWatch::check($this->co->id);
        $u = $this->reader([$this->co->id], self::FULL);
        $this->actingAs($u)->get(route('ai.proposals'))->assertOk()->assertSee('إنشاء مهمّة: انخفاض مبيعات')->assertDontSee('proposed_value');
        $this->actingAs($u)->post(route('ai.proposals.apply', AiProposal::sole()->id))->assertSessionHas('ok');
        $this->assertSame(1, Task::count());
        $this->actingAs($u)->get(route('morning'))->assertOk();
    }

    public function test_a_person_can_open_it_without_a_proposal_but_only_on_a_decline(): void
    {
        $this->decline();
        $u = $this->reader([$this->co->id], self::FULL);
        $this->actingAs($u)->post(route('companysales.followup'), $this->form(['from' => '2026-07-21', 'to' => '2026-08-17']))->assertSessionHas('err');
        $this->actingAs($u)->post(route('companysales.followup'), $this->form())->assertRedirect(route('m.show', ['tasks', Task::sole()->id]));
    }
}
