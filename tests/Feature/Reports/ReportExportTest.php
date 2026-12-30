<?php

namespace Tests\Feature\Reports;

use App\Models\AuditEntry;
use App\Models\ReportExport;
use App\Models\Setting;
use App\Models\User;
use App\Support\Platform\CompanyFeatures;
use App\Support\Reports\ReportExporter;
use App\Support\Reports\ReportRun;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** الملفُّ يُجهَّز بحقٍّ قائمٍ ويُسلَّم بحقٍّ قائم */
class ReportExportTest extends ReportsCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->world();
    }

    /** ملفٌّ من أكثر من صفحة لم يبدأ بعد */
    private function long(User $u): ReportExport
    {
        for ($i = 100; $i < 100 + ReportExporter::PAGE + 40; $i++) $this->account($i, "9{$i}", "حساب {$i}", 'expense');
        $this->entry('2026-05-09', [...array_map(fn ($i) => [$i, '1.001', '0'], range(100, 99 + ReportExporter::PAGE + 40)), [10, '0', (string) BigDecimal::of('1.001')->multipliedBy(ReportExporter::PAGE + 40)]]);
        $this->actingAs($u);
        $e = ReportExporter::start($u, ReportRun::open($u, 'trial', ['period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31']));
        $this->assertInstanceOf(ReportExport::class, $e);

        return $e;
    }

    public function test_a_small_file_is_ready_at_once_and_says_what_the_screen_says(): void
    {
        $u = $this->manager();
        $f = ['company' => $this->co->id, 'period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31'];
        $to = $this->actingAs($u)->post(route('reportcenter.export', 'profit'), $f)->assertRedirect()->headers->get('Location');
        $csv = $this->actingAs($u)->get($to)->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->streamedContent();
        $net = ReportRun::open($u, 'profit', $f)->answer()['headline']['value'];
        $this->assertStringContainsString($net, $csv);
        $this->assertStringContainsString('1000.250', $csv);
        $this->assertSame(1, AuditEntry::query()->where('action', ReportExporter::AUDIT_DOWNLOAD)->count());
        $this->actingAs($this->manager())->get($to)->assertNotFound();
    }

    public function test_a_long_file_is_finished_by_the_scheduler(): void
    {
        $u = $this->manager();
        $e = $this->long($u);
        ReportExporter::advance($e, 0);
        $this->assertSame(['preparing', 1, ReportExporter::PAGE], [$e->fresh()->status, $e->fresh()->page, $e->fresh()->rows]);
        $this->assertSame([null, 'الملفُّ غيرُ جاهز'], ReportExporter::deliver($e->fresh()));
        $this->artisan('hub:reports')->assertSuccessful();
        $e->refresh();
        $this->assertSame(['ready', $e->total], [$e->status, $e->rows]);
        $lines = explode("\n", trim(Storage::disk('local')->get(ReportExporter::path($e))));
        $this->assertCount(ReportExporter::PAGE + 40, array_filter($lines, fn ($l) => str_contains($l, 'حساب ')), 'سطرٌ سقط أو تكرّر بين صفحتين');
    }

    /** دفترٌ كبيرٌ تطول قراءتُه: الوقتُ المعطى للكتابة، فلا تذهب به القراءةُ وتبقى صفحةٌ لكلِّ دور */
    public function test_a_slow_reading_does_not_eat_the_time_to_write(): void
    {
        $e = $this->long($this->manager());
        $slow = false;
        DB::listen(function (QueryExecuted $q) use (&$slow) {
            if ($slow || ! str_contains($q->sql, 'odoo_ledger_lines')) return;
            $slow = true;
            usleep(1_100_000);
        });
        ReportExporter::advance($e, 1);
        $this->assertSame([true, 'ready', 2], [$slow, $e->fresh()->status, $e->fresh()->page]);
    }

    /** والطويلُ جدّاً لا ينتظره المتصفّح: يُطلب فيعود صاحبُه إلى «ملفّاتي»، ويُكتب كلُّه في الأمر المجدول */
    public function test_a_very_long_file_is_not_written_while_the_browser_waits(): void
    {
        $this->payment('2026-05-10', '1.500');
        $row = (array) DB::table('odoo_payments')->orderByDesc('odoo_id')->first();
        foreach (array_chunk(range(1, ReportExporter::AT_ONCE), 250) as $part) {
            DB::table('odoo_payments')->insert(array_map(fn (int $i) => ['id' => (string) Str::uuid(), 'odoo_id' => $row['odoo_id'] + $i] + $row, $part));
        }
        $u = $this->manager();
        $f = ['company' => $this->co->id, 'period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31'];
        $total = ReportRun::open($u, 'receipts', $f)->count();
        $this->assertGreaterThan(ReportExporter::AT_ONCE, $total);
        $this->actingAs($u)->post(route('reportcenter.export', 'receipts'), $f)->assertRedirect(route('reportcenter.index'))->assertSessionHas('ok');
        $e = ReportExport::query()->where('user_id', $u->id)->sole();
        $this->assertSame(['preparing', 0, $total], [$e->status, $e->page, $e->total]);
        $this->actingAs($u)->get(route('reportcenter.index'))->assertOk()->assertSee('يُجهَّز: 0 من ' . number_format($total));
        $this->artisan('hub:reports')->assertSuccessful();
        $this->assertSame(['ready', $total], [$e->fresh()->status, $e->fresh()->rows]);
        $this->assertSame($total, substr_count((string) $this->actingAs($u)->get(route('reportcenter.file', $e->id))->assertOk()->streamedContent(), ',2026-05-'), 'سطرٌ سقط أو تكرّر');
    }

    /** كاتبٌ انقطع بعد أن كتب وقبل أن يسجّل: لا سطرَ يتكرّر */
    public function test_a_writer_that_was_cut_off_does_not_repeat_a_line(): void
    {
        $e = $this->long($this->manager());
        ReportExporter::advance($e, 0);
        file_put_contents(Storage::disk('local')->path(ReportExporter::path($e)), "سطرٌ حساب مقطوع\n", FILE_APPEND);
        $e->fresh()->update(['held_until' => now()->subSecond()]);
        ReportExporter::advance($e->fresh(), 60);
        $this->assertSame(['ready', $e->total], [$e->fresh()->status, $e->fresh()->rows]);
        $this->assertStringNotContainsString('مقطوع', Storage::disk('local')->get(ReportExporter::path($e)));
    }

    /** @return iterable<string, array{0: callable}> */
    public static function withdrawals(): iterable
    {
        yield 'سُحبت الشركة' => [fn (self $t, User $u) => $u->update(['companies' => [$t->company('شركة أخرى')->id]])];
        yield 'سُحبت الوحدة' => [fn (self $t, User $u) => $u->role->update(['matrix' => ['fin' => ['v' => 1]]])];
        yield 'سُحبت الشركةُ وله غيرُها' => [function (self $t, User $u) {
            $c = $t->company('شركة ثانية');
            $u->update(['companies' => [$c->id]]);
        }];
        yield 'أُطفئت القدرة' => [fn (self $t, User $u) => CompanyFeatures::set($t->owner, MirrorScope::AREAS['books']['feature'], $t->co->id, false, 'إيقاف')];
        yield 'أُوقف الحساب' => [fn (self $t, User $u) => $u->update(['status' => 'موقوف'])];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('withdrawals')]
    public function test_a_right_withdrawn_while_it_is_made_stops_it(callable $withdraw): void
    {
        $u = $this->manager();
        $e = $this->long($u);
        ReportExporter::advance($e, 0);
        Storage::disk('local')->assertExists(ReportExporter::path($e));
        $withdraw($this, $u);
        $this->artisan('hub:reports')->assertSuccessful();
        $this->assertSame(['stopped', ReportExporter::RIGHTS_CHANGED, 1], [$e->fresh()->status, $e->fresh()->reason, $e->fresh()->page]);
        Storage::disk('local')->assertMissing(ReportExporter::path($e));
    }

    /** والسحبُ بين صفحتين من التشغيل نفسه، وبعد الصفحة الأخيرة قبل أن يُقال «جاهز» @return iterable<string, array{0: int}> */
    public static function pages(): iterable
    {
        yield 'بعد الأولى' => [1];
        yield 'بعد الأخيرة' => [2];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function test_a_right_withdrawn_between_two_pages_of_one_run_stops_it(int $after): void
    {
        $u = $this->manager();
        $e = $this->long($u);
        $n = 0;
        DB::listen(function (QueryExecuted $q) use (&$n, $u, $after) {
            if (str_contains($q->sql, 'report_exports') && str_contains($q->sql, 'bytes') && str_starts_with($q->sql, 'update') && ++$n === $after) $u->update(['companies' => [$this->company('شركة أخرى')->id]]);
        });
        ReportExporter::advance($e, 60);
        $this->assertSame([$after, 'stopped', ReportExporter::RIGHTS_CHANGED, $after], [$n, $e->fresh()->status, $e->fresh()->reason, $e->fresh()->page]);
        Storage::disk('local')->assertMissing(ReportExporter::path($e));
    }

    /** @return iterable<string, array{0: int, 1: int}> */
    public static function takers(): iterable
    {
        yield 'كتب صفحةً ولم يُتمّ' => [0, 1];
        yield 'أتمّه' => [60, 2];
    }

    /** طالت قراءةُ الأوّل فأخذ الثاني دورَه: يعود الأوّلُ فلا يكتب ولا يقصّ ولا يسجّل، ثم يُتمّه غيرُه بلا سطرٍ مكرّر */
    #[\PHPUnit\Framework\Attributes\DataProvider('takers')]
    public function test_a_writer_whose_turn_was_taken_leaves_the_file_to_the_other(int $seconds, int $pages): void
    {
        $e = $this->long($this->manager());
        $slow = $e->fresh();
        $seen = null;
        DB::listen(function (QueryExecuted $q) use (&$seen, $e, $seconds) {
            if ($seen !== null || ! str_contains($q->sql, 'odoo_ledger_lines')) return;
            $seen = [];
            $this->travel(5)->minutes();
            ReportExporter::advance($e->fresh(), $seconds);
            $seen = [$e->fresh()->only(['page', 'rows', 'bytes', 'claim', 'status']), Storage::disk('local')->get(ReportExporter::path($e))];
        });
        ReportExporter::advance($slow, 60);
        $this->assertSame($pages, $seen[0]['page'] ?? null);
        $this->assertSame($seen, [$e->fresh()->only(['page', 'rows', 'bytes', 'claim', 'status']), Storage::disk('local')->get(ReportExporter::path($e))], 'كتب من فقد دورَه أو سجّل');
        ReportExporter::advance($e->fresh(), 60);
        $lines = explode("\n", trim(Storage::disk('local')->get(ReportExporter::path($e))));
        $this->assertSame(['ready', ReportExporter::PAGE + 40], [$e->fresh()->status, count(array_filter($lines, fn ($l) => str_contains($l, 'حساب ')))]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('withdrawals')]
    public function test_a_right_withdrawn_before_the_download_keeps_the_file(callable $withdraw): void
    {
        $u = $this->manager();
        $e = $this->long($u);
        ReportExporter::advance($e, 60);
        $this->assertSame('ready', $e->fresh()->status);
        $withdraw($this, $u);
        $r = $this->actingAs($u->fresh())->get(route('reportcenter.file', $e->id));
        $this->assertNotSame(200, $r->getStatusCode());
        $this->assertSame([null, ReportExporter::RIGHTS_CHANGED], ReportExporter::deliver($e->fresh()));
        Storage::disk('local')->assertMissing(ReportExporter::path($e));
    }

    /** التقريرُ ما زال يفتح له، لكن أسماءَ الأطراف حُجبت: لا يُكمَل ملفٌّ بدأ بها */
    public function test_a_name_hidden_midway_stops_it_too(): void
    {
        $u = $this->manager();
        $this->actingAs($u);
        $e = ReportExporter::start($u, ReportRun::open($u, 'receivable', []));
        $u->role->update(['matrix' => ['clients' => []] + (array) $u->role->matrix]);
        $this->assertNotNull(ReportRun::open($u->fresh('role'), 'receivable', []));
        ReportExporter::advance($e, 5);
        $this->assertSame(ReportExporter::RIGHTS_CHANGED, $e->fresh()->reason);
    }

    public function test_a_source_that_moves_on_stops_it(): void
    {
        $e = $this->long($this->manager());
        ReportExporter::advance($e, 0);
        $this->booksOn(throughUtc: '2026-06-15 09:00:00');
        ReportExporter::advance($e->fresh(), 5);
        $this->assertSame(ReportExporter::SOURCE_MOVED, $e->fresh()->reason);
    }

    /** مبلغان تبادلا بعضَهما بين صفحتين: المجموعُ والعددُ والاكتمالُ كما كانت، والصفوفُ ليست هي */
    public function test_rows_that_changed_under_the_same_total_stop_it(): void
    {
        $e = $this->long($this->manager());
        ReportExporter::advance($e, 0);
        DB::table('odoo_ledger_lines')->where('account_odoo_id', 100)->update(['debit' => '1.000']);
        DB::table('odoo_ledger_lines')->where('account_odoo_id', 101)->update(['debit' => '1.002']);
        ReportExporter::advance($e->fresh(), 5);
        $this->assertSame(ReportExporter::SOURCE_MOVED, $e->fresh()->reason);
        Storage::disk('local')->assertMissing(ReportExporter::path($e));
    }

    /** رُبطت بالشركة شركةُ أودو ثانيةٌ والملفُّ في منتصفه، ولا سطرَ لها بعد: لا يراه الحقُّ ولا البصمة */
    public function test_a_link_that_changed_midway_stops_it(): void
    {
        $e = $this->long($this->manager());
        ReportExporter::advance($e, 0);
        $second = $this->source($this->co, 'KWD', 2);
        $this->booksOn($this->co, $second);
        ReportExporter::advance($e->fresh(), 5);
        $this->assertSame(ReportExporter::LINK_CHANGED, $e->fresh()->reason);
    }

    /** ضاع الملفُّ بين صفحتين من التشغيل نفسه: ما يُكتب بعده في موضعه يترك فراغاً في أوّله، والحجمُ يصحّ */
    public function test_a_file_lost_between_two_pages_of_one_run_is_not_ready(): void
    {
        $e = $this->long($this->manager());
        $gone = false;
        DB::listen(function (QueryExecuted $q) use (&$gone, $e) {
            if ($gone || ! str_starts_with($q->sql, 'update') || ! str_contains($q->sql, 'report_exports') || ! str_contains($q->sql, 'bytes')) return;
            $gone = Storage::disk('local')->delete(ReportExporter::path($e));
        });
        ReportExporter::advance($e, 60);
        $this->assertSame([true, 'stopped', ReportExporter::LOST], [$gone, $e->fresh()->status, $e->fresh()->reason]);
        Storage::disk('local')->assertMissing(ReportExporter::path($e));
    }

    /** ملفٌّ قُصّ بعد أن تمّ لا يُسلَّم */
    public function test_a_file_cut_short_on_the_disk_is_not_delivered(): void
    {
        $e = $this->long($this->manager());
        ReportExporter::advance($e, 60);
        $this->assertNotNull(ReportExporter::deliver($e->fresh())[0]);
        $f = Storage::disk('local')->path(ReportExporter::path($e));
        file_put_contents($f, substr((string) file_get_contents($f), 0, -20));
        $this->assertNull(ReportExporter::deliver($e->fresh())[0]);
    }

    /** ما قُرئ مرّةً وقُلّب من الذاكرة هو ما يُقرأ صفحةً صفحة، في كلِّ تقرير، وبصمتُه لا تتغيّر بلا تغيُّر */
    public function test_rows_held_once_are_the_rows_read_page_by_page(): void
    {
        foreach (['2026-05-03', '2026-05-15', '2026-05-15'] as $i => $day) $this->payment($day, "10{$i}.250");
        $u = $this->manager();
        $this->actingAs($u);
        foreach (self::KEYS as $k) {
            $f = ['company' => $this->co->id] + ($k === 'stock' ? ['state' => 'all'] : ['period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31']);
            [$plain, $held] = [ReportRun::open($u, $k, $f), ReportRun::open($u, $k, $f)];
            $digest = $held->hold(ReportExporter::LIMIT);
            $this->assertNotNull($digest, $k);
            $this->assertSame([$digest, $plain->count()], [ReportRun::open($u, $k, $f)->hold(ReportExporter::LIMIT), $held->count()], $k);
            $this->assertGreaterThan(0, $plain->count(), $k);
            for ($p = 1; $p <= intdiv($plain->count() + 1, 2); $p++) $this->assertSame($plain->rows($p, 2), $held->rows($p, 2), "{$k}، الصفحة {$p}");
        }
    }

    public function test_the_freeze_holds_the_file_and_the_right_to_export_is_asked(): void
    {
        $u = $this->manager();
        $e = $this->long($u);
        ReportExporter::advance($e, 60);
        Setting::updateOrCreate(['key' => 'security.freeze_exports'], ['value' => '1']);
        \Illuminate\Support\Facades\Cache::flush();
        $this->actingAs($u)->get(route('reportcenter.file', $e->id))->assertRedirect()->assertSessionHas('err');
        $this->actingAs($u)->post(route('reportcenter.export', 'profit'), [])->assertStatus(423);
        Setting::updateOrCreate(['key' => 'security.freeze_exports'], ['value' => '0']);
        \Illuminate\Support\Facades\Cache::flush();
        $this->actingAs($u)->get(route('reportcenter.file', $e->id))->assertOk();

        $plain = $this->reader([$this->co->id], self::booksMatrix());
        $this->actingAs($plain)->get(route('reportcenter.show', 'profit'))->assertOk()->assertDontSee('نزّل CSV');
        $this->actingAs($plain)->post(route('reportcenter.export', 'profit'), [])->assertStatus(403);
    }

    public function test_a_file_is_removed_after_its_day(): void
    {
        $u = $this->manager();
        $e = $this->long($u);
        ReportExporter::advance($e, 60);
        $this->travel(25)->hours();
        $this->actingAs($u)->get(route('reportcenter.file', $e->id))->assertRedirect();
        $this->artisan('hub:reports');
        $this->assertNull($e->fresh());
        Storage::disk('local')->assertMissing(ReportExporter::path($e));
    }
}
