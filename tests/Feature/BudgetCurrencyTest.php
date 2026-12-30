<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\FinDocument;
use App\Support\Finance\Currency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * **فعليُّ الميزانيةِ بعملتِها وحدَها.** كان يجمع ألفَ دولارٍ وخمسَمئةِ دينارٍ «١٥٠٠ د.ك»،
 * ويُطلق تنبيهَ الحدِّ على ذلك الرقم.
 */
class BudgetCurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Currency::flush();
    }

    protected function tearDown(): void
    {
        Currency::flush();
        parent::tearDown();
    }

    private function expense(float $total, ?string $currency, array $extra = []): void
    {
        FinDocument::create($extra + ['doc_no' => 'BC-' . strtoupper(substr(uniqid(), -7)), 'kind' => 'مصروف', 'date' => now()->toDateString(),
            'total' => $total, 'state' => 'مدفوعة', 'cat' => 'تطوير', 'currency' => $currency]);
    }

    private function budget(array $extra = []): Budget
    {
        return Budget::create($extra + ['name' => 'ميزانية التطوير', 'scope' => 'شركة', 'cat' => 'تطوير', 'amount' => 1000,
            'currency' => 'د.ك', 'alert_pct' => 50, 'status' => 'نشطة']);
    }

    private function rate(string $from, string $to, float $rate, string $asOf): void
    {
        DB::table('currency_rates')->insert(['id' => (string) Str::uuid(), 'from_cur' => $from, 'to_cur' => $to, 'rate' => $rate,
            'as_of' => $asOf, 'source' => 'اختبار', 'created_at' => now(), 'updated_at' => now()]);
        Currency::flush();
    }

    public function test_ما_بعملةٍ_أخرى_يُعاد_منفصلاً_ولا_يُجمَع(): void
    {
        $this->seedCore();
        $this->expense(100.125, 'د.ك');
        $this->expense(200, null);           // الفارغُ عملةُ النظام — كسائر التقارير
        $this->expense(50, 'KWD');           // والدينارُ باسمِه العالميّ دينار
        $this->expense(700, 'دولار');
        $this->expense(80, 'USD');
        $this->expense(9, 'يورو');

        $ba = hub_budget_actual($this->budget());
        $this->assertSame(350.125, $ba['spent']);
        $this->assertSame(35, $ba['pct']);
        $this->assertSame(649.875, $ba['remain']);
        $this->assertFalse($ba['converted']);
        $this->assertCount(2, $ba['other']);
        $this->assertSame(780.0, $ba['other']['دولار']);
        $this->assertSame(9.0, $ba['other']['يورو']);
    }

    public function test_ميزانيةٌ_بالدولار_تجمع_الدولارَ_وحدَه(): void
    {
        $this->seedCore();
        $this->expense(300, 'دولار');
        $this->expense(500, null);
        $ba = hub_budget_actual($this->budget(['currency' => 'دولار']));
        $this->assertSame([300.0, 30, 'دولار'], [$ba['spent'], $ba['pct'], $ba['currency']]);
        $this->assertSame(500.0, $ba['other']['د.ك']);
    }

    public function test_الشاشتان_تقولان_ما_خرج_من_الحساب(): void
    {
        $this->seedCore();
        $this->expense(100, 'د.ك');
        $this->expense(900, 'دولار');
        $b = $this->budget();
        $this->actingAs($this->owner)->get('/m/budgets/' . $b->id)->assertOk()
            ->assertSee('10٪')->assertSee('خارج الحساب 900.00 دولار');
        $this->actingAs($this->owner)->get('/m/budgets')->assertOk()->assertSee('خارج الحساب 900.00 دولار');
    }

    /**
     * كان يؤكّد أنّ لا إشعارَ أصلاً حين يكون في الصرف ما لا سعرَ لعملته. والمراجعةُ المستقلّة أثبتت أنّ ذلك صمتٌ على
     * ميزانيةٍ قد تكون تجاوزت: ٩٠٠ دولارٍ بلا سعر. فالآن إشعارٌ يقول «لا يُعرف كم بلغت»، بنوعٍ لا يحجب تنبيهَ الحدّ بعده.
     */
    public function test_لا_تنبيهَ_على_مجموعٍ_مخلوط_وتنبيهٌ_حين_تبلغه_عملتُها(): void
    {
        $this->seedCore();
        $this->expense(100, 'د.ك');
        $this->expense(900, 'دولار');
        $b = $this->budget();
        $hit = fn () => DB::table('notifications_hub')->where('kind', 'budget:' . $b->id);
        $blind = fn () => DB::table('notifications_hub')->where('kind', 'budget:' . $b->id . ':rate');
        $this->artisan('hub:automation')->assertExitCode(0);
        $this->assertSame(0, $hit()->count(), 'أُطلق إنذارٌ على دينارٍ ودولارٍ مجموعَين');
        $this->assertStringContainsString('لا يُعرف كم بلغت: المحسوب 10٪', (string) $blind()->orderBy('id')->value('text'));
        $n = $blind()->count();
        $this->artisan('hub:automation')->assertExitCode(0);
        $this->assertSame($n, $blind()->count(), 'مرّةٌ في الشهر لا كلَّ ليلة');

        $this->expense(400, 'د.ك');
        $this->artisan('hub:automation')->assertExitCode(0);
        $text = (string) $hit()->orderBy('id')->value('text');
        $this->assertStringContainsString('50٪', $text);
        // قرارُ F-001: الدينارُ ثلاثُ خاناتٍ في التنبيه كما في الشاشة والمستند (كان بخانتين هنا وحدَه)
        $this->assertStringContainsString('500.000 من 1,000.000 د.ك', $text);
        $this->assertStringContainsString('خارج الحساب 900.00 دولار', $text);
    }

    /**
     * كان آخرُه يؤكّد أنّ عشرةَ يوروهاتٍ بلا سعرٍ تُخرج من الحساب ألفَ دولارٍ لها سعر (من ٤٠٪ إلى ١٠٪). والمراجعةُ
     * المستقلّة أثبتت أنّ ذلك يُسكت تنبيهاً بلغ حدَّه، فالآن يُحوَّل ما له سعر ويُعلَن الباقي خارج الحساب.
     */
    public function test_ما_له_سعرٌ_يُحوَّل_ويُعلَن_وما_لا_سعرَ_له_يبقى_خارج_الحساب_وحدَه(): void
    {
        $this->seedCore();
        $this->rate('USD', 'KWD', 0.3, now()->subYear()->toDateString());   // سُجِّل بالاسمين العالميَّين
        $this->expense(100, 'د.ك');
        $this->expense(1000, 'دولار');
        $b = $this->budget();
        $ba = hub_budget_actual($b);
        $this->assertSame([400.0, 40, true], [$ba['spent'], $ba['pct'], $ba['converted']]);
        $this->actingAs($this->owner)->get('/m/budgets/' . $b->id)->assertOk()->assertSee('محوَّلٌ إلى د.ك');

        $this->expense(10, 'يورو');          // بلا سعر
        $ba = hub_budget_actual($b);
        $this->assertSame([400.0, 40, true], [$ba['spent'], $ba['pct'], $ba['converted']]);
        $this->assertSame([['دولار' => 1000.0], ['يورو' => 10.0]], [$ba['in'], $ba['other']]);
        $this->actingAs($this->owner)->get('/m/budgets/' . $b->id)->assertOk()->assertSee('محوَّلٌ إلى د.ك')->assertSee('10.00 يورو');
    }
}
