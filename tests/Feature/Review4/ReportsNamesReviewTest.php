<?php

namespace Tests\Feature\Review4;

use App\Models\Company;
use App\Models\Dashboard;
use App\Models\ReportExport;
use App\Models\Role;
use App\Models\User;
use App\Support\Money\Money;
use App\Support\Reports\ReportRun;
use App\Support\Reports\SavedReports;
use App\Support\Reports\Schedule\ReportDispatch;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Reports\ReportsCase;

/** مراجعةٌ مستقلّة: اسمُ التقرير المحجوب خارج شاشته */
class ReportsNamesReviewTest extends ReportsCase
{
    private const MAY = ['period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->world();
    }

    /** @param array<string, mixed> $matrix */
    private function auditor(Company $c, array $matrix): User
    {
        $role = Role::create(['name' => 'مدقّق ' . Str::random(5), 'scope' => 'all', 'flags' => ['audit' => 1], 'matrix' => $matrix]);

        return User::create(['name' => 'مدقّق', 'email' => Str::random(8) . '@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'companies' => [$c->id], 'password_changed_at' => now()]);
    }

    private function log(User $x): string
    {
        $this->travel(5)->minutes();

        return strip_tags((string) $this->actingAs($x)->withSession(['hub.company' => null])->get('/admin/audit')->assertOk()->getContent());
    }

    /** @param array<string, string> $f */
    private function download(User $u, string $key, array $f): void
    {
        $this->actingAs($u)->post(route('reportcenter.export', $key), $f)->assertRedirect();
        $this->actingAs($u)->get(route('reportcenter.file', ReportExport::query()->firstOrFail()->id))->assertOk();
    }

    /** مدقّقٌ يرى المهامَّ وحدَها: قيدُ «تصدير» محجوبٌ عنه بوحدته، وقيدُ التنزيل وقيدُ الجدولة بلا وحدةٍ فيسمّيان التقرير */
    public function test_the_log_does_not_name_a_report_its_reader_may_not_open(): void
    {
        $u = $this->manager();
        $this->download($u, 'profit', self::MAY + ['company' => $this->co->id]);
        $v = SavedReports::save($u, ReportRun::open($u, 'cash', ['company' => $this->co->id, 'period' => 'last_month']), 'النقد في الدفتر، شركة ألف');
        SavedReports::schedule($u, $v, ['frequency' => 'daily', 'hour' => 9, 'people' => [(string) $u->id]]);

        $x = $this->auditor($this->co, ['tasks' => ['v' => 1]]);
        $this->assertNull(ReportRun::open($x, 'profit', []));
        $text = $this->log($x);
        $this->assertFalse(str_contains($text, 'سطر من تقرير'), 'قيدُ التصدير نفسُه محجوبٌ كما ينبغي');
        $this->assertSame([], array_values(array_filter(['قائمة الدخل، شركة ألف', 'النقد في الدفتر، شركة ألف'], fn ($n) => str_contains($text, $n))), 'أسماءُ تقاريرَ لا تفتح له، في سجلّ التدقيق');
    }

    /** مديرُ شركتين شركتُه النشطةُ «ألف» نزّل تقريرَ «باء»: يُنسب القيدُ إلى «ألف» فيقرؤه مدقّقُها */
    public function test_the_log_of_a_company_does_not_name_a_report_of_another(): void
    {
        $b = $this->company('شركة باء');
        $this->booksOn($b, $this->source($b, 'KWD', 2));
        $u = $this->manager();
        $u->update(['companies' => [$this->co->id, $b->id]]);
        $u = $u->fresh('role');
        $this->withSession(['hub.company' => $this->co->id]);
        $this->download($u, 'trial', self::MAY + ['company' => $b->id]);

        $text = $this->log($this->auditor($this->co, self::booksMatrix(true, true)));
        $this->assertFalse(str_contains($text, 'ميزان المراجعة، شركة باء'), 'مدقّقُ «ألف» يقرأ أن تقريرَ «باء» نُزّل');
    }

    /** الاسمُ المقترحُ هو «التقرير، الشركة». فبعد السحب يبقيان في «محفوظاتي» وفي إشعار التوقّف */
    public function test_the_suggested_name_does_not_outlive_the_right(): void
    {
        $u = $this->manager();
        $f = ['company' => $this->co->id, 'period' => 'last_month'];
        $page = (string) $this->actingAs($u)->get(route('reportcenter.show', ['key' => 'profit'] + $f))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="name"[^>]*value="([^"]+)"/u', $page, $m));
        $v = SavedReports::save($u, ReportRun::open($u, 'profit', $f), html_entity_decode($m[1]));
        SavedReports::schedule($u, $v, ['frequency' => 'daily', 'hour' => 9, 'people' => [(string) $u->id]]);
        $u->update(['companies' => [$this->company('أخرى')->id]]);
        $this->travelTo('2026-06-16 09:01:00');
        ReportDispatch::run();

        $u = $u->fresh('role');
        $seen = [];
        foreach (['محفوظاتي' => route('reportcenter.index'), 'الإشعارات' => route('notifications.index')] as $where => $url) {
            if (str_contains(strip_tags((string) $this->actingAs($u)->get($url)->assertOk()->getContent()), 'قائمة الدخل، شركة ألف')) $seen[] = $where;
        }
        $this->assertSame([], $seen, 'اسمُ التقرير والشركة بعد سحبهما');
    }

    /** أخفى «مؤشرٌ من تقرير» من تخصيصه، ثم أضاف واحداً: «أُضيف…» ولا شيءَ يظهر */
    public function test_a_tile_said_to_be_added_is_seen(): void
    {
        $u = $this->manager();
        $u->update(['prefs' => ['dash' => ['hidden' => ['metric']]]]);
        $u = $u->fresh('role');
        $b = Dashboard::create(['name' => 'لوحتي', 'owner_id' => $u->id]);
        $f = ['company' => $this->co->id, 'period' => 'last_month'];
        $r = $this->actingAs($u)->post(route('reportcenter.pin', 'profit'), $f + ['board' => $b->id]);
        if ($r->getSession()->has('err')) {
            $this->assertStringContainsString('أخفيت', (string) $r->getSession()->get('err'));

            return;
        }
        $said = (string) $r->getSession()->get('ok');
        $value = Money::group(ReportRun::open($u, 'profit', $f)->answer()['headline']['value']);
        $this->assertTrue(str_contains((string) $this->actingAs($u)->get(route('dashboard', ['d' => $b->id]))->getContent(), $value), "قيل له: {$said}. ولا أثرَ له في اللوحة");
    }
}
