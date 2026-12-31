<?php

namespace Tests\Feature;

use App\Models\Decision;
use App\Support\Platform\SchemaCache;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * **نشرٌ بلا ترحيل لا يُسقط النظام كلَّه.**
 *
 * خطأٌ مني في v2.216: جعلتُ `DmController::unreadCount()` — وهي تعمل في **كل
 * صفحة** لشارة الشريط الجانبي — تعتمد على عمودٍ `deleted_at` أضافته هجرةٌ في
 * الدفعة نفسها. فمن نشر الشيفرة ولم يُشغّل `php artisan migrate` يحصل على
 * `Unknown column` **في كل طلب**: النظام كلُّه لا يفتح، لا شاشةُ الرسائل وحدها.
 *
 * وهذا نقضُ «الإضافة لا الكسر» في أوضح صوره. القاعدة المستخلصة:
 * **ما يعمل في كل صفحة لا يعتمد على عمودٍ حديث بلا فحص** — والهجرةُ المتأخرة
 * تُنقص ميزةً، ولا تُطفئ نظاماً.
 *
 * (وSQLite تتساهل مع العمود الغائب حيث ترمي MySQL — فهذا الصنف من العيوب
 * لا تراه الحزمة على SQLite، ويقع على الخادم. الحارسُ هنا يفحص المصدر.)
 */
class DeployWithoutMigrateTest extends TestCase
{
    /** كل نداءٍ عالميّ يقرأ عموداً حديثاً يفحص وجوده أولاً */
    public function test_the_sidebar_badge_never_hard_depends_on_a_fresh_column(): void
    {
        $src = \Tests\Support\Source::read(\App\Http\Controllers\Web\DmController::class);
        preg_match('/function unreadCount.*?\n    \}/s', $src, $m);

        $this->assertNotEmpty($m, 'لم يُعثر على unreadCount');
        $this->assertStringContainsString('hub_has_col', $m[0],
            'شارةُ الشريط الجانبي تقرأ عموداً حديثاً بلا فحص وجوده — '
            . 'ونشرٌ بلا ترحيل يُطفئ النظام كلَّه لا شاشةً واحدة');
    }

    /** والنظام يفتح والعمودُ غائب — تنقص ميزةٌ ولا يُطفأ شيء */
    public function test_the_system_opens_while_the_column_is_missing(): void
    {
        $this->seedCore();
        Schema::table('dm_messages', fn ($t) => $t->dropColumn('deleted_at'));
        Cache::flush();

        $this->actingAs($this->owner)->get('/')->assertOk();
        $this->actingAs($this->owner)->get('/dm')->assertOk();
    }

    /** والفحصُ مخبّأ: لا استعلامَ مخطّطٍ في كل طلب لأجل عمودٍ واحد */
    public function test_the_column_check_is_cached(): void
    {
        Cache::flush();
        $n = 0;
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$n) {
            if (str_contains(mb_strtolower($q->sql), 'pragma') || str_contains($q->sql, 'information_schema')) $n++;
        });

        hub_has_col('dm_messages', 'deleted_at');
        $first = $n;                         // ثمنُ النداء الأول (يختلف بالمحرّك)
        for ($i = 0; $i < 9; $i++) hub_has_col('dm_messages', 'deleted_at');

        // المقياسُ الصحيح: التسعةُ التالية بلا ثمن — لا عددُ استعلامات الأول
        $this->assertSame($first, $n,
            'فحصُ العمود يستعلم المخطّط في كل نداء — ثمنٌ يُدفع في كل صفحة');
    }

    /** ويقول الحقيقة: موجودٌ فموجود، وغائبٌ فغائب */
    public function test_the_check_tells_the_truth(): void
    {
        $this->seedCore();

        $this->assertTrue(hub_has_col('dm_messages', 'deleted_at'));
        $this->assertFalse(hub_has_col('dm_messages', 'عمودٌ لا وجود له'));
        $this->assertFalse(hub_has_col('جدولٌ لا وجود له', 'x'));
    }

    /** آخرُ هجرةٍ في النسخة المنشورة. ما بعدها يصل مع الشيفرة الجديدة، ويتأخّر ترحيلُه أو لا يقع إن سقط قبله النسخُ الاحتياطيّ */
    private const PUBLISHED = '2026_12_29_000001_create_flow_runs_table';

    /** القاعدةُ كما هي على الخادم بين سحب الشيفرة وتشغيل الترحيل */
    private function beforeMigrating(): void
    {
        $new = array_filter(glob(database_path('migrations/*.php')) ?: [], fn (string $f) => basename($f, '.php') > self::PUBLISHED);
        if ($new === []) $this->markTestSkipped('لا هجرةَ بعد النسخة المنشورة');
        rsort($new);
        foreach ($new as $f) (require $f)->down();

        // وتراجعُ بعضها فارغٌ عمداً («لا هدمَ في الرجوع»)، فكانت جداولُه تبقى ويُظنّ أن الشاشات جُرّبت بلاها: يُزال كلُّ ما ليس في المنشورة
        $was = self::publishedSchema();
        Schema::disableForeignKeyConstraints();
        foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), false) as $table) {
            if (! isset($was[$table])) {
                Schema::drop($table);
                continue;
            }
            if (($late = array_diff(Schema::getColumnListing($table), $was[$table])) === []) continue;
            foreach (Schema::getIndexes($table) as $i) if (array_intersect($late, $i['columns'])) Schema::table($table, fn ($t) => $t->dropIndex($i['name']));
            Schema::dropColumns($table, array_values($late));
        }
        Schema::enableForeignKeyConstraints();
        SchemaCache::flush();
        Cache::flush();
    }

    /** جداولُ النسخة المنشورة وأعمدتُها كما تبنيها هجراتُها، في قاعدةٍ جانبيّةٍ بالذاكرة @return array<string, list<string>> */
    private static function publishedSchema(): array
    {
        static $was = null;
        if ($was !== null) return $was;
        $here = DB::getDefaultConnection();
        config(['database.connections.published' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        try {
            DB::setDefaultConnection('published');
            Schema::clearResolvedInstances();
            SchemaCache::flush();
            foreach (glob(database_path('migrations/*.php')) ?: [] as $f) if (basename($f, '.php') <= self::PUBLISHED) (require $f)->up();
            foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), false) as $table) $tables[$table] = Schema::getColumnListing($table);
        } finally {
            DB::setDefaultConnection($here);
            Schema::clearResolvedInstances();
            SchemaCache::flush();
            DB::purge('published');
        }

        return $was = ($tables ?? []) + ['migrations' => ['id', 'migration', 'batch']];
    }

    /** جداولُ الدفعة كلُّها لم تُنشأ بعد: تنقص الشاشاتُ ما أضافته الدفعة، ولا تسقط منها واحدة */
    public function test_every_screen_opens_before_the_new_tables_exist(): void
    {
        $this->seedCore();
        $company = \App\Models\Company::create(['name_ar' => 'شركة', 'status' => 'نشط']);
        $on = ['company_id' => $company->id];
        $decision = Decision::create(['title' => 'قرار', 'status' => 'لم يبدأ', 'date' => '2026-12-01'] + $on);
        $shown = ['decisions' => $decision->id, 'issues' => \App\Models\Issue::create(['title' => 'خطر', 'kind' => 'خطر', 'status' => 'مفتوحة'] + $on)->id,
            'contracts' => \App\Models\Contract::create(['title' => 'عقد', 'type' => 'خدمات', 'status' => 'ساري'] + $on)->id,
            'obligations' => \App\Models\ContractObligation::create(['title' => 'التزام', 'status' => 'مفتوح'] + $on)->id,
            'compliance' => \App\Models\ComplianceItem::create(['title' => 'امتثال', 'status' => 'ساري'] + $on)->id,
            'ideas' => \App\Models\Idea::create(['title' => 'فكرة', 'status' => 'جديدة'] + $on)->id];
        $this->beforeMigrating();

        $urls = array_map(fn ($id, $module) => "/m/{$module}/{$id}", $shown, array_keys($shown));
        foreach (array_keys(hub_modules()) as $module) $urls[] = "/m/{$module}";
        foreach (Route::getRoutes() as $r) {
            $at = '/' . ltrim($r->uri(), '/');
            if (in_array('GET', $r->methods(), true) && ! str_contains($at, '{') && ! preg_match('#^/(api/|_|healthz|logout)#', $at)) $urls[] = $at;
        }
        $this->assertGreaterThan(200, count($urls));

        $fell = [];
        $this->withoutMiddleware(ThrottleRequests::class)->actingAs($this->owner);
        foreach (array_unique($urls) as $url) {
            $res = $this->get($url);
            if ($res->getStatusCode() >= 500) $fell[] = "{$url} — " . mb_substr((string) $res->exception?->getMessage(), 0, 160);
        }
        $this->assertSame([], $fell, "شاشاتٌ كانت تفتح تسقط إلى أن يُشغَّل الترحيل:\n" . implode("\n", $fell));

        // والكتابةُ في سجلٍّ قائمٍ كذلك
        $this->put(route('m.update', ['decisions', $decision->id]), ['title' => 'قرارٌ عُدّل', 'status' => 'لم يبدأ', 'date' => '2026-12-01'])->assertSessionHasNoErrors();
        $this->assertSame('قرارٌ عُدّل', $decision->fresh()->title);
    }

    /** والمجدولُ يعمل كلَّ دقيقة: لا يرمي في الأثناء فيملأ مركزَ الأخطاء ويُنبّه المالكَ إلى عطلٍ ليس عطلاً */
    public function test_every_scheduled_command_runs_before_the_new_tables_exist(): void
    {
        $this->seedCore();
        Http::fake();
        $this->beforeMigrating();
        $kept = glob(storage_path('app/backups/*')) ?: [];
        $fell = [];
        // والنسخُ الاحتياطيّ أوّلُ خطوةٍ في النشر: بالشيفرة الجديدة على القاعدة القديمة
        $commands = ['hub:backup --keep=1000'];
        foreach (app(Schedule::class)->events() as $e) if (preg_match("/artisan'? (.+)$/", (string) $e->command, $m)) $commands[] = trim(str_replace("'", '', $m[1]));
        $this->assertGreaterThan(20, count($commands));
        try {
            foreach (array_unique($commands) as $c) {
                try {
                    Artisan::call($c === 'hub:backup' ? 'hub:backup --keep=1000' : $c);
                } catch (\Throwable $x) {
                    $fell[] = "{$c} — " . mb_substr($x->getMessage(), 0, 160);
                }
            }
        } finally {
            foreach (array_diff(glob(storage_path('app/backups/*')) ?: [], $kept) as $f) @unlink($f);
        }
        $this->assertSame([], $fell, "أوامرُ مجدولةٌ تسقط إلى أن يُشغَّل الترحيل:\n" . implode("\n", $fell));
    }

    /** وما تناديه الشاشاتُ من بابٍ له معرّفٌ أو قدرةٌ مُفعَّلة يجيب كذلك: «لا شيءَ بعد»، لا خطأ */
    public function test_every_reader_answers_before_the_new_tables_exist(): void
    {
        $this->seedCore();
        \App\Models\Company::create(['name_ar' => 'شركة', 'status' => 'نشط']);
        $decision = Decision::create(['title' => 'قرار', 'status' => 'لم يبدأ', 'date' => '2026-12-01']);
        $this->beforeMigrating();
        $this->actingAs($this->owner);

        $this->assertNull(\App\Support\Insights\Decisions\DecisionCase::current((string) $decision->id));
        $this->assertNull(\App\Support\Insights\Decisions\DecisionCase::page($this->owner, $decision));
        $this->assertSame(0, \App\Support\Insights\Decisions\DecisionCase::toReview($this->owner));
        $this->assertCount(0, \App\Support\Insights\Strategy\PlanPage::plans($this->owner));
        $this->assertSame([false], array_column(\App\Support\Platform\CompanyFeatures::board('strategy.plans'), 'enabled'));
        $this->assertSame(40, strlen(\App\Support\Access\AuthorityMark::of($this->owner)));
    }
}
