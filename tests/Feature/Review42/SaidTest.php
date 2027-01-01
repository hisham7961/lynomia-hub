<?php

namespace Tests\Feature\Review42;

use App\Support\Insights\Planning\SaidThen;
use App\Support\Metrics\Planning\Basis;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Planning\PlanningCase;

/** مراجعةُ الدفعة 42: ما قيل وما كان */
class SaidTest extends PlanningCase
{
    private function on(string $day): void
    {
        $this->travelTo($day . ' 09:00');
        Cache::flush();
        DB::table('odoo_sync_cursors')->update(['complete_through_utc' => date('Y-m-d', strtotime($day . ' -1 day')) . ' 20:59:59']);
    }

    private function said(string $what = Basis::SALES): array
    {
        return DB::table('planning_said')->where('what', $what)->orderBy('id')->get()->map(fn ($r) => [$r->span, substr($r->said_on, 0, 10), substr($r->due_on, 0, 10)])->all();
    }

    /** العملُ يوميّ، فأوّلُ قولٍ في الشهر يقع في يومه الأوّل: «الشهر التالي» لأكتوبر هو نوفمبر، و«بعد ثلاثة أشهر» يناير */
    public function test_on_the_first_of_a_month_the_next_month_is_the_next_one(): void
    {
        $this->sales(array_fill(0, 24, 1000), '1000');
        $this->on('2026-10-01');
        SaidThen::work($this->co->id);
        $this->assertSame([['1m', '2026-10-01', '2026-11-30'], ['3m', '2026-10-01', '2027-01-31']], $this->said());
    }

    /** أمرٌ وصل في اليوم العاشر عن الشهر الماضي: «ما كان» في هذه الصفحة غيرُ ما في صفحة المبيعات */
    public function test_a_month_restated_after_its_measuring_is_not_kept_wrong(): void
    {
        $this->sales(array_fill(0, 24, 1000), '1000');
        SaidThen::work($this->co->id);
        $this->order('2026-10-07', [[null, '1000']], ['lines_subtotal' => '1000']);
        $this->on('2026-11-04');
        SaidThen::work($this->co->id);
        $at = fn () => DB::table('planning_said')->where('what', Basis::SALES)->where('span', '1m')->orderBy('id')->value('actual');
        $this->assertSame('1000.000', $at());
        $this->order('2026-10-20', [[null, '4000']], ['lines_subtotal' => '4000']);
        $this->on('2026-11-10');
        SaidThen::work($this->co->id);
        $this->assertSame('5000.000', $at());
    }

    public function test_a_month_with_nothing_is_zero_and_an_unread_one_is_not(): void
    {
        $this->sales(array_fill(0, 24, 1000), '1000');
        SaidThen::work($this->co->id);
        $this->on('2026-11-04');
        DB::table('odoo_sync_cursors')->update(['complete_through_utc' => '2026-10-30 20:59:59']);
        SaidThen::work($this->co->id);
        $r = DB::table('planning_said')->where('what', Basis::SALES)->where('span', '1m')->orderBy('id')->first();
        $this->assertSame(['waiting', null], [$r->state, $r->actual]);
        $this->on('2026-11-05');
        SaidThen::work($this->co->id);
        $r = DB::table('planning_said')->where('what', Basis::SALES)->where('span', '1m')->orderBy('id')->first();
        $this->assertSame(['checked', '0.000', '-100.0'], [$r->state, $r->actual, $r->off_percent]);
    }
}
