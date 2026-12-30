<?php

namespace Tests\Feature\Review;

use App\Models\AiProposal;
use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Models\Task;
use App\Support\Insights\Sales\SalesFollowUp;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Insights\Sales\SalesWatch;
use App\Support\Metrics\SalesMetrics;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** Independent review: each test states the rule the code itself documents, and fails today. */
class SalesReviewTest extends TestCase
{
    use MirrorFixture;

    private const FULL = ['fin' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1, 'e' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-09-15 08:10');
        $this->bootMirror();
        CompanyFeatures::set($this->owner, SalesWatch::FEATURE, $this->co->id, true, 'x');
        $this->product(11, 'A');
    }

    private function at(string $t): void
    {
        $this->travelTo(CarbonImmutable::parse($t, config('app.timezone')));
    }

    private function alert(): ?object
    {
        return DB::table('alert_instances')->where('dedup_key', SalesWatch::key($this->co->id))->first();
    }

    private function decline(): void
    {
        $this->order('2026-08-01', [[11, '1000']]);
        $this->order('2026-09-01', [[11, '600']]);
    }

    /** Import dead since Aug 21: 3 days are compared with 3 days and an alert is raised. */
    public function test_watch_does_not_raise_from_a_stopped_import(): void
    {
        foreach (range(0, 55) as $i) $this->order(CarbonImmutable::parse('2026-07-21')->addDays($i)->toDateString(), [[11, '10']]);
        DB::table('odoo_sales_order_lines')->whereIn('order_id', DB::table('odoo_sales_orders')->where('order_day', '2026-08-19')->pluck('id'))->update(['price_subtotal' => '0']);
        $this->synced($this->src, '2026-08-21 05:00:00');
        $r = SalesWatch::check($this->co->id);
        $this->assertSame('unknown', $r['outcome'], json_encode($r) . ' on ' . ($this->alert()->body ?? ''));
    }

    /** An open alert is settled by a two-day window because the import stopped. */
    public function test_watch_does_not_settle_from_a_stopped_import(): void
    {
        $this->decline();
        $this->assertSame('raised', SalesWatch::check($this->co->id)['outcome']);
        $this->order('2026-08-19', [[11, '5']]);
        $this->order('2026-08-17', [[11, '5']]);
        $this->synced($this->src, '2026-08-20 05:00:00');
        $r = SalesWatch::check($this->co->id);
        $this->assertSame(['unknown', 'triggered'], [$r['outcome'], $this->alert()->status], json_encode($r));
    }

    /** Orders are used, but unreadable today (missing FX): invoices must not settle the orders alert. */
    public function test_unknown_orders_figure_is_not_healed_by_invoices(): void
    {
        $this->decline();
        $this->invoice('2026-08-01', '500', [[11, '500']]);
        $this->invoice('2026-09-01', '500', [[11, '500']]);
        $this->assertSame('raised', SalesWatch::check($this->co->id)['outcome']);
        $this->order('2026-09-02', [[11, '5']], ['currency_code' => 'USD']);
        $r = SalesWatch::check($this->co->id);
        $this->assertSame('triggered', $this->alert()->status, json_encode($r));
    }

    /** صفوفٌ وصلت ولم تُحفظ: صفٌّ تالفٌ واحدٌ لا يُسكت الراصدَ إلى الأبد، فالتنبيهُ يُرفع ويقول ما ينقصه */
    public function test_an_alert_on_a_figure_known_to_be_incomplete_says_so(): void
    {
        $this->order('2026-08-01', [[11, '1000']]);
        $this->order('2026-09-01', [[11, '600']]);
        foreach (range(1, 40) as $i) DB::table('odoo_sync_rejects')->insert(['id' => (string) Str::uuid(), 'connection_id' => $this->src->connection_id, 'entity' => 'order_lines',
            'odoo_id' => 70000 + $i, 'code' => 'bad_amount', 'last_tried_at' => now()]);
        $this->assertSame('raised', SalesWatch::check($this->co->id)['outcome']);
        $this->assertStringContainsString('40 صفّاً لم تُحفظ بعد', $this->alert()->body);
    }

    /** 29th of any month: the 28 days are the 1st..28th, taken for "a month", so the previous 28 days are not the 28 days before. */
    public function test_watch_compares_four_weeks_with_the_four_weeks_before_on_the_29th(): void
    {
        $this->at('2026-09-29 08:10');
        // 10 a day; Fridays closed. Same every week: no change whatsoever.
        for ($d = CarbonImmutable::parse('2026-07-20'); $d->lte(CarbonImmutable::parse('2026-09-28')); $d = $d->addDay()) {
            $this->order($d->toDateString(), [[11, $d->isFriday() ? '100' : '1']]);
        }
        $a = SalesMetrics::compareForCompany($this->co->id, SalesWatch::question($this->co->id, 'sales.confirmed'));
        $this->assertSame(['2026-08-04', '2026-08-31'], [$a->comparable->from(), $a->comparable->to()]);
    }

    public function test_watch_false_alarm_on_the_29th(): void
    {
        $this->at('2026-09-29 08:10');
        // steady 28-day rhythm: a big order every 28 days (Aug 31 and Sep 28)... one in each true window
        $this->order('2026-08-04', [[11, '10']]);
        $this->order('2026-08-30', [[11, '1000']]);
        $this->order('2026-09-27', [[11, '10']]);
        $r = SalesWatch::check($this->co->id);
        $this->assertSame('raised', $r['outcome'], 'true 28-vs-28 is 10 vs 1010 (-99%), got ' . json_encode($r));
    }

    /** "الربع حتى أمس" in its first month is compared with the previous MONTH; "السنة" in Q1 with the previous quarter. */
    public function test_quarter_and_year_presets_keep_their_kind(): void
    {
        $this->at('2026-10-20 08:00');
        $q = SalesScreen::preset('quarter')->comparable('previous');
        $this->at('2027-02-10 08:00');
        $y = SalesScreen::preset('year')->comparable('previous');
        $this->assertSame(['2026-07-01..2026-07-19', '2026-01-01..2026-02-09'], [$q->from() . '..' . $q->to(), $y->from() . '..' . $y->to()]);
    }

    /** Task made from "same period last year" links back to a different comparison. */
    public function test_followup_link_reproduces_the_comparison(): void
    {
        $this->order('2025-09-01', [[11, '1000']]);
        $this->order('2026-08-01', [[11, '100']]);
        $this->order('2026-09-01', [[11, '600']]);
        $u = $this->reader([$this->co->id], self::FULL);
        $this->actingAs($u)->post(route('companysales.followup'), ['company' => $this->co->id, 'metric' => 'sales.confirmed', 'from' => '2026-08-18', 'to' => '2026-09-14', 'compare' => 'last_year'])->assertRedirect();
        $link = Task::sole()->meta['origin']['link'];
        parse_str((string) parse_url($link, PHP_URL_QUERY), $in);
        $f = SalesScreen::filters($in, [$this->co->id => 'x'])['f'];
        $this->assertSame('down', SalesScreen::answer($u, $f)->direction, "task says a fall, its link shows a rise: {$link}");
    }

    /** The same Odoo database registered twice (two read users) and both linked: every sale counted twice. */
    public function test_the_same_odoo_company_through_two_accounts_is_not_added_twice(): void
    {
        $c1 = OdooConnection::find($this->src->connection_id);
        $c2 = OdooConnection::create(['name' => 'second reader', 'url' => $c1->url . '/', 'db' => $c1->db, 'username' => 'r2@example.test']);
        $twin = OdooCompany::create(['connection_id' => $c2->id, 'odoo_id' => $this->src->odoo_id, 'name' => 'same', 'currency_code' => 'KWD']);
        $this->actingAs($this->owner)->post(route('integrations.odoo.map', $twin->id), ['company_id' => $this->co->id]);
        $this->synced($twin);
        foreach ([$this->src, $twin->fresh()] as $s) $this->order('2026-09-01', [[11, '10']], ['odoo_id' => 555], $s);
        $a = SalesMetrics::compareForCompany($this->co->id, $this->q('2026-09-01', '2026-09-05'));
        $this->assertSame('10.000', $a->current, 'linked twice: ' . ($twin->fresh()->company_id ?? 'refused'));
    }

    /** Switched off while an alert is open: nobody will ever settle it. */
    public function test_switching_the_watch_off_does_not_leave_its_alert_open_for_ever(): void
    {
        $this->decline();
        SalesWatch::check($this->co->id);
        CompanyFeatures::set($this->owner, SalesWatch::FEATURE, $this->co->id, false, 'x');
        $this->at('2026-12-15 08:10');
        $this->artisan('hub:sales-watch');
        $this->assertSame(['resolved', 'superseded'], [$this->alert()->status, AiProposal::sole()->status]);
    }

    /** Sales fell 40% and stayed there: four weeks later the alert says "recovered". */
    public function test_a_lasting_fall_is_not_called_a_recovery(): void
    {
        for ($d = CarbonImmutable::parse('2026-06-01'); $d->lte(CarbonImmutable::parse('2026-10-20')); $d = $d->addDay()) {
            $this->order($d->toDateString(), [[11, $d->lt('2026-08-18') ? '100' : '60']]);
        }
        $this->assertSame('raised', SalesWatch::check($this->co->id)['outcome']);
        $this->at('2026-10-13 08:10');
        SalesWatch::check($this->co->id);
        $this->assertNotSame('resolved', $this->alert()->status);
    }

    /** Evidence total and headline agree with a trimmed period, refunds, foreign currency and a group. */
    public function test_ok_evidence_equals_headline_when_trimmed(): void
    {
        $this->rate('USD', 'KWD', '0.307111', '2026-08-20');
        $this->synced($this->src, '2026-09-10 05:00:00');
        $this->invoice('2026-09-01', '100.3335', [[11, '60'], [null, '40.3335']]);
        $this->invoice('2026-09-02', '33.3333', [[11, '33.3333']], ['currency_code' => 'USD']);
        $this->invoice('2026-09-03', '10', [[11, '10']], ['move_type' => 'out_refund']);
        $this->invoice('2026-09-10', '999', [[11, '999']]);
        $a = SalesMetrics::compare($this->owner, $this->q('2026-09-01', '2026-09-30', 'product', 'sales.invoiced'));
        $e = \App\Support\Metrics\SalesEvidence::page($this->owner, 'sales.invoiced', $this->co->id, $a->period);
        $this->assertSame($a->current, str_replace(',', '', $e['total']));
        $this->assertAddsUp($a->toArray());
        foreach ($a->groups as $g) if (in_array($g['kind'], ['group', 'none'], true)) {
            $x = \App\Support\Metrics\SalesEvidence::page($this->owner, 'sales.invoiced', $this->co->id, $a->period, 'product', $g['key']);
            $this->assertSame($g['current'], str_replace(',', '', $x['total']));
        }
    }
}
