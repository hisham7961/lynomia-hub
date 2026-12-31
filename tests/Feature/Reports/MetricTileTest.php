<?php

namespace Tests\Feature\Reports;

use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Support\Money\Money;
use App\Support\Reports\MetricTile;
use App\Support\Reports\ReportRun;

/** مؤشرُ اللوحة يقرأ المحرّكَ بحقِّ من ينظر */
class MetricTileTest extends ReportsCase
{
    public function test_a_shared_board_shows_the_figure_only_to_who_opens_the_report(): void
    {
        $this->world();
        $u = $this->manager();
        $b = Dashboard::create(['name' => 'لوحة الإدارة', 'owner_id' => $u->id, 'shared' => true]);
        $f = ['company' => $this->co->id, 'period' => 'last_month', 'compare' => 'previous'];
        $this->actingAs($u)->post(route('reportcenter.pin', 'profit'), $f + ['board' => $b->id])->assertRedirect(route('dashboard', ['d' => $b->id]));
        $this->actingAs($u)->post(route('reportcenter.pin', 'profit'), $f + ['board' => $b->id])->assertSessionHas('err');
        $this->actingAs($u)->post(route('reportcenter.pin', 'receivable'), $f + ['board' => $b->id])->assertSessionMissing('err');
        $this->assertSame(2, DashboardWidget::where('dashboard_id', $b->id)->count());
        $this->assertStringNotContainsString('450', self::withoutOpaqueIds((string) json_encode(DashboardWidget::where('dashboard_id', $b->id)->pluck('config'))), 'حُفظ جوابٌ في اللوحة');

        $h = ReportRun::open($u, 'profit', $f)->answer()['headline'];
        $this->actingAs($u)->get(route('dashboard', ['d' => $b->id]))->assertOk()->assertSee(Money::group($h['value']))->assertSee(Money::group($h['previous']))->assertSee('قائمة الدخل');
        foreach ([$this->reader([$this->co->id], ['tasks' => ['v' => 1]]), $this->reader([$this->company('شركة أخرى')->id], self::booksMatrix(true, true))] as $x) {
            $this->actingAs($x)->get(route('dashboard', ['d' => $b->id]))->assertOk()->assertSee('مؤشرٌ لا يفتح لحسابك')->assertDontSee(Money::group($h['value']))->assertDontSee('قائمة الدخل')->assertDontSee('أعمار ما لنا');
        }
        // وسُحب حقُّ صاحبها: لا يبقى له رقم
        $u->update(['companies' => [$this->company('ثالثة')->id]]);
        $this->actingAs($u->fresh())->get(route('dashboard', ['d' => $b->id]))->assertDontSee(Money::group($h['value']));
        $this->actingAs($u->fresh())->get(route('boards.edit', $b->id))->assertOk()->assertDontSee('قائمة الدخل');
    }

    public function test_it_is_added_from_its_report_and_only_to_a_board_of_ones_own(): void
    {
        $this->world();
        [$u, $mate] = [$this->manager(), $this->manager()];
        $b = Dashboard::create(['name' => 'لوحتي', 'owner_id' => $mate->id]);
        $this->actingAs($u)->post(route('reportcenter.pin', 'profit'), ['board' => $b->id])->assertNotFound();
        $this->actingAs($mate)->post(route('boards.widget.add', $b->id), ['widget_key' => MetricTile::KEY])->assertStatus(422);
        $this->actingAs($mate)->get(route('boards.edit', $b->id))->assertOk()->assertSee('أضفه إلى لوحة');
        $this->assertSame(0, $b->widgets()->count());
    }
}
