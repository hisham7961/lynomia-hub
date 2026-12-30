<?php

namespace Tests\Feature\Reports;

use App\Models\SavedView;
use App\Models\User;
use App\Support\Mobile\MobileOpenApi;
use App\Support\Reports\ReportRun;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** المركزُ من الهاتف: الأرقامُ أرقامُ الويب، والمحجوبُ كالمجهول */
class MobileReportsTest extends ReportsCase
{
    use InteractsWithMobileAuth;

    private const B = '/api/mobile/v1/ops/reports';

    private function as(User $u): static
    {
        return $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
    }

    public function test_the_catalogue_the_saved_and_the_figures_with_their_charts(): void
    {
        $this->world();
        $u = $this->manager();
        SavedView::create(['user_id' => $u->id, 'module' => 'report', 'name' => 'ربحُ الشهر', 'query' => http_build_query(['report' => 'profit', 'company' => $this->co->id, 'period' => 'last_month'])]);
        $h = $this->as($u);
        $h->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.reports', true);
        $keys = array_column($h->getJson(self::B)->assertOk()->json('data.reports'), 'key');
        $this->assertSame([], array_diff(self::KEYS, $keys));
        $this->assertSame('receivable', $h->getJson(self::B . '?q=' . urlencode('من لم يسدّد لنا'))->json('data.reports.0.key'));

        $saved = $h->getJson(self::B . '/saved')->assertOk()->json('data.saved.0');
        $this->assertSame(['ربحُ الشهر', true, 'profit'], [$saved['name'], $saved['open'], $saved['report']]);
        $d = $h->getJson(self::B . '/run/' . $saved['report'] . '?' . http_build_query($saved['params']))->assertOk()->json('data');
        $web = ReportRun::open($u, 'profit', $saved['params'])->answer();
        $this->assertSame($web['headline']['value'], $d['report']['headline']['value']);
        $this->assertSame(['river', 'falls', 'bridge'], array_column($d['report']['charts'], 'key'));
        $this->assertTrue($d['report']['charts'][0]['verdict']['agrees']);
        foreach (self::KEYS as $k) $h->getJson(self::B . "/run/{$k}")->assertOk()->assertJsonPath('data.report.state', 'ok');
        $h->getJson(self::B . '/run/profit?company[]=x&period[]=y')->assertOk();
    }

    public function test_what_is_withheld_reads_as_unknown(): void
    {
        $this->world();
        $h = $this->as($this->reader([$this->co->id], ['fin' => ['v' => 1]]));
        $keys = array_column($h->getJson(self::B)->assertOk()->json('data.reports'), 'key');
        $this->assertContains('sales_confirmed', $keys);
        $this->assertNotContains('profit', $keys);
        $this->assertNotContains('lapsed', $keys, 'أسماءٌ لمن لا يرى الأسماء');
        foreach (['profit', 'stock', 'nothing'] as $k) $h->getJson(self::B . "/run/{$k}")->assertNotFound();
        $h->getJson(self::B . '/run/sales_confirmed?company=' . $this->company('أخرى')->id)->assertNotFound();
    }

    public function test_every_route_is_described(): void
    {
        $paths = MobileOpenApi::spec()['paths'];
        foreach (['', '/saved', '/run/{key}'] as $p) $this->assertNotEmpty(collect($paths)->filter(fn ($v, $k) => str_ends_with($k, '/ops/reports' . $p))->all(), $p);
    }
}
