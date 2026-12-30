<?php

namespace Tests\Feature\Books;

use App\Support\Insights\Books\BooksExport;
use App\Support\Insights\Books\BooksScreen;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\InformationArchitecture;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class BooksScreenTest extends BooksCase
{
    private const MAY = ['period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31', 'span' => 'month'];

    private function url(string $name = 'index', array $x = []): string
    {
        return route("companybooks.{$name}", $x + ['company' => $this->co->id] + self::MAY);
    }

    public function test_the_screen_answers_its_four_questions_and_every_figure_opens(): void
    {
        $this->story();
        $this->partner(7, 'شركة النور');
        $this->payment('2026-05-15', '300');
        $html = $this->actingAs($this->owner)->get($this->url())->assertOk()
            ->assertSeeInOrder(['الربح في الدفاتر', '450.150', '−49.850', 'إيراد الدفاتر', '1,000.250', '500.000', 'تكلفة المبيعات', '400.100', 'المصروفات', '150.000', 'لنا', '700.250', 'شركة النور', 'علينا', '400.100', 'النقد في الدفتر', '1,850.000', 'التحصيل من العملاء', '300.000', 'من أين هذه الأرقام'])
            ->getContent();
        $this->assertStringNotContainsString('رصيد البنك', $html);
        preg_match_all('#href="([^"]*company-books/(?:lines|aging|receipts|statement)[^"]*)"#', $html, $m);
        $links = array_unique(array_map('html_entity_decode', $m[1]));
        $this->assertGreaterThan(10, count($links));
        foreach ($links as $l) $this->assertSame(200, $this->get($l)->getStatusCode(), $l);
    }

    public function test_each_statement_renders_and_its_lines_open(): void
    {
        $this->story();
        $this->actingAs($this->owner);
        foreach (array_keys(BooksScreen::STATEMENTS) as $k) {
            $html = $this->get($this->url('statement', ['kind' => $k]))->assertOk()->getContent();
            preg_match('#href="([^"]*company-books/lines[^"]*)"#', $html, $m);
            $this->assertNotEmpty($m, $k);
            $this->get(html_entity_decode($m[1]))->assertOk()->assertSee('MOV');
        }
        $this->get($this->url('statement', ['kind' => 'x']))->assertNotFound();
        $this->get($this->url('lines', ['account' => 'x', 'to' => '2026-05-31']))->assertNotFound();
        $this->get($this->url('lines', ['section' => 'income', 'to' => '2026-13-45']))->assertNotFound();
        $this->assertLessThan(500, $this->get($this->url('lines', ['section' => 'income', 'to' => '2026-05-31', 'page' => '9223372036854775807']))->getStatusCode());
    }

    public function test_the_door_is_the_books_right_in_that_company(): void
    {
        $this->story();
        $other = $this->company('شركة باء');
        $paths = [$this->url(), $this->url('statement', ['kind' => 'profit']), $this->url('aging'), $this->url('lines', ['section' => 'income', 'to' => '2026-05-31']), $this->url('receipts'), $this->url('export', ['what' => 'profit'])];
        foreach (['entries', 'accounts2', 'fin'] as $without) {
            $this->actingAs($this->reader([$this->co->id], [$without => []] + $this->booksMatrix()));
            foreach ($paths as $p) $this->get($p)->assertForbidden();
        }
        $stranger = $this->reader([$other->id], ['entries' => ['v' => 1, 'export' => 1]] + $this->booksMatrix());
        $this->actingAs($stranger);
        foreach ($paths as $p) $this->get($p)->assertNotFound();
        $this->assertFalse(app(InformationArchitecture::class)->guard('company_books', $stranger));

        CompanyFeatures::set($this->owner, MirrorScope::AREAS['books']['feature'], $this->co->id, false, 'x');
        $mine = $this->reader([$this->co->id], $this->booksMatrix());
        $this->actingAs($mine);
        foreach ($paths as $p) $this->assertContains($this->get($p)->getStatusCode(), [403, 404], $p);
        $this->get(route('companybooks.index'))->assertOk()->assertSee('لم تُفعَّل دفاترُ')->assertDontSee('450.150');
    }

    public function test_party_names_stay_hidden_across_the_screens_and_the_file(): void
    {
        $this->story();
        $this->partner(7, 'عميلٌ سرّيّ');
        $this->payment('2026-05-15', '300');
        $u = $this->reader([$this->co->id], ['entries' => ['v' => 1, 'export' => 1]] + $this->booksMatrix(false));
        $this->actingAs($u);
        foreach ([$this->url(), $this->url('aging'), $this->url('aging', ['by' => 'documents']), $this->url('receipts'), $this->url('lines', ['section' => 'income', 'to' => '2026-05-31'])] as $p) $this->get($p)->assertOk()->assertDontSee('سرّيّ');
        $this->get($this->url('aging', ['party' => $this->src->id . ':7']))->assertNotFound();
        $csv = $this->get($this->url('export', ['what' => 'receivable', 'day' => '2026-05-31']))->assertOk()->streamedContent();
        $this->assertStringNotContainsString('سرّيّ', $csv);
        $this->assertStringContainsString('700.25', $csv);
        $this->actingAs($this->owner)->get($this->url('aging'))->assertSee('عميلٌ سرّيّ');
    }

    public function test_export_needs_its_right_goes_through_the_belt_and_leaves_a_trace(): void
    {
        $this->story();
        $this->account(95, '9500', '=HYPERLINK("x")', 'expense');
        $this->entry('2026-05-21', [[95, '1', '0'], [10, '0', '1']]);
        $this->actingAs($this->reader([$this->co->id], $this->booksMatrix()));
        $this->get($this->url('export', ['what' => 'trial']))->assertForbidden();
        $this->get($this->url('statement', ['kind' => 'trial']))->assertOk()->assertDontSee('تنزيل CSV');

        $u = $this->reader([$this->co->id], ['entries' => ['v' => 1, 'export' => 1]] + $this->booksMatrix(cash: true));
        $this->actingAs($u);
        $this->get($this->url('statement', ['kind' => 'trial']))->assertOk()->assertSee('تنزيل CSV');
        $csv = $this->get($this->url('export', ['what' => 'trial']))->assertOk()->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString(',-700.000,0.000,1000.250,-1700.250,', $csv, 'السالبُ رقمٌ لا نصّ');
        $trace = DB::table('audits')->where('user_id', $u->id)->where('module', 'entries')->where('action', 'like', 'تصدير%')->get();
        $this->assertCount(1, $trace);
        $this->assertStringContainsString('ميزان المراجعة', json_encode($trace[0], JSON_UNESCAPED_UNICODE));

        \App\Models\Setting::updateOrCreate(['key' => 'security.freeze_exports'], ['value' => '1']);
        Cache::forget('settings:all');
        $this->get($this->url('export', ['what' => 'trial']))->assertStatus(423);
        $this->assertSame("'+1", BooksExport::cell('+1'));
    }

    public function test_export_after_hours_follows_the_night_key_of_its_module(): void
    {
        $this->story();
        \App\Models\Setting::updateOrCreate(['key' => 'sec.hours_on'], ['value' => '1']);
        \App\Models\Setting::updateOrCreate(['key' => 'sec.strict_files'], ['value' => '1']);
        Cache::forget('settings:all');
        $this->travelTo('2026-06-16 03:00:00');
        if (! hub_after_hours()) $this->markTestSkipped('الإعدادُ الافتراضيّ لا يعدّ الثالثةَ فجراً خارجَ الدوام');
        $this->actingAs($this->reader([$this->co->id], ['entries' => ['v' => 1, 'export' => 1]] + $this->booksMatrix(cash: true)));
        $this->get($this->url('export', ['what' => 'trial']))->assertForbidden();
        $this->actingAs($this->reader([$this->co->id], ['entries' => ['v' => 1, 'export' => 1, 'exportNight' => 1]] + $this->booksMatrix(cash: true)));
        $this->get($this->url('export', ['what' => 'trial']))->assertOk();
    }
}
