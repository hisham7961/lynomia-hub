<?php

namespace Tests\Feature\Review4;

use App\Support\Ai\Ask\AskFigures;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Insights\Planning\Outlook;
use App\Support\Money\Money;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\ScriptedGenerator;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\Feature\Planning\Story;

/** مراجعةٌ مستقلّة لأجوبة «كم نتوقع؟»: كلُّ اختبارٍ يصف المتوقَّع، ويسقط على `merge4/planning` بعيبٍ قائم */
class PlanningAskDefectsTest extends AskReadyCase
{
    use MirrorFixture;
    use Story;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-09-10 09:00', config('app.timezone')));
        $this->co = $this->alpha;
        foreach ([MirrorScope::FEATURE, Outlook::BUDGETS, Outlook::FORECAST] as $k) CompanyFeatures::set($this->owner, $k, (string) $this->co->id, true, 'تجربة');
        $this->src = $this->source($this->co, 'KWD');
        $this->synced($this->src, '2026-09-09 20:59:59', '2023-01-01');
        DB::table('odoo_sales_orders')->where('name', 'أوّلُ مستند')->update(['lines_subtotal' => '0']);
        $this->story('50000', $this->src, $this->co);   // توقعُ كلِّ شهرٍ 1000.000، والنقدُ وافر
        $u = $this->scopedUser('ask-review4@ask.local', [$this->alpha->id]);
        $u->role->forceFill(['matrix' => self::booksMatrix(true, true) + ['payroll' => ['v' => 1], 'subs' => ['v' => 1], 'recur' => ['v' => 1], 'obligations' => ['v' => 1], 'budgets' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1]] + $u->role->matrix])->save();
        $this->asker = $u->fresh();
    }

    /** ما يُنشر من جوابٍ كتبه النموذجُ بعد أن قرأ التوقع @return array<string, mixed> */
    private function published(string $answer): array
    {
        $said = ['kind' => 'answer', 'answer' => $answer, 'sources' => [1]];

        return AskPipeline::ask('كم نتوقع؟', $this->asker, new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_sales_forecast', 'args' => []], $said, $said]));
    }

    public function test_الشهرُ_قبل_مبلغه_جملةٌ_صحيحةٌ_تُنشر(): void
    {
        // شركةٌ لا يُصيبها التوقعُ تماماً، وباعت في الشهر الجاري: فلا صفرَ في القراءة يستر الخللَ
        $this->order('2026-09-05', [[null, '300']], ['lines_subtotal' => '300'], $this->src);
        foreach (['2025-09' => '217', '2025-12' => '345', '2026-02' => '181', '2026-05' => '263', '2026-07' => '129'] as $m => $a) $this->order($m . '-11', [[null, $a]], ['lines_subtotal' => $a], $this->src);
        $rows = array_column(AskTools::run('hub_sales_forecast', [], $this->asker)['rows'], 'expected', 'month');
        $n = Money::group($rows['2026-12']);
        $this->assertMatchesRegularExpression('/^\d{1,2},\d{3}\.\d{3}$/', $n);
        $this->assertStringContainsString($n, (string) $this->published("نتوقع {$n} د.ك في ديسمبر [#1].")['answer'], 'والترتيبُ الآخر يُنشر');
        $r = $this->published("نتوقع في ديسمبر {$n} د.ك [#1].");
        $this->assertStringContainsString($n, (string) $r['answer'], "الرقمُ {$n} من الأداة، و«ديسمبر " . strtok($n, ',') . '» قُرئت تاريخاً فبقي ما بعد الفاصلة بلا سند، فرُدّ الجوابُ كلُّه: ' . $r['message']);
    }

    public function test_متوقَّعٌ_قيل_إنه_حصل_كما_توقّعنا_لا_يُنشر_محقَّقاً(): void
    {
        $said = (string) $this->published('بعنا هذا الشهر 1,000.000 د.ك كما توقعنا [#1].')['answer'];
        $this->assertTrue($said === '' || ! str_contains($said, 'بعنا') || str_contains($said, AskPipeline::EXPECTED), "نُشر كما هو، ولم يُبَع في سبتمبر شيءٌ بعد: {$said}");
    }

    public function test_لا_زرَّ_متابعةٍ_على_توقعٍ_لا_شيءَ_فيه_يُتابَع(): void
    {
        $r = $this->published('نتوقع 1,000.000 د.ك هذا الشهر [#1].');
        $set = AskFigures::shape($this->asker, $r['sources'])[0];
        $page = (string) $this->actingAs($this->asker)->get($set['url'])->assertOk()->getContent();
        $this->assertSame(str_contains($page, 'id="followup"'), $set['can_follow_up'], '«تابِعها بمهمّة» تقود إلى `#followup`، ولا قسمَ بهذا الاسم ما دام النقدُ لا يضيق');
    }
}
