<?php

namespace Tests\Feature\Metrics;

use App\Support\Finance\Currency;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\SalesQuestion;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** الأرقامُ محسوبةٌ باليد من المرآة المصنوعة، وما له نظيرٌ في اختبارات premier-dash bcbd06372 مذكورٌ عنده */
class SalesMetricsTest extends TestCase
{
    use MirrorFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-31 23:59:30');
        $this->bootMirror();
    }

    protected function tearDown(): void
    {
        Currency::flush();
        parent::tearDown();
    }

    private function ask(SalesQuestion $q): array
    {
        return SalesMetrics::compare($this->owner, $q)->toArray();
    }

    /** premier: tests/Feature/Intelligence/ComparisonRankingTest — مايو ١/٩٠/٥٠، ويونيو ١٠٠/٨٠/٦٠ */
    public function test_ranking_pairs_every_group_before_it_cuts(): void
    {
        foreach ([1 => 'أصيل', 2 => 'بدر', 3 => 'كرمل'] as $id => $n) $this->product($id, $n);
        foreach ([['2026-05-10', 1, '1'], ['2026-05-12', 2, '90'], ['2026-05-15', 3, '50'], ['2026-06-10', 1, '100'], ['2026-06-12', 2, '80'], ['2026-06-15', 3, '60']] as [$d, $p, $v]) $this->order($d, [[$p, $v]]);

        $a = $this->ask($this->q('2026-06-01', '2026-06-30', 'product'));
        // ٢٤٠ مقابل ١٤١: +٩٩ = ٧٠٫٢١٪. والحصص: ٩٩/٩٩، و−١٠/٩٩، و+١٠/٩٩
        $this->assertSame(['ok', '240.000', '141.000', '99.000', '70.21', 'up', 'KWD', 3], [$a['state'], $a['current'], $a['previous'], $a['delta'], $a['pct'], $a['direction'], $a['currency'], $a['decimals']]);
        $this->assertSame(['100.000', '1.000', '99.000', '100.0', 'both'], self::rows($a)['أصيل']);
        $this->assertSame(['80.000', '90.000', '-10.000', '-10.1', 'both'], self::rows($a)['بدر']);
        $this->assertSame(['60.000', '50.000', '10.000', '10.1', 'both'], self::rows($a)['كرمل']);
        $this->assertAddsUp($a);

        $cut = $this->ask($this->q('2026-06-01', '2026-06-30', 'product', limit: 1));
        $this->assertSame(['أصيل', 'غير ذلك (2)'], array_keys(self::rows($cut)));
        $this->assertSame(['140.000', '140.000', '0.000', '0.0', 'both'], self::rows($cut)['غير ذلك (2)']);
        $this->assertAddsUp($cut);
    }

    public function test_a_vanished_and_a_new_product_both_stay_visible(): void
    {
        $this->product(1, 'مختفٍ');
        $this->product(2, 'جديد');
        $this->order('2026-05-03', [[1, '40']]);
        $this->order('2026-06-03', [[2, '10'], [null, '5'], [99, '1']]);
        $a = $this->ask($this->q('2026-06-01', '2026-06-30', 'product'));
        $this->assertSame([
            'مختفٍ' => ['0.000', '40.000', '-40.000', '166.7', 'previous'],
            'جديد' => ['10.000', '0.000', '10.000', '-41.7', 'current'],
            'منتج رقم 99 (لم يُستورد اسمُه)' => ['1.000', '0.000', '1.000', '-4.2', 'current'],
            'بلا منتج' => ['5.000', '0.000', '5.000', '-20.8', 'current'],
        ], self::rows($a));
        $this->assertSame('-60.00', $a['pct']);
        $this->assertAddsUp($a);
    }

    public function test_only_confirmed_real_lines_of_present_rows_count(): void
    {
        $this->order('2026-06-05', [[1, '10'], [1, '99', ['removed_at' => now()]], [null, '0', ['display_type' => 'line_section']]]);
        $this->order('2026-06-05', [[1, '3']], ['state' => 'done']);
        foreach (['draft', 'sent', 'cancel'] as $s) $this->order('2026-06-05', [[1, '1000']], ['state' => $s]);
        $this->order('2026-06-05', [[1, '1000']], ['removed_at' => now()]);
        $this->order('2026-07-01', [[1, '1000']]);
        $a = $this->ask($this->q('2026-06-01', '2026-06-30', 'product'));
        $this->assertSame(['13.000', '0.000', '13.000', null, 'new_activity'], [$a['current'], $a['previous'], $a['delta'], $a['pct'], $a['pct_reason']['code']]);
        $this->assertCount(1, $a['groups'], 'القسمُ والملاحظةُ ليسا بنداً');
    }

    /** صافي المفوتر: فاتورة ١٠٠، ومرتجع ٣٠، وإيصالٌ خارجَه. وبنودٌ لا تطابق رأسَها يُعلَن فرقُها */
    public function test_invoiced_is_invoices_less_refunds_and_reconciles_with_its_lines(): void
    {
        $this->product(1, 'أ');
        $this->invoice('2026-06-02', '100', [[1, '80'], [null, '20']]);
        $this->invoice('2026-06-09', '30', [[1, '30']], ['move_type' => 'out_refund']);
        $this->invoice('2026-06-09', '7.5', [[1, '7']]);
        $this->invoice('2026-06-10', '500', [[1, '500']], ['move_type' => 'out_receipt']);
        $this->invoice('2026-06-10', '500', [[1, '500']], ['state' => 'draft']);
        $this->invoice('2026-06-10', '500', [[1, '500']], ['move_type' => 'in_invoice']);
        $this->invoice('2026-05-10', '60', [[1, '60'], [null, '9', ['display_type' => 'tax']]]);
        $a = $this->ask($this->q('2026-06-01', '2026-06-30', 'product', MetricRegistry::INVOICED));
        $this->assertSame(['77.500', '60.000', '17.500', '29.17'], [$a['current'], $a['previous'], $a['delta'], $a['pct']]);
        $this->assertSame([
            'أ' => ['57.000', '60.000', '-3.000', '-17.1', 'both'],
            'بلا منتج' => ['20.000', '0.000', '20.000', '114.3', 'current'],
            'فرقٌ بين المستندات وبنودها' => ['0.500', '0.000', '0.500', '2.9', 'both'],
        ], self::rows($a));
        $this->assertAddsUp($a);
        $c = $this->ask($this->q('2026-06-01', '2026-06-30', 'channel', MetricRegistry::INVOICED));
        $this->assertSame(['ok', '77.500', [], 'dimension_not_available'], [$c['state'], $c['current'], $c['groups'], $c['groups_reason']['code']]);
    }

    public function test_channel_is_the_website_then_the_team_then_none(): void
    {
        $this->order('2026-06-02', [[1, '10']], ['website_odoo_id' => 4, 'website_name' => 'المتجر', 'team_odoo_id' => 4, 'team_name' => 'الموقع']);
        $this->order('2026-06-03', [[1, '20']], ['team_odoo_id' => 4, 'team_name' => 'المعرض']);
        $this->order('2026-06-04', [[1, '5']]);
        $this->order('2026-05-04', [[1, '7']], ['team_odoo_id' => 4, 'team_name' => 'المعرض قديماً']);
        $a = $this->ask($this->q('2026-06-01', '2026-06-30', 'channel'));
        $this->assertSame(['المعرض' => ['20.000', '7.000', '13.000', '46.4', 'both'], 'المتجر' => ['10.000', '0.000', '10.000', '35.7', 'current'], 'بلا قناة' => ['5.000', '0.000', '5.000', '17.9', 'current']], self::rows($a));
        $this->assertAddsUp($a);
    }

    public function test_zero_and_negative_bases_have_no_percentage(): void
    {
        $a = $this->ask($this->q('2026-06-01', '2026-06-30', 'product'));
        $this->assertSame(['ok', '0.000', '0.000', '0.000', null, 'no_activity', 'flat', []], [$a['state'], $a['current'], $a['previous'], $a['delta'], $a['pct'], $a['pct_reason']['code'], $a['direction'], $a['groups']]);
        // premier: ChangeSemanticsTest::a_negative_baseline — من −١٠٠ إلى ٥٠
        $this->invoice('2026-05-10', '100', [[1, '100']], ['move_type' => 'out_refund']);
        $this->invoice('2026-06-10', '50', [[1, '50']]);
        $a = $this->ask($this->q('2026-06-01', '2026-06-30', null, MetricRegistry::INVOICED));
        $this->assertSame(['50.000', '-100.000', '150.000', null, 'negative_base', 'up'], [$a['current'], $a['previous'], $a['delta'], $a['pct'], $a['pct_reason']['code'], $a['direction']]);
    }

    /** عملتان: ١٠٠ دولار بسعر يومه ٠٫٣٠٧ ثم ٠٫٣١٠، و١٠ دنانير */
    public function test_foreign_documents_convert_at_their_own_day_or_the_figure_is_unavailable(): void
    {
        $this->order('2026-06-05', [[1, '10']]);
        $this->order('2026-06-05', [[1, '100']], ['currency_code' => 'USD']);
        $this->order('2026-06-20', [[1, '100']], ['currency_code' => 'USD']);
        $a = $this->ask($this->q('2026-06-01', '2026-06-30', 'product'));
        $this->assertSame(['missing_exchange_rate', null, [], 'missing_exchange_rate'], [$a['state'], $a['current'], $a['groups'], $a['groups_reason']['code']]);
        $this->assertStringContainsString('USD', $a['reason']);

        $this->rate('دولار', 'د.ك', '0.3070000000', '2026-06-01');
        $this->rate('USD', 'KWD', '0.3100000000', '2026-06-10');
        $a = $this->ask($this->q('2026-06-01', '2026-06-30', 'product'));
        $this->assertSame(['ok', '71.700', 'KWD'], [$a['state'], $a['current'], $a['currency']]);
        $this->assertStringContainsString('10 أيام', implode(' ', $a['notes']));
        $this->assertAddsUp($a);

        // سعرٌ أقدمُ من ٣١ يوماً ليس سعراً
        DB::table('currency_rates')->update(['as_of' => '2026-04-01', 'deleted_at' => null]);
        DB::table('currency_rates')->where('from_cur', 'USD')->delete();
        Currency::flush();
        $this->assertSame('missing_exchange_rate', $this->ask($this->q('2026-06-01', '2026-06-30'))['state']);
        // المجهولُ في فترة المقارنة وحدها: الحاليُّ معلومٌ ولا مقارنة
        $july = $this->ask($this->q('2026-07-01', '2026-07-31', 'product'));
        $this->assertSame(['missing_exchange_rate', '0.000', null, null, null], [$july['state'], $july['current'], $july['previous'], $july['delta'], $july['pct']]);
    }

    public function test_sources_of_two_currencies_report_in_the_hub_base(): void
    {
        $sar = $this->source($this->co, 'SAR', 2, $this->src->connection_id);
        $this->order('2026-06-05', [[1, '10']]);
        $this->order('2026-06-05', [[1, '80']], ['currency_code' => 'SAR'], $sar);
        $this->rate('KWD', 'SAR', '8', '2026-06-01');
        $a = $this->ask($this->q('2026-06-01', '2026-06-30'));
        $this->assertSame(['20.000', 'KWD'], [$a['current'], $a['currency']]);
        $sar->update(['currency_code' => null]);
        $this->assertSame('currency_unknown', $this->ask($this->q('2026-06-01', '2026-06-30'))['state']);
    }

    /** حسابان لهما المعرّفاتُ نفسُها: لا يختلط رقمٌ ولا اسم */
    public function test_two_connections_with_the_same_ids_never_mix(): void
    {
        $b = $this->company('شركة باء');
        $sb = $this->source($b, 'KWD', 1);
        $this->synced($sb);
        $this->product(1, 'منتجُ ألف');
        $this->product(1, 'منتجُ باء', $sb);
        $this->order('2026-06-05', [[1, '10']]);
        $this->order('2026-06-05', [[1, '700']], ['odoo_id' => 9000], $sb);
        $this->assertSame(['منتجُ ألف' => ['10.000', '0.000', '10.000', '100.0', 'current']], self::rows($this->ask($this->q('2026-06-01', '2026-06-30', 'product'))));
        $this->assertSame(['منتجُ باء' => ['700.000', '0.000', '700.000', '100.0', 'current']], self::rows($this->ask($this->q('2026-06-01', '2026-06-30', 'product', c: $b))));

        $u = $this->reader([$this->co->id]);
        $this->assertSame('10.000', SalesMetrics::compare($u, $this->q('2026-06-01', '2026-06-30'))->current);
        $no = SalesMetrics::compare($u, $this->q('2026-06-01', '2026-06-30', c: $b));
        $this->assertSame(['no_source', null], [$no->state, $no->current]);
    }

    public function test_masked_amount_narrow_or_absent_reader_gets_no_figure(): void
    {
        $this->order('2026-06-05', [[1, '918273']]);
        $q = $this->q('2026-06-01', '2026-06-30', 'product');
        foreach ([null, $this->reader([], ['tasks' => ['v' => 1]]), $this->reader([], role: ['field_rules' => ['fin' => ['total' => 'hide']]]), $this->reader([], role: ['scope' => 'proj'])] as $u) {
            $a = SalesMetrics::compare($u, $q);
            $this->assertSame('not_permitted', $a->state);
            $this->assertStringNotContainsString('918', (string) json_encode([$a->current, $a->groups, $a->reason]));
        }
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $this->co->id, false, 'إيقاف');
        $this->assertSame('no_source', SalesMetrics::compare($this->owner, $q)->state);
        $this->assertSame('no_source', SalesMetrics::compareForCompany($this->co->id, $q)->state);
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $this->co->id, true, 'عودة');
        $this->assertSame('918273.000', SalesMetrics::compareForCompany($this->co->id, $q)->current);
    }

    public function test_unknown_is_never_zero(): void
    {
        $q = $this->q('2026-06-01', '2026-06-30');
        DB::table('odoo_sync_cursors')->where('entity', 'order_lines')->update(['first_completed_at' => null]);
        $this->assertSame(['never_synced', null], [$this->ask($q)['state'], $this->ask($q)['current']]);
        DB::table('odoo_sync_cursors')->delete();
        $this->assertSame('never_synced', $this->ask($q)['state']);

        $this->order('2026-06-10', [[1, '4']]);
        $this->synced($this->src, firstDay: null);   // أوّلُ مستندٍ إذن ١٠ يونيو
        $this->assertSame('before_coverage', $this->ask($q)['state']);
        $a = $this->ask($this->q('2026-06-10', '2026-06-25'));
        $this->assertSame(['before_coverage', '4.000', null], [$a['state'], $a['current'], $a['previous']], 'الفترةُ معلومةٌ وما قبلها مجهول');
        $this->synced($this->src, firstDay: '2026-05-01');
        $this->assertSame(['ok', '4.000', '0.000'], [$this->ask($q)['state'], $this->ask($q)['current'], $this->ask($q)['previous']]);
    }

    /** نافذةُ الدورة الجارية ليست بدايةَ التغطية: الرقمُ لا يختفي أثناء الاستيراد */
    public function test_a_running_sync_window_does_not_hide_the_figure(): void
    {
        $this->order('2026-06-10', [[1, '4']]);
        DB::table('odoo_sync_cursors')->update(['window_from_utc' => '2026-12-31 20:49:59', 'cursor_write_utc' => '2026-12-31 20:59:59', 'cursor_odoo_id' => 5]);
        $this->assertSame(['ok', '4.000'], [$this->ask($this->q('2026-06-01', '2026-06-30'))['state'], $this->ask($this->q('2026-06-01', '2026-06-30'))['current']]);
    }

    public function test_held_rows_are_declared(): void
    {
        $real = app(\App\Support\Metrics\SourceFreshness::class);
        $this->app->bind(\App\Support\Metrics\SourceFreshness::class, fn () => new class($real) implements \App\Support\Metrics\SourceFreshness
        {
            public function __construct(private \App\Support\Metrics\SourceFreshness $real) {}

            public function for(\Illuminate\Support\Collection $sources, string $entityGroup): array
            {
                return ['held' => 3] + $this->real->for($sources, $entityGroup);
            }
        });
        $a = $this->ask($this->q('2026-06-01', '2026-06-30'));
        $this->assertSame('ok', $a['state']);
        $this->assertStringContainsString('(3)', $a['notes'][0]);
    }

    /** توقّف الاستيرادُ يوم ١١: تُقارن عشرةُ أيّامٍ بعشرة، لا ثلاثون بثلاثين */
    public function test_a_late_import_trims_both_periods_instead_of_showing_a_fall(): void
    {
        $this->synced($this->src, '2026-06-11 09:00:00');
        foreach (['2026-06-10', '2026-06-11', '2026-05-10', '2026-05-11', '2026-05-28'] as $d) $this->order($d, [[1, '10']]);
        $a = $this->ask($this->q('2026-06-01', '2026-06-30'));
        $this->assertSame(['10.000', '10.000', '2026-06-10', '2026-05-10', 10], [$a['current'], $a['previous'], $a['period']['to'], $a['comparison']['to'], $a['comparison']['days']]);
        $this->assertStringContainsString('2026-06-10', $a['notes'][0]);
        $this->assertSame('2026-06-11T12:00:00+03:00', $a['complete_through']);
        $this->assertSame('source_behind', $this->ask($this->q('2026-06-12', '2026-06-15'))['state']);
        $today = $this->ask($this->q('2026-06-01', '2026-06-11'));
        $this->assertSame([true, '20.000', '20.000'], [$today['partial_day'], $today['current'], $today['previous']]);
        $this->assertNotEmpty($today['notes']);
    }

    /** premier: tests/Unit/Analytics/DateRangeTest، ومعه ٢٩ فبراير (العيب P4) */
    public function test_comparable_periods(): void
    {
        $prev = fn ($a, $b, $m = 'previous') => implode('..', array_slice(DateRange::of($a, $b)->comparable($m)->toArray(), 0, 2));
        $this->assertSame('2027-02-01..2027-02-28', $prev('2027-03-01', '2027-03-31'));
        $this->assertSame('2027-02-01..2027-02-09', $prev('2027-03-01', '2027-03-09'));
        $this->assertSame('2027-01-01..2027-12-31', $prev('2028-01-01', '2028-12-31'));
        $this->assertSame('2026-07-01..2026-08-15', $prev('2026-10-01', '2026-11-15'));
        $this->assertSame('2026-05-01..2026-05-10', $prev('2026-06-01', '2026-06-10'));
        $this->assertSame('2026-05-26..2026-06-04', $prev('2026-06-05', '2026-06-14'));
        $this->assertSame('2027-02-28..2027-02-28', $prev('2028-02-29', '2028-02-29', 'last_year'));
        $this->assertSame('2027-02-01..2027-02-28', $prev('2028-02-01', '2028-02-29', 'last_year'));
        $this->assertSame('2026-07-01..2026-07-05', implode('..', array_slice(DateRange::of('2026-10-01', '2026-12-31')->until('2026-10-05')->comparable('previous')->toArray(), 0, 2)), 'الربعُ المقصوصُ يبقى ربعاً');
        // الشهرُ والربعُ والسنةُ الكاملةُ بسابقتها كاملةً ولو كانت أطول؛ والمقصوصُ بأيّامه
        $this->assertSame('2026-03-01..2026-03-31', $prev('2026-04-01', '2026-04-30'));
        $this->assertSame('2026-03-01..2026-03-29', $prev('2026-04-01', '2026-04-29'));
        $this->assertSame('2026-07-01..2026-09-30', $prev('2026-10-01', '2026-12-31'));
        $this->assertSame('2025-10-01..2025-12-31', $prev('2026-01-01', '2026-03-31'));
        $this->assertSame('2028-01-01..2028-12-31', $prev('2029-01-01', '2029-12-31'));
        $this->assertSame('2028-02-01..2028-02-29', $prev('2029-02-01', '2029-02-28', 'last_year'));
        $this->assertSame('2027-03-01..2028-02-29', $prev('2028-03-01', '2029-02-28', 'last_year'), 'سنةٌ ماليّةٌ آخرُها فبراير');
        $weeks = DateRange::of('2029-02-01', '2029-02-28', 'days');
        $this->assertSame(['2029-01-04', '2029-01-31', '2028-02-28'], [$weeks->comparable('previous')->from(), $weeks->comparable('previous')->to(), $weeks->comparable('last_year')->to()], 'أربعةُ أسابيعَ لا شهر');
        foreach (range(1, 12) as $m) {
            $r = DateRange::of(sprintf('2028-%02d-01', $m), \Carbon\CarbonImmutable::create(2028, $m, 1)->endOfMonth()->toDateString());
            $this->assertTrue($r->comparable('previous')->end->lessThan($r->start), "شهرُ {$m} يُقارن بجزءٍ من نفسه");
        }
    }

    /** مبيعاتُ آخرِ يومٍ من شهرٍ أطولَ تدخل المقارنة: ١٠٠ مقابل ١٠٠، لا ١٠٠ مقابل ٤٠ */
    public function test_a_whole_month_of_sales_is_compared_with_the_whole_month_before_it(): void
    {
        $this->order('2026-03-10', [[11, '40']]);
        $this->order('2026-03-31', [[11, '60']]);
        $this->order('2026-04-10', [[11, '100']]);
        $a = $this->ask($this->q('2026-04-01', '2026-04-30'));
        $this->assertSame(['100.000', '100.000', '0.000', '2026-03-31'], [$a['current'], $a['previous'], $a['delta'], $a['comparison']['to']]);
        $this->assertStringContainsString('٣١ يوماً', strtr(implode(' ', $a['notes']), array_combine(range(0, 9), mb_str_split('٠١٢٣٤٥٦٧٨٩'))));
    }

    public function test_a_malformed_question_is_refused(): void
    {
        foreach ([['sales.none', '2026-01-01', '2026-01-02'], ['sales.confirmed', '2026-02-30', '2026-03-01'], ['sales.confirmed', '2026-01-02', '2026-01-01'],
            ['sales.confirmed', '2026-01-01', '2026-01-02', 'x'], ['sales.confirmed', '2026-01-01', '2026-01-02', 'previous', 'country'], ['sales.confirmed', '2026-01-01', '2026-01-02', 'previous', null, 0]] as $x) {
            try {
                new SalesQuestion($x[0], 'c', ...array_slice($x, 1));
                $this->fail(json_encode($x));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_answer_shape_never_changes(): void
    {
        $this->order('2026-06-05', [[1, '10']]);
        $keys = array_keys($this->ask($this->q('2026-06-01', '2026-06-30', 'product')));
        $this->assertSame($keys, array_keys(SalesMetrics::compare(null, $this->q('2026-06-01', '2026-06-30'))->toArray()));
        $this->assertSame(['state', 'reason', 'metric', 'label', 'definition', 'company_id', 'currency', 'decimals', 'period', 'comparison', 'current', 'previous', 'delta', 'pct', 'pct_reason',
            'direction', 'by', 'groups', 'groups_reason', 'complete_through', 'partial_day', 'notes', 'source_link'], $keys);
    }

    public function test_queries_do_not_grow_with_rows(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->ask($this->q('2026-06-01', '2026-06-30', 'product'));
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->order('2026-06-05', [[1, '10']]);
        $this->ask($this->q('2026-06-01', '2026-06-30', 'product'));
        $few = $count();
        for ($i = 0; $i < 60; $i++) $this->order('2026-06-' . sprintf('%02d', 1 + $i % 28), [[$i, '1.001'], [$i + 100, '2']]);
        $this->assertSame($few, $count());
        $this->assertLessThanOrEqual(14, $few);
    }
}
