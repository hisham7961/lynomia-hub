<?php

namespace Tests\Feature\Books;

use App\Models\Company;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Ask\Tools\BooksFindingsTool;
use App\Support\Insights\Books\Audit\AuditCatalogue;
use App\Support\Insights\Books\Audit\BooksAudit;
use App\Support\Insights\Books\Audit\BooksFindings;
use App\Support\Insights\Books\Audit\FindingDecision;
use App\Support\Metrics\Books\Books;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** E-038: أمرٌ بيع بأقلَّ من تكلفته، وأمرٌ لا تُعرف تكلفتُه. لكلٍّ دليلُه وقراره، ولمن يرى التكلفةَ وحدَه */
class SalesLeaksTest extends BooksCase
{
    use InteractsWithMobileAuth;

    private const MOBILE = '/api/mobile/v1/ops/books/audit';

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chart();
        $this->partner(7, 'عميل سين');
        $this->product(1, 'صنف أ');
        CompanyFeatures::set($this->owner, BooksAudit::FEATURE, $this->co->id, true, 'تجربة');
        CompanyFeatures::set($this->owner, AuditCatalogue::LEAKS, $this->co->id, true, 'تجربة');
        // أوّلُ مستندٍ في التجهيز لا قيدَ له: يُرفع كي لا ينتظر هنا إلا ما نختبره
        DB::table('odoo_invoices')->where('name', 'أوّلُ مستند')->update(['removed_at' => now()]);
        $this->clerk = $this->reader([$this->co->id], $this->matrix());
    }

    private function matrix(array $x = []): array
    {
        return array_replace($this->booksMatrix(cash: true), ['entries' => ['v' => 1, 'e' => 1], 'tasks' => ['v' => 1, 'a' => 1], 'plans' => ['v' => 1]], $x);
    }

    private function sold(string $name, array ...$lines): string
    {
        return $this->order('2026-05-03', array_map(fn (array $l) => [1, $l[0], ['quantity' => $l[1], 'unit_cost' => $l[2]]], $lines), ['name' => $name]);
    }

    private function audit(): void
    {
        BooksAudit::run($this->co->id);
    }

    /** @return array<string, string> المرجعُ ⇒ المبلغ */
    private function found(string $check): array
    {
        return DB::table('books_findings')->where('check_key', $check)->whereNull('gone_at')->orderBy('reference')->get()->mapWithKeys(fn ($f) => [$f->reference => (string) \Brick\Math\BigDecimal::of((string) $f->amount)->toScale(3)])->all();
    }

    private function finding(string $check): object
    {
        $f = DB::table('books_findings')->where('check_key', $check)->get();
        $this->assertCount(1, $f);

        return $f[0];
    }

    public function test_a_loss_is_named_and_what_is_not_known_is_not_called_a_loss(): void
    {
        $this->sold('GAIN', ['100', '2', '30']);
        $this->sold('EVEN', ['60', '2', '30']);
        $this->sold('LOSS', ['50', '2', '30.250']);
        $this->sold('UNKNOWN', ['10', '1', '90'], ['5', '1', '0'], ['7', '1', null]);
        $this->audit();
        $this->assertSame(['LOSS' => '10.500'], $this->found('sold_below_cost'));
        $this->assertSame(['UNKNOWN' => '12.000'], $this->found('cost_missing'));
        $u = $this->clerk;
        $one = BooksFindings::one($u, $this->finding('sold_below_cost')->id);
        $this->assertSame(['LOSS', '30.25', 'صنف أ'], [$one['document']['name'], $one['document']['items'][0]['unit_cost'], $one['document']['items'][0]['name']]);
        $this->assertNull(BooksFindings::one($u, $this->finding('cost_missing')->id)['document']['items'][1]['unit_cost'], 'صفرُ أودو ليس تكلفة');
        $this->actingAs($u)->get('/company-books/audit/' . $this->finding('cost_missing')->id)->assertOk()->assertSee('لم تُكتب')->assertSee('بنودُ الأمر');
        $this->actingAs($u)->get('/company-books/audit?company=' . $this->co->id)->assertOk()->assertSee('LOSS')->assertSee('بيع بأقلّ من التكلفة');
    }

    /** ردُّ بضاعةٍ ليس بيعاً: لا يُقال «خسر»، ولا يُخفي ما خسر معه */
    public function test_goods_that_came_back_are_not_a_loss_and_do_not_hide_one(): void
    {
        $this->sold('BACK', ['-100', '-2', '30']);
        $this->sold('BACK-LESS', ['-100', '-2', '30'], ['5', '1', null]);
        $this->sold('BACK-FEE', ['-100', '-2', '30'], ['-10', '1', null]);
        $this->sold('SWAP-LOSS', ['-100', '-2', '30'], ['50', '1', '60']);
        $this->sold('SWAP-GAIN', ['-100', '-2', '30'], ['80', '1', '60']);
        $this->audit();
        $this->assertSame(['SWAP-LOSS' => '10.000'], $this->found('sold_below_cost'));
        // والشاشةُ تقول ما يقوله التدقيق
        CompanyFeatures::set($this->owner, \App\Support\Metrics\Commerce\OrderMargins::FEATURE, $this->co->id, true, 'تجربة');
        $r = \App\Support\Metrics\Commerce\OrderMargins::read($this->owner, (string) $this->co->id, \App\Support\Metrics\DateRange::of('2026-05-01', '2026-05-31'), 'loss');
        $this->assertSame([['SWAP-LOSS'], 1], [array_column($r['rows'], 'name'), $r['sums'][0]['losing']]);
    }

    /** الخدمةُ لا يُدخل أحدٌ تكلفتَها عادةً: لا يصير كلُّ أمرٍ فيه خدمةٌ ملاحظة. وما لا يُعرف نوعُه يُسأل عنه */
    public function test_orders_with_services_do_not_flood_the_missing_costs(): void
    {
        $this->product(2, 'تركيب');
        $this->product(3, 'صنفٌ يُخزَّن');
        DB::table('odoo_products')->where('odoo_id', 2)->update(['stockable' => false]);
        DB::table('odoo_products')->where('odoo_id', 3)->update(['stockable' => true]);
        $line = fn (int $product, ?string $cost) => [$product, '50', ['quantity' => '1', 'unit_cost' => $cost]];
        foreach (range(1, 5) as $i) $this->order('2026-05-03', [$line(3, '20'), $line(2, null)], ['name' => "SERVICE-{$i}"]);
        $this->order('2026-05-03', [$line(3, null), $line(2, '0')], ['name' => 'GOODS']);
        $this->order('2026-05-03', [$line(1, null)], ['name' => 'KIND-UNKNOWN']);
        $this->audit();
        $this->assertSame(['GOODS', 'KIND-UNKNOWN'], array_keys($this->found('cost_missing')));
        $this->assertSame([], $this->found('sold_below_cost'), 'أمرٌ فيه خدمةٌ بلا تكلفةٍ مجهولٌ لا خاسر');
    }

    public function test_a_source_that_writes_no_costs_is_not_checked_rather_than_clean_or_full_of_notes(): void
    {
        $this->sold('A', ['50', '1', null]);
        $this->audit();
        $this->assertSame([], $this->found('cost_missing'));
        foreach (['sold_below_cost', 'cost_missing'] as $k) $this->assertSame('not_checked', DB::table('books_checks')->where('check_key', $k)->where('from_day', 'like', '2026%')->value('status'));
    }

    /** ما أُغلق بسببٍ لا يعود للسبب نفسِه، ويعود إن تبدّل الأمر */
    public function test_closed_with_a_reason_it_stays_closed_until_the_order_changes(): void
    {
        $id = $this->sold('LOSS', ['50', '1', '60']);
        $this->audit();
        $f = $this->finding('sold_below_cost');
        $this->assertSame('reason', FindingDecision::decide($this->clerk, $f->id, ['decision' => 'accepted', 'seen' => $f->state])['code']);
        $this->assertSame('saved', FindingDecision::decide($this->clerk, $f->id, ['decision' => 'accepted', 'reason' => 'عرضُ افتتاح', 'seen' => $f->state])['code']);
        $this->travel(1)->days();
        $this->audit();
        $b = Books::for($this->clerk, $this->co->id);
        $this->assertSame(0, BooksFindings::counts($b)['waiting']);
        DB::table('odoo_sales_order_lines')->where('order_id', $id)->update(['unit_cost' => '75']);
        $this->audit();
        $this->assertSame(1, BooksFindings::counts($b)['waiting']);
        DB::table('odoo_sales_order_lines')->where('order_id', $id)->update(['unit_cost' => '20']);
        $this->audit();
        $this->assertSame([0, 1], [BooksFindings::counts($b)['waiting'], BooksFindings::counts($b)['gone']]);
    }

    /** من حُجبت عنه التكلفةُ لا يرى الملاحظةَ ولا عددَها، ولا في السجلّ والمهمّة والتنبيه */
    public function test_whoever_may_not_see_costs_learns_nothing_of_them(): void
    {
        $this->sold('SO-LOSS', ['50', '1', '60']);
        $this->sold('SO-NONE', ['50', '1', null]);
        $this->audit();
        $f = $this->finding('sold_below_cost');
        $this->assertSame(0, DB::table('alert_instances')->where('dedup_key', BooksAudit::key($this->co->id))->where('status', '!=', 'resolved')->count(), 'التنبيهُ يبلغ من حُجبت عنه');
        $blind = [$this->reader([$this->co->id], $this->matrix(['plans' => ['v' => 0]])), $this->reader([$this->co->id], $this->matrix(), ['field_rules' => ['plans' => ['unitCost' => 'hide']]])];
        foreach ($blind as $u) {
            $this->assertSame(0, BooksFindings::counts(Books::for($u, $this->co->id))['waiting']);
            $this->assertNull(BooksFindings::one($u, $f->id));
            $this->actingAs($u)->get('/company-books/audit?company=' . $this->co->id)->assertOk()->assertDontSee('SO-LOSS')->assertDontSee('SO-NONE')->assertSee('محجوبٌ عن حسابك');
            $this->actingAs($u)->get('/company-books/audit/' . $f->id)->assertNotFound();
            $this->actingAs($u)->post('/company-books/audit/' . $f->id , ['decision' => 'fine', 'seen' => $f->state])->assertNotFound();
        }
        $done = FindingDecision::decide($this->clerk, $f->id, ['decision' => 'task', 'seen' => $f->state]);
        $this->assertSame('saved', $done['code']);
        $t = Task::query()->findOrFail($done['task']->id);
        $log = DB::table('audits')->where('action', FindingDecision::AUDIT_DECIDED)->orderByDesc('id')->first();
        foreach ([$t->title . ' ' . $t->description, json_encode($log, JSON_UNESCAPED_UNICODE)] as $said) {
            $this->assertStringContainsString('SO-LOSS', (string) $said);
            foreach (['التكلفة', 'تكلفة', 'أقل'] as $word) $this->assertStringNotContainsString($word, (string) $said);
        }
    }

    public function test_other_company_and_feature_off(): void
    {
        $this->sold('LOSS', ['50', '1', '60']);
        $this->audit();
        $f = $this->finding('sold_below_cost');
        $this->assertNull(BooksFindings::one($this->reader([Company::create(['name_ar' => 'شركة أخرى'])->id], $this->matrix()), $f->id));
        $this->assertNull(BooksFindings::one($this->reader([$this->co->id], $this->matrix(['fin' => ['v' => 0]])), $f->id));
        $this->getJson(self::MOBILE . '/' . $f->id, $this->bearer($this->mobileLogin($this->clerk)['access_token']))->assertOk()->assertJsonPath('data.document.items.0.unit_cost', '60');
        CompanyFeatures::set($this->owner, AuditCatalogue::LEAKS, $this->co->id, false, 'تجربة');
        $this->assertNull(BooksFindings::one($this->clerk, $f->id));
        $this->assertNotContains('sold_below_cost', array_column(BooksFindings::checks(Books::for($this->clerk, $this->co->id)), 'key'));
        DB::table('books_checks')->delete();
        $this->audit();
        $this->assertSame(0, DB::table('books_checks')->whereIn('check_key', AuditCatalogue::withCost())->count());
        $this->assertGreaterThan(0, DB::table('books_checks')->count());
    }

    /** جوابُ «اسأل» المحفوظُ يُسحب ممّن حُجبت عنه التكلفةُ بعده */
    public function test_a_saved_answer_goes_with_the_right(): void
    {
        $this->sold('LOSS', ['50', '1', '60']);
        $this->audit();
        $tool = new BooksFindingsTool;
        $x = $tool->run($this->clerk, ['check' => 'sold_below_cost']);
        $this->assertStringContainsString('LOSS', json_encode($x->rows));
        $seen = ['companies' => [$this->co->id], 'names' => true, 'cash' => true, 'cost' => true, 'tax' => true];
        $this->assertTrue($tool->stillVisible($this->clerk, $seen));
        $this->assertFalse($tool->stillVisible($this->reader([$this->co->id], $this->matrix(), ['field_rules' => ['services' => ['cost' => 'hide']]]), $seen));
    }
}
