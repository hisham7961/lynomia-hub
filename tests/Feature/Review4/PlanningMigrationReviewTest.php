<?php

namespace Tests\Feature\Review4;

use App\Models\KpiDef;
use App\Support\Platform\SchemaCache;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Planning\PlanningCase;

/**
 * مراجعةٌ مستقلّة للهجرة. اختبارا «قبل الهجرة» يسقطان على `merge4/planning` بعيبٍ قائم (وصل الكودُ إلى الخادم ولم تُشغَّل الهجرة)، وأثرُه
 * يختلف بالمحرّك: MySQL ترمي، وSQLite تقرأ العمودَ الغائبَ نصّاً فتُخرج الصفوفَ كلَّها بلا خطأ. واختبارُ الرجوع سليم.
 */
class PlanningMigrationReviewTest extends PlanningCase
{
    private const MIGRATION = 'migrations/2027_01_02_000101_add_planning_tables.php';

    /** الجداولُ تُحذف وتُبنى، وذلك يُثبّت ما في المعاملة على MySQL: فالقاعدةُ تُبنى من جديدٍ بعد هذا الملفّ */
    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    private function beforeMigration(\Closure $do): mixed
    {
        $m = require database_path(self::MIGRATION);
        $m->down();
        try {
            Cache::flush();
            SchemaCache::flush();
            $this->assertFalse(Schema::hasColumn('budgets', 'basis'));

            return $do();
        } finally {
            $m->up();
            Cache::flush();
            SchemaCache::flush();
        }
    }

    /** سقفُ إنفاقٍ عاديّ 1000 صُرف منه 900، ونسبةُ تنبيهه 50% */
    private function cap(): void
    {
        $this->actingAs($this->owner)->post(route('m.store', ['budgets']), ['name' => 'سقف التسويق', 'scope' => 'شركة', 'companyId' => $this->co->id, 'period' => 'سنوي', 'from' => '2026-01-01', 'to' => '2026-12-31', 'amount' => '1000', 'currency' => 'د.ك', 'status' => 'نشطة', 'alertPct' => '50'])->assertSessionHasNoErrors();
        DB::table('fin_documents')->insert(['id' => (string) Str::uuid(), 'kind' => 'مصروف', 'total' => 900, 'amount' => 900, 'date' => '2026-03-01', 'company_id' => $this->co->id, 'state' => 'مدفوع', 'currency' => 'د.ك', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_المؤشّراتُ_واللوحةُ_تعمل_قبل_الهجرة(): void
    {
        $this->cap();
        KpiDef::create(['name' => 'مجموع الميزانيات', 'unit' => 'د.ك', 'formula' => ['a' => ['module' => 'budgets', 'agg' => 'sum', 'col' => 'amount'], 'combine' => 'none'], 'active' => true, 'sort' => 1]);
        $r = $this->beforeMigration(function () {
            try {
                $sum = (float) hub_kpi_metric(['module' => 'budgets', 'agg' => 'sum', 'col' => 'amount']);
            } catch (\Illuminate\Database\QueryException $e) {
                $sum = 'خطأ: ' . $e->getCode();
            }

            return ['/kpis' => $this->get(route('kpis.index'))->getStatusCode(), '/' => $this->get('/')->getStatusCode(), 'المجموع' => $sum];
        });
        $this->assertSame(['/kpis' => 200, '/' => 200, 'المجموع' => 1000.0], $r);
    }

    public function test_تنبيهُ_تجاوز_الميزانية_يعمل_قبل_الهجرة(): void
    {
        $this->cap();
        $n = $this->beforeMigration(function () {
            $this->artisan('hub:automation')->assertExitCode(0);

            return DB::table('notifications_hub')->where('kind', 'like', 'budget:%')->count();
        });
        $this->assertGreaterThan(0, $n, 'صُرف 90% والتنبيهُ عند 50%، فلم يُنبَّه أحدٌ ولم يُقل إن شيئاً تعطّل');
    }

    public function test_الرجوعُ_ثم_الترحيلُ_لا_يمسّ_ميزانيّةً_قائمة(): void
    {
        $this->cap();
        $row = fn () => array_diff_key((array) DB::table('budgets')->where('name', 'سقف التسويق')->first(), ['basis' => 1, 'basis_key' => 1]);
        $was = $row();
        $this->assertSame($was, $this->beforeMigration($row));
        $this->assertSame($was, $row());
        $this->assertTrue(Schema::hasTable('budget_versions') && Schema::hasTable('budget_months') && Schema::hasTable('planning_cash_floors') && Schema::hasTable('planning_trials'));
        (require database_path(self::MIGRATION))->up();   // وتشغيلُها ثانيةً لا يسقط
        $this->assertSame($was, $row());
    }
}
