<?php

namespace Tests\Feature\Review4;

use App\Models\Mirror\OdooCompany;
use App\Models\ReportExport;
use App\Models\User;
use App\Support\Platform\CompanyFeatures;
use App\Support\Reports\ReportExporter;
use App\Support\Reports\ReportRun;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Reports\ReportsCase;

/** مراجعةٌ مستقلّة: الملفُّ عبر صفحاته وعبر الزمن */
class ReportsFileReviewTest extends ReportsCase
{
    private const N = ReportExporter::PAGE + 40;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** ميزانُ مايو بـ540 حساباً، كلٌّ مدينٌ 1.001، يقابلها البنك. صفحتان */
    private function long(User $u): ReportExport
    {
        $this->chart();
        for ($i = 100; $i < 100 + self::N; $i++) $this->account($i, "9{$i}", "حساب {$i}", 'expense');
        $this->entry('2026-05-09', [...array_map(fn ($i) => [$i, '1.001', '0'], range(100, 99 + self::N)), [10, '0', (string) BigDecimal::of('1.001')->multipliedBy(self::N)]]);
        $this->actingAs($u);
        $e = ReportExporter::start($u, ReportRun::open($u, 'trial', ['period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31']));
        $this->assertInstanceOf(ReportExport::class, $e);

        return $e;
    }

    /** @return list<list<?string>> */
    private function csv(ReportExport $e): array
    {
        $text = (string) Storage::disk('local')->get(ReportExporter::path($e));

        return array_map(fn (string $l) => str_getcsv($l, ',', '"', ''), explode("\n", trim($text)));
    }

    /** كتب الخادمُ الأوّلُ صفحةً على قرصه، وأكملها الثاني على قرصه: ملفٌّ بلا رأسٍ وبلا أوّل 500 سطر لا يُقال عنه «جاهز» */
    public function test_a_file_without_its_first_page_is_not_ready(): void
    {
        $e = $this->long($this->manager());
        ReportExporter::advance($e, 0);
        $this->assertSame([ReportExport::PREPARING, 1], [$e->fresh()->status, $e->fresh()->page]);
        Storage::disk('local')->delete(ReportExporter::path($e));   // قرصُ الخادم الآخر، أو تنظيفٌ بينهما
        ReportExporter::advance($e->fresh(), 60);

        $e->refresh();
        if ($e->status !== ReportExport::READY) {
            $this->assertNotNull($e->reason);

            return;
        }
        $names = array_filter($this->csv($e), fn (array $l) => str_starts_with((string) $l[0], 'حساب '));
        $this->assertCount(self::N, $names, "الحالُ «جاهز» وعددُ سطوره المسجَّل {$e->rows}، وفي الملفّ " . count($names) . ' حساباً من ' . self::N);
    }

    /** استيرادٌ يكتب دفعاتِه والملفُّ في منتصفه، و`complete_through` لا يتحرّك إلا في آخره */
    public function test_rows_that_moved_between_two_pages_do_not_end_in_a_ready_file(): void
    {
        $e = $this->long($this->manager());
        ReportExporter::advance($e, 0);
        // دفعةٌ من الاستيراد: حسابٌ رمزُه في أوّل الميزان وقيدُه في مايو
        $this->account(700, '0001', 'حساب جديد', 'expense');
        $this->entry('2026-05-10', [[700, '50', '0'], [10, '0', '50']]);
        ReportExporter::advance($e->fresh(), 60);

        $e->refresh();
        if ($e->status === ReportExport::STOPPED) {
            $this->assertNotNull($e->reason);

            return;
        }
        $lines = $this->csv($e);
        $names = array_values(array_filter(array_column($lines, 0), fn (?string $n) => str_starts_with((string) $n, 'حساب ')));
        $this->assertSame([], array_values(array_diff_assoc($names, array_unique($names))), 'سطرٌ تكرّر بين الصفحتين في ملفٍّ «جاهز»');
    }

    /** صفحةٌ أبطأ من 120 ثانية: يستلمها عاملٌ ثانٍ فيعيد الملفَّ ويُتمّه، ثم يكتب الأوّلُ صفحتَه في ملفٍّ تمّ */
    public function test_a_writer_that_lost_its_turn_does_not_write_into_a_finished_file(): void
    {
        $e = $this->long($this->manager());
        ReportExporter::advance($e, 0);
        $slow = $e->fresh();
        $once = false;
        DB::listen(function (QueryExecuted $q) use (&$once, $e) {
            // القراءةُ الأولى للسطور في الصفحة الثانية طالت أكثرَ من الحجز
            if ($once || ! str_contains($q->sql, 'odoo_ledger_lines')) return;
            $once = true;
            $this->travel(ReportExporter::PAGE)->seconds();
            ReportExporter::advance($e->fresh(), 60);
        });
        ReportExporter::advance($slow, 60);
        $this->assertTrue($once);

        $e->refresh();
        $names = array_filter(array_column($this->csv($e), 0), fn (?string $n) => str_starts_with((string) $n, 'حساب '));
        $this->assertSame([ReportExport::READY, self::N], [$e->status, count($names)], 'كتب العاملُ الأوّلُ صفحتَه بعد أن أتمّ الثاني الملفّ');
    }

    /** شركتان رُبطتا بالعكس فصحّح المالكُ الربط: ملفٌّ من دفاتر الأخرى لا يُسلَّم. والبصمةُ لا ترى الربط */
    public function test_a_file_from_books_that_are_no_longer_his_companys_is_not_delivered(): void
    {
        $other = $this->company('شركة باء');
        $second = $this->source($other, 'KWD', 2);
        $this->synced($second);
        $this->booksOn($other, $second, '2026-06-15 06:00:00');
        $this->story();   // دفاترُ المصدر الأوّل: إيرادُ مايو 1000.250
        $this->chart($second);
        $this->entry('2026-05-02', [[10, '70', '0'], [40, '0', '70']], [], $second);
        $u = $this->manager();
        $this->actingAs($u);
        $f = ['period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31'];
        $e = ReportExporter::start($u, ReportRun::open($u, 'profit', $f));
        ReportExporter::advance($e, 60);
        $this->assertStringContainsString('1000.250', (string) Storage::disk('local')->get(ReportExporter::path($e)));

        OdooCompany::query()->whereKey($this->src->id)->update(['company_id' => $other->id]);
        OdooCompany::query()->whereKey($second->id)->update(['company_id' => $this->co->id]);
        $this->app->forgetScopedInstances();
        $now = ReportRun::open($u->fresh('role'), 'profit', $f)->answer()['measures'][0]['value'];
        $this->assertSame('70.000', $now, 'الشاشةُ تقرأ دفاترَ شركته الصحيحة');

        [$path] = ReportExporter::deliver($e->fresh());
        $this->assertNull($path, 'الشاشةُ تقول 70.000، والملفُّ المُسلَّم فيه إيرادُ شركةٍ أخرى 1000.250');
    }

    /** تفعيلُ قدرةٍ لشركةٍ لا يراها ليس تغيّراً في حقّه */
    public function test_a_switch_of_a_company_that_is_not_mine_does_not_take_my_file(): void
    {
        $u = $this->manager();
        $e = $this->long($u);
        ReportExporter::advance($e, 60);
        $this->assertSame(ReportExport::READY, $e->fresh()->status);

        $far = $this->company('شركة بعيدة', false);
        $this->assertNotContains((string) $far->id, (array) hub_company_ids($u));
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $far->id, true, 'تفعيل');

        [$path, $why] = ReportExporter::deliver($e->fresh());
        $this->assertNotNull($path, "حُذف ملفُّه وقيل له: {$why}");
    }

    /** «تقريرٌ محجوبٌ لا يظهر اسمُه»: ولا في «ملفّاتي» */
    public function test_my_files_do_not_name_a_report_that_was_withdrawn(): void
    {
        $u = $this->manager();
        $e = $this->long($u);
        ReportExporter::advance($e, 60);
        $other = $this->company('شركة باء');
        $u->update(['companies' => [$other->id]]);

        $html = (string) $this->actingAs($u->fresh('role'))->get(route('reportcenter.index'))->assertOk()->getContent();
        $this->assertFalse(str_contains($html, 'شركة ألف'), 'اسمُ شركةٍ سُحبت منه باقٍ في «ملفّاتي»، ومعه «جاهز» وزرُّ «نزّل»');
    }

    /** ملفٌّ كاملٌ انتهى يومُه: يُقال إنه انتهى */
    public function test_a_file_past_its_day_says_so(): void
    {
        $u = $this->manager();
        $e = $this->long($u);
        ReportExporter::advance($e, 60);
        $this->travel(25)->hours();
        $this->assertNotSame('الملفُّ غيرُ جاهز', ReportExporter::deliver($e->fresh())[1], 'كان جاهزاً وانتهى يومُه');
    }

    /** قرصٌ ممتلئ: `put` تعود false ولا ترمي (`throw => false`)، فيُقال «جاهز» ولا ملفَّ */
    public function test_a_page_that_was_not_written_is_not_ready(): void
    {
        $u = $this->manager();
        $this->story();
        $this->actingAs($u);
        $d = ReportExporter::disk();
        Storage::set('local', new class($d->getDriver(), $d->getAdapter(), $d->getConfig()) extends \Illuminate\Filesystem\LocalFilesystemAdapter
        {
            public function put($path, $contents, $options = [])
            {
                return false;
            }
        });
        $e = ReportExporter::start($u, ReportRun::open($u, 'trial', ['period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31']));
        try {
            ReportExporter::advance($e, 60);
        } catch (\Throwable) {
        }
        $e->refresh();
        $this->assertNotSame(ReportExport::READY, $e->status, "قيل «جاهز، {$e->rows} سطراً»، وعند التنزيل: " . ReportExporter::deliver($e)[1]);
    }

    /** `User::isActive()` هي «الحكمُ الواحد»: حالةٌ قديمةٌ معها محرفٌ خفيٌّ يدخل صاحبُها ويطلب ملفَّه، ثم يُقال له إن حقوقَه تغيّرت */
    public function test_an_account_that_is_active_gets_its_file(): void
    {
        $u = $this->manager();
        $this->story();
        DB::table('users')->where('id', $u->id)->update(['status' => User::STATUS_ACTIVE . "\u{200F}"]);
        $u = User::query()->with('role')->findOrFail($u->id);
        $this->assertTrue($u->isActive());
        $this->actingAs($u);
        $e = ReportExporter::start($u, ReportRun::open($u, 'trial', ['period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31']));
        ReportExporter::advance($e, 60);
        $e->refresh();
        $this->assertSame(ReportExport::READY, $e->status, (string) $e->reason);
    }
}
