<?php

namespace Tests\Feature\Planning;

use App\Models\User;
use App\Support\Insights\Planning\Outlook;
use App\Support\Insights\Planning\SaidThen;
use App\Support\Metrics\Planning\Basis;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** E-032: ما قاله التوقعُ يُحفظ يومَ قيل، ويُقاس حين تمضي أيامُه، ويُقرأ بحقِّ مصدره */
class SaidThenTest extends PlanningCase
{
    use InteractsWithMobileAuth;

    private function saidRows(string $what): array
    {
        return DB::table('planning_said')->where('what', $what)->orderBy('due_on')->orderBy('id')->get()->all();
    }

    /** اليومُ الجديد، والمصدرُ وصل حتى أمسِه */
    private function on(string $day): void
    {
        $this->travelTo($day . ' 09:00');
        Cache::flush();
        $through = date('Y-m-d', strtotime($day . ' -1 day')) . ' 20:59:59';
        DB::table('odoo_sync_cursors')->update(['complete_through_utc' => $through]);
    }

    public function test_the_first_word_of_a_month_is_kept_and_later_data_does_not_change_it(): void
    {
        $this->sales(array_fill(0, 24, 1000), '400');
        $this->artisan('hub:outlook-watch')->assertSuccessful();
        $r = $this->saidRows(Basis::SALES);
        $this->assertSame([['1m', '2026-10-31', '2026-09-10', '1000.000'], ['3m', '2026-12-31', '2026-09-10', '1000.000']], array_map(fn ($x) => [$x->span, substr($x->due_on, 0, 10), substr($x->said_on, 0, 10), $x->expected], $r));
        for ($i = 0; $i < 9; $i++) $this->order('2026-08-20', [[null, '5000']], ['lines_subtotal' => '5000']);
        $this->on('2026-09-25');
        $this->artisan('hub:outlook-watch')->assertSuccessful();
        $this->assertEquals($r, $this->saidRows(Basis::SALES));
        $this->on('2026-10-02');
        $this->artisan('hub:outlook-watch')->assertSuccessful();
        $this->assertCount(4, $this->saidRows(Basis::SALES));
    }

    public function test_it_is_measured_after_its_days_and_what_cannot_be_read_is_not_a_hit(): void
    {
        $this->sales(array_fill(0, 24, 1000), '1000');
        SaidThen::work($this->co->id);
        $this->order('2026-10-07', [[null, '1250']], ['lines_subtotal' => '1250']);
        $this->on('2026-11-02');
        $this->assertSame(0, SaidThen::work($this->co->id)['checked']);      // لم تمضِ ثلاثةُ أيام
        $this->on('2026-11-04');
        DB::table('odoo_sync_cursors')->update(['complete_through_utc' => '2026-10-20 20:59:59']);
        $this->assertSame([0, 0], array_values(array_intersect_key(SaidThen::work($this->co->id), ['checked' => 1, 'unknown' => 1])));
        $this->assertSame('waiting', $this->saidRows(Basis::SALES)[0]->state);
        $this->on('2026-11-04');
        $this->assertSame(1, SaidThen::work($this->co->id)['checked']);
        $r = $this->saidRows(Basis::SALES)[0];
        $this->assertSame(['checked', '1250.000', '25.0', 0], [$r->state, $r->actual, $r->off_percent, (int) $r->was_within]);
        // توقّف المصدرُ: يُقال بعد شهرين إنه لم يُعرف
        $this->travelTo('2027-03-05 09:00');
        Cache::flush();
        $this->assertSame(2, SaidThen::work($this->co->id)['unknown']);     // قولا سبتمبر ونوفمبر عن ديسمبر
        $r = collect($this->saidRows(Basis::SALES))->firstWhere('span', '3m');
        $this->assertSame(['unknown', null, null], [$r->state, $r->actual, $r->was_within]);
    }

    /** @param list<array{0: string, 1: ?bool}> $of */
    private function told(string $what, array $of): void
    {
        foreach ($of as $i => [$off, $in]) DB::table('planning_said')->insert(['company_id' => $this->co->id, 'what' => $what, 'span' => '1m', 'said_month' => '2025-0' . ($i + 1), 'said_on' => '2025-01-01', 'due_on' => '2025-0' . ($i + 2) . '-28', 'currency' => 'KWD', 'expected' => '7654.000', 'low' => '7000.000', 'high' => '8000.000', 'state' => 'checked', 'actual' => '7777.000', 'off_percent' => $off, 'was_within' => $in]);
    }

    /** @return array<string, array<string, mixed>> */
    private function kept(User $u, string $basis = Basis::SALES): array
    {
        return array_column(Outlook::read($u, $this->co->id, ['basis' => $basis])['kept'] ?? [], null, 'what');
    }

    public function test_how_well_it_did_needs_three_and_each_is_read_by_its_own_right(): void
    {
        $this->story('5000');
        $this->told(Basis::SALES, [['10.0', true], ['-20.0', true]]);
        $u = $this->planner();
        $this->assertSame([null, null, 2], [$this->kept($u)[Basis::SALES]['within'], $this->kept($u)[Basis::SALES]['mean_off'], $this->kept($u)[Basis::SALES]['tried']]);
        DB::table('planning_said')->delete();
        $this->told(Basis::SALES, [['10.0', true], ['-20.0', true], ['30.0', false]]);
        $this->assertSame([2, '20.0', 'وقع 2 من 3 داخل المدى الذي قيل، ومتوسطُ البعد 20.0٪.'], [$this->kept($u)[Basis::SALES]['within'], $this->kept($u)[Basis::SALES]['mean_off'], $this->kept($u)[Basis::SALES]['said']]);
        $this->told('cash', [['10.0', true]]);
        $this->told(Basis::PROFIT, [['10.0', true]]);
        $this->assertSame([Basis::SALES, 'cash'], array_keys($this->kept($u)));
        $blind = $this->planner(matrix: self::fullMatrix());
        $blind->role->update(['field_rules' => ['banks' => ['balance' => 'hide']]]);
        $this->assertSame([Basis::SALES], array_keys($this->kept($blind->fresh())));
        $less = $this->planner(matrix: array_diff_key(self::fullMatrix(), ['payroll' => 1]));
        $this->assertSame([Basis::SALES], array_keys($this->kept($less)));
        $sales = $this->planner(matrix: ['fin' => ['v' => 1]]);
        $this->assertSame([Basis::SALES], array_keys($this->kept($sales)));
        $this->assertSame([], SaidThen::of($sales, $this->co->id, Basis::PROFIT, null));
        $this->actingAs($u)->get(route('companyoutlook.index', ['company' => $this->co->id]))->assertOk()->assertSee('ماذا توقعنا، وماذا كان')->assertSee('7,777');
        $far = $this->company('شركة باء');
        $this->plan($far);
        $this->assertSame([], SaidThen::of($this->planner($far), $this->co->id, Basis::SALES, null));
        $d = $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']))->getJson('/api/mobile/v1/ops/outlook?company=' . $this->co->id)->assertOk()->json('data.kept');
        $this->assertSame([2, 'checked'], [$d[0]['within'], $d[0]['rows'][0]['state']]);
        CompanyFeatures::set($this->owner, Outlook::FORECAST, $this->co->id, false, 'تجربة');
        $this->assertSame([], $this->kept($u));
        $this->assertSame(['kept' => 0, 'checked' => 0, 'unknown' => 0], SaidThen::work($this->co->id));
    }

    public function test_cash_is_kept_and_measured_against_the_books(): void
    {
        $this->story('5000');
        $this->assertGreaterThanOrEqual(4, SaidThen::work($this->co->id)['kept']);
        $r = $this->saidRows('cash');
        $this->assertSame([['4w', '2026-10-07'], ['13w', '2026-12-09']], array_map(fn ($x) => [$x->span, substr($x->due_on, 0, 10)], $r));
        $this->assertNotNull($r[0]->low);
        $this->entry('2026-10-01', [[1, '0', '90000'], [6, '90000', '0']]);
        $was = (string) DB::table('planning_said')->where('what', 'cash')->where('span', '4w')->value('expected');
        $this->on('2026-10-11');
        SaidThen::work($this->co->id);
        $r = collect($this->saidRows('cash'))->firstWhere('said_month', '2026-09');
        $this->assertSame(['checked', $was, 0], [$r->state, $r->expected, (int) $r->was_within]);
        $this->assertStringStartsWith('-', $r->actual);
    }

    public function test_before_its_migration_nothing_breaks(): void
    {
        $this->story('5000');
        Schema::drop('planning_said');
        \App\Support\Platform\SchemaCache::flush();
        $this->artisan('hub:outlook-watch')->assertSuccessful();
        $this->actingAs($this->planner())->get(route('companyoutlook.index', ['company' => $this->co->id]))->assertOk()->assertDontSee('ماذا توقعنا');
    }
}
