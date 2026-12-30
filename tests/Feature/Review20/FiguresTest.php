<?php

namespace Tests\Feature\Review20;

use App\Models\FinDocument;
use App\Models\KpiDef;
use App\Models\SavedView;
use App\Models\Task;
use App\Support\Finance\Currency;
use App\Support\Insights\KpiCentre;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** مراجعةٌ مستقلّة للدفعة ٢٠ — الأرقامُ وما يُقال عنها. كلُّ اختبارٍ هنا عيبٌ قائم، ويفشل حتى يُصلَح. */
class FiguresTest extends TestCase
{
    use MirrorFixture;

    protected function tearDown(): void
    {
        Currency::flush();
        parent::tearDown();
    }

    public function test_اول_يوم_في_الشهر_يقال_عن_مبيعات_الشهر_الماضي_انها_من_اول_الشهر(): void
    {
        $this->travelTo('2027-01-01 10:00:00');
        $this->bootMirror();
        $this->synced($this->src, '2027-01-01 06:00:00');
        $this->invoice('2026-12-15', '500', [[1, '500']]);

        $page = $this->actingAs($this->owner)->get(route('ceo'))->assertOk();
        $card = collect($page->viewData('sales')['rows'][0]['cards'])->firstWhere('metric', 'sales.invoiced');
        $this->assertSame(['500.000', '2026-12-01', '2026-12-31'], [$card['current'], $card['period']['from'], $card['period']['to']], 'التمهيد: الرقمُ رقمُ ديسمبر كلِّه');
        $this->assertSame(0.0, (float) $page->viewData('kpi')['netM'], 'التمهيد: و«صافي الشهر» في الصفحة نفسِها عن يناير');

        $this->assertFalse(str_contains($page->getContent(), 'المبيعات في أودو، من أول الشهر إلى أمس'), 'أوّلَ يناير تقول اللوحةُ عن مبيعات ديسمبر كلِّها إنها «من أول الشهر إلى أمس»، ولا تقول أيَّ فترة');
    }

    /** مؤشّرُ عددِ المهام، ومهمّتان لشركةٍ وواحدةٌ لأخرى */
    private function tasksKpi(): KpiDef
    {
        $this->seedCore();
        [$a, $b] = [\App\Models\Company::create(['name_ar' => 'شركة ألف']), \App\Models\Company::create(['name_ar' => 'شركة باء'])];
        foreach ([[$a, 'أولى'], [$a, 'ثانية'], [$b, 'ثالثة']] as [$co, $title]) Task::create(['title' => $title, 'status' => 'جديدة', 'company_id' => $co->id]);
        $this->a = $a->id;

        return KpiDef::create(['name' => 'عدد المهام', 'good' => 'down', 'formula' => ['a' => ['agg' => 'count', 'module' => 'tasks'], 'combine' => 'none']]);
    }

    private string $a = '';

    /** ما يعرضه المؤشّرُ، وعددُ ما يفتحه رابطُ مصدره */
    private function shownAndOpened(KpiDef $k, array $session = []): array
    {
        $page = $this->actingAs($this->owner)->withSession($session)->get(route('kpis.index'))->assertOk();
        $row = collect($page->viewData('rows'))->firstWhere('id', $k->id);
        $list = $this->withSession($session)->followingRedirects()->get($row['rule']['sources'][0]['url'])->assertOk();

        return [(int) $row['value'], $list->viewData('rows')->total()];
    }

    public function test_رابط_من_اين_جاء_الرقم_يفتح_عرض_القارئ_المحفوظ_لا_ما_عده_المؤشر(): void
    {
        $k = $this->tasksKpi();
        SavedView::create(['user_id' => $this->owner->id, 'module' => 'tasks', 'name' => 'مهمّتي', 'is_default' => true, 'query' => 'q=' . urlencode('أولى')]);

        [$shown, $opened] = $this->shownAndOpened($k);
        $this->assertSame($shown, $opened, "المؤشّر يقول {$shown}، والرابطُ الذي يقول «من أين جاء الرقم» يفتح {$opened}: من له عرضٌ افتراضيّ يُحوَّل إليه");
    }

    public function test_رابط_من_اين_جاء_الرقم_يفتح_الشركة_المختارة_والمؤشر_عد_الشركات_كلها(): void
    {
        $k = $this->tasksKpi();

        [$shown, $opened] = $this->shownAndOpened($k, ['hub.company' => $this->a]);
        $this->assertSame($shown, $opened, "المؤشّر يقول {$shown} على كلِّ الشركات بلا قولٍ إنه لا يُصفّى، والرابطُ يفتح {$opened} من الشركة المختارة");
    }

    public function test_اتجاه_مؤشر_يصل_دولارا_بدينار_وقاعدته_لم_تتغير(): void
    {
        $this->seedCore();
        $k = KpiDef::create(['name' => 'المستحقّ', 'unit' => 'د.ك', 'good' => 'down',
            'formula' => ['a' => ['agg' => 'sum', 'module' => 'fin', 'col' => 'total', 'st' => 'مرسلة'], 'combine' => 'none']]);
        $this->travelTo('2026-06-20 23:00:00');
        $usd = FinDocument::create(['doc_no' => 'U1', 'kind' => 'فاتورة مبيعات', 'total' => 1000, 'paid' => 0, 'state' => 'مرسلة', 'date' => '2026-06-01', 'currency' => 'دولار']);
        KpiCentre::snapshot();
        $this->travelTo('2026-06-21 23:00:00');
        $usd->update(['paid' => 1000, 'state' => 'مدفوعة']);
        FinDocument::create(['doc_no' => 'K1', 'kind' => 'فاتورة مبيعات', 'total' => 900, 'paid' => 0, 'state' => 'مرسلة', 'date' => '2026-06-21', 'currency' => 'د.ك']);
        KpiCentre::snapshot();

        $row = collect(KpiCentre::rows($this->owner))->firstWhere('id', $k->id);
        $this->assertSame(['900.000 د.ك', 1], [$row['shown'], $row['rule']['version']], 'التمهيد');
        $this->assertNull($row['trend']['delta'], 'يقول الاتجاهُ إن المستحقّ نزل ' . abs((float) $row['trend']['delta']) . ' د.ك: طرح ٩٠٠ ديناراً من ألف دولار، والدينارُ ثلاثةُ أضعاف الدولار');
    }
}
