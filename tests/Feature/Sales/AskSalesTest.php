<?php

namespace Tests\Feature\Sales;

use App\Models\AskTurn;
use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\ScriptedGenerator;
use Tests\Feature\Metrics\MirrorFixture;

/** المساعدُ على الحساب الحقيقيّ: رقمُه رقمُ الشاشة، ومصدرُه معروضٌ مع جوابه */
class AskSalesTest extends AskReadyCase
{
    use MirrorFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-09-15 08:10', config('app.timezone')));
        $this->co = $this->alpha;
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->alpha->id, true, 'تجربة');
        $conn = OdooConnection::create(['name' => 'حساب', 'url' => 'https://odoo.example.test', 'db' => 'x', 'username' => 'r@example.test']);
        $this->src = OdooCompany::create(['connection_id' => $conn->id, 'odoo_id' => 1, 'name' => 'مصدر', 'currency_code' => 'KWD', 'company_id' => $this->alpha->id]);
        $this->synced($this->src);
        $this->product(11, 'كريم الشمس');
        // آخرُ ٣٠ يوماً: ١٦ آب ← ١٤ أيلول
        $this->order('2026-08-01', [[11, '1000']]);
        $this->order('2026-09-01', [[11, '600']]);
    }

    private function script(string $answer): ScriptedGenerator
    {
        $said = ['kind' => 'answer', 'answer' => $answer, 'sources' => [1]];

        return new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_sales_change', 'args' => []], $said, $said]);
    }

    public function test_the_tool_reads_the_same_calculation_as_the_screen(): void
    {
        $r = AskTools::run('hub_sales_change', [], $this->asker);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame(['600.000', '1000.000', '-400.000', '-40.00'], array_column($r['measured'], 'value'));
        $this->assertSame([], AskTools::run('hub_sales_change', ['company' => (string) $this->beta->name_ar], $this->asker)['measured']);
        $this->actingAs($this->asker)->get($r['measured'][0]['source'])->assertOk()->assertSee('600.000')->assertSee('1,000.000');
    }

    public function test_answer_shows_its_figures_and_the_saved_copy_keeps_no_amount_in_clear(): void
    {
        $r = AskPipeline::ask('ليش انخفضت المبيعات؟', $this->asker, $this->script('انخفضت 400 د.ك أي 40% إلى 600 د.ك [#1].'));
        $this->assertTrue($r['ok'], (string) $r['message']);
        $this->assertStringContainsString('600', (string) $r['answer']);

        $t = AskMemory::record($this->asker, null, 'ليش انخفضت المبيعات؟', $r);
        $raw = json_encode(AskTurn::query()->where('thread_id', $t->id)->sole()->sources, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('600.000', $raw);
        $this->assertStringNotContainsString('400.000', $raw);

        $this->actingAs($this->asker)->get(route('ask.index', ['thread' => $t->id]))->assertOk()
            ->assertSee('افتح الأرقام ومستنداتها')->assertDontSee('تابِعها بمهمّة');   // يقرأ ولا ينشئ مهامّ
        $f = AskMemory::turns($this->asker, $t)[0]['figures'];
        $this->assertSame(['sales', (string) $this->alpha->id], [$f[0]['screen']['name'], $f[0]['screen']['params']['company']]);

        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->alpha->id, false, 'إيقاف');
        $this->assertSame([], AskMemory::turns($this->asker->fresh(), $t)[0]['figures']);
    }

    public function test_by_customer_is_for_those_who_see_names_and_the_saved_answer_is_rechecked(): void
    {
        $this->customer(7, 'صيدليةُ الواحة');
        $r = AskPipeline::ask('أيُّ عميلٍ خفّض المبيعات؟', $this->asker, new ScriptedGenerator([
            ['kind' => 'tool', 'tool' => 'hub_sales_change', 'args' => ['by' => 'customer']], $said = ['kind' => 'answer', 'answer' => 'حمل النقصَ «صيدليةُ الواحة» بـ400 د.ك [#1].', 'sources' => [1]], $said]));
        $this->assertStringContainsString('الواحة', (string) $r['answer']);
        $t = AskMemory::record($this->asker, null, 'أيُّ عميلٍ خفّض المبيعات؟', $r);
        $turn = AskTurn::query()->where('thread_id', $t->id)->sole();
        $this->assertTrue(AskMemory::answerVisible($this->asker, $turn));
        $this->asker->role->forceFill(['matrix' => ['clients' => []] + (array) $this->asker->role->matrix])->save();
        $this->assertFalse(AskMemory::answerVisible($this->asker->fresh(), $turn), 'سُحبت رؤيةُ العملاء فالجوابُ الذي يسمّيهم يُحجب');

        $u = $this->scopedUser('nonames@ask.local', [(string) $this->alpha->id], ['fin']);
        $this->assertFalse(AskTools::run('hub_sales_change', ['by' => 'customer'], $u)['ok']);
        $this->assertStringNotContainsString('الواحة', json_encode(AskTools::run('hub_sales_change', [], $u), JSON_UNESCAPED_UNICODE));
    }
}
