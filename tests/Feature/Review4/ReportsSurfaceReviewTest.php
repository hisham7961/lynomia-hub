<?php

namespace Tests\Feature\Review4;

use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Models\ReportExport;
use App\Models\User;
use App\Support\Ai\Ask\Tools\RunReportTool;
use App\Support\Reports\Charts\River;
use App\Support\Reports\MetricTile;
use App\Support\Reports\ReportCatalogue;
use App\Support\Reports\ReportExporter;
use App\Support\Reports\ReportRun;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Reports\ReportsCase;

/** مراجعةٌ مستقلّة: ما تقوله الشاشةُ والملفُّ واللوحةُ و«اسأل Hub» عن الرقم */
class ReportsSurfaceReviewTest extends ReportsCase
{
    private const MAY = ['period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31'];

    private function tile(User $u, string $key, array $f): string
    {
        $b = Dashboard::create(['name' => 'لوحتي', 'owner_id' => $u->id]);
        $this->assertNull(MetricTile::pin($b, ReportRun::open($u, $key, $f)));
        $w = DashboardWidget::query()->where('dashboard_id', $b->id)->sole();

        return preg_replace('/\s+/u', ' ', strip_tags(view('partials.widgets.metric', ['data' => MetricTile::read($u, (array) $w->config)])->render()));
    }

    /** «كم كان الشهرَ الذي قبله؟»: رقمُ أبريل يخرج مؤرَّخاً بمايو */
    public function test_ask_dates_the_previous_figure_with_its_own_period(): void
    {
        $this->story();
        $u = $this->manager();
        $this->actingAs($u);
        $r = (new RunReportTool())->run($u, ['report' => 'profit', 'period' => 'last_month', 'compare' => 'previous'])->toArray('hub_run_report', null);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $was = array_values(array_filter($r['measured'], fn (array $m) => str_contains($m['label'], 'المقابلة')))[0];
        $this->assertSame('500.000', $was['value'], 'ربحُ أبريل');
        $this->assertSame(['from' => '2026-04-01', 'to' => '2026-04-30'], ['from' => $was['period']['from'], 'to' => $was['period']['to']], 'ربحُ أبريل 500.000 نُسب إلى ' . $was['period']['from'] . '..' . $was['period']['to']);
    }

    /** أُرسل خمسةَ عشر سطراً ويُقال للنموذج «أوّلُ 41» */
    public function test_ask_says_how_many_rows_it_was_given(): void
    {
        $this->chart();
        for ($i = 100; $i < 140; $i++) {
            $this->account($i, "9{$i}", "حساب {$i}", 'expense');
            $this->entry('2026-05-09', [[$i, '1.001', '0'], [10, '0', '1.001']]);
        }
        $u = $this->manager();
        $this->actingAs($u);
        $r = (new RunReportTool())->run($u, ['report' => 'trial', 'period' => 'last_month'])->toArray('hub_run_report', null);
        $this->assertTrue($r['ok'], (string) $r['error']);
        [, $total] = ReportRun::open($u, 'trial', ['period' => 'last_month'])->rows(1, 1);
        $this->assertSame(15, count($r['rows']));
        $this->assertStringNotContainsString("الصفوفُ أوّلُ {$total}", (string) $r['note'], "وصله 15 صفّاً من {$total}، وقيل له إنها أوّلُ {$total}");
    }

    /** مؤشّرُ مالٍ على لوحةٍ مشتركة: «ميزان المراجعة 1,850.350 د.ك» — أيُّ رقمٍ هذا؟ والمبلغُ وحدَه يفقد اسمَه، والعددُ يحمله */
    public function test_the_tile_names_its_figure(): void
    {
        $this->story();
        $u = $this->manager();
        foreach (['trial', 'balance', 'cashflow', 'profit'] as $key) {
            $label = ReportRun::open($u, $key, self::MAY)->answer()['headline']['label'];
            $said = $this->tile($u, $key, self::MAY);
            $this->assertStringContainsString($label, $said, "المؤشّرُ يقول: «{$said}» ولا يقول ما الرقم");
        }
    }

    /** «وكان 500.000»: متى كان؟ */
    public function test_the_tile_says_against_which_period(): void
    {
        $this->story();
        $u = $this->manager();
        $said = $this->tile($u, 'profit', self::MAY + ['compare' => 'previous']);
        $this->assertStringContainsString('500.000', $said);
        $this->assertTrue(str_contains($said, '2026-04') || str_contains($said, 'الفترة السابقة'), "رقمُ المقارنة بلا فترته: «{$said}»");
    }

    /** ملفُّ المبيعات فيه عمودُ «المقابلة» و«الفرق»، ولا يقول أيَّ فترة: الشهرُ السابق أم الشهرُ نفسُه من العام الماضي؟ */
    public function test_the_file_says_against_which_period(): void
    {
        Storage::fake('local');
        $this->world();
        $u = $this->manager();
        $this->actingAs($u);
        foreach (['previous' => '2026-04', 'last_year' => '2025-05'] as $mode => $month) {
            $run = ReportRun::open($u, 'sales_confirmed', self::MAY + ['compare' => $mode]);
            $this->assertStringStartsWith($month, (string) ($run->answer()['comparison']['from'] ?? ''));
            $e = ReportExporter::start($u, $run);
            $this->assertInstanceOf(ReportExport::class, $e);
            ReportExporter::advance($e, 60);
            $text = (string) Storage::disk('local')->get(ReportExporter::path($e));
            $this->assertTrue(str_contains($text, $month) || str_contains($text, \App\Support\Metrics\DateRange::MODES[$mode]), "عمودُ «المقابلة» بلا فترته ({$mode}):\n" . mb_substr($text, 0, 400));
        }
    }

    /** شاشةُ المخزون تقول «ما طُلب من المورّدين غيرُ معلوم: …»، والتقريرُ يقول «لا تملك صلاحيةَ هذا الرقم.» فوق أرقامٍ يراها */
    public function test_the_note_on_stock_says_what_is_missing(): void
    {
        $this->supplied();
        $this->item(3, 'حامل');
        $this->stock(3, '14');
        $u = $this->manager();
        $a = ReportRun::open($u, 'stock', [])->answer();
        $this->assertSame(['ok', '1'], [$a['state'], ReportRun::open($u, 'stock', [])->rows()[1] . '']);
        $this->assertNotContains('لا تملك صلاحيةَ هذا الرقم.', $a['notes'], 'أيُّ رقم؟ والصفوفُ كلُّها ظاهرةٌ له');
    }

    /** شركةٌ لا تطبيقَ مشترياتٍ في أودو لها: مخزونُها ومبيعاتُها كاملان */
    public function test_stock_of_a_company_without_a_purchases_app_is_not_unfinished_for_ever(): void
    {
        $this->supplied();
        $this->absent(['purchases', 'purchase_lines']);
        $this->item(3, 'حامل');
        $this->stock(3, '14');
        $u = $this->reader([$this->co->id], ['purchases' => ['v' => 1]] + self::booksMatrix(true, true) + self::MATRIX);
        $a = ReportRun::open($u, 'stock', [])->answer();
        $this->assertSame('ok', $a['state'], (string) $a['reason']);
        $this->assertTrue($a['complete'], 'المخزونُ والمبيعاتُ مستوردان، ولن يصل «باقي المصدر» أبداً: ' . implode(' ', $a['notes']));
    }

    /** ربحٌ صفرٌ لا يُرسم له فرع */
    public function test_a_zero_is_not_drawn(): void
    {
        $n = fn (string $k, string $v) => ['key' => $k, 'label' => $k, 'value' => $v, 'kind' => 'out', 'open' => null];
        $r = River::draw([$n('a', '100.000')], [$n('net', '0.000'), $n('b', '100.000')]);
        preg_match('/^M[\d.]+ ([\d.]+)C(?:[\d.]+ ){5}([\d.]+)V([\d.]+)/', $r['branches'][0]['d'], $m);
        $this->assertEqualsWithDelta(0.0, (float) $m[3] - (float) $m[2], 0.05, 'فرعٌ مرسومٌ لمبلغٍ قدرُه صفر');
    }

    /** «تقارير» في خانة البحث: المركزُ كلُّه، لا «لا تقريرَ يجيب» */
    public function test_a_search_for_reports_finds_reports(): void
    {
        $this->story();
        $u = $this->manager();
        $this->assertNotSame([], ReportCatalogue::visible($u));
        foreach (['تقارير', 'تقرير الشركة', 'أريد تقرير'] as $q) {
            $this->assertNotSame([], ReportCatalogue::search($u, $q), "«{$q}»: قيل له لا تقريرَ يجيب");
        }
    }

    /** فترةٌ ثابتةٌ لا تُجدول، والصفحةُ تعد بالجدولة قبل الحفظ */
    public function test_a_fixed_period_is_not_promised_a_schedule(): void
    {
        $this->story();
        $u = $this->manager();
        $html = (string) $this->actingAs($u)->get(route('reportcenter.show', ['key' => 'profit'] + self::MAY))->assertOk()->getContent();
        $this->assertFalse(str_contains($html, 'ثم اختر متى يصل، ولمن'), 'وعدٌ بموعدٍ لهذا السؤال، وبعد الحفظ: «فترتُه ثابتةٌ فلا يُجدول»');
    }

    /** صفوفُ عشرة تقارير تحمل الصنفَ `row`، وهو في app.css صندوقٌ مرنٌ يلتفّ: فعند 1280 لا يقع رقمٌ تحت عنوان عموده */
    public function test_a_row_of_a_report_stays_a_row_of_its_table(): void
    {
        $css = (string) file_get_contents(public_path('css/app.css'));
        $this->world();
        $u = $this->manager();
        $broken = [];
        foreach (self::KEYS as $k) {
            preg_match_all('/<tr class="([^"]+)"/u', (string) $this->actingAs($u)->get(route('reportcenter.show', ['key' => $k, 'company' => $this->co->id] + self::MAY))->assertOk()->getContent(), $m);
            foreach (array_unique($m[1]) as $class) {
                if (preg_match('/(?:^|[},])\.' . preg_quote($class, '/') . '\{[^}]*display:(?:flex|grid|block)/m', $css) === 1) $broken[] = "{$k}: {$class}";
            }
        }
        $this->assertSame([], $broken, 'صفُّ جدولٍ يصير صندوقاً مرناً فتنهار أعمدتُه');
    }
}
