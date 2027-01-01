<?php

namespace Tests\Feature\Strategy;

use App\Models\Idea;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Insights\Strategy\ChanceDesk;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PointEvidence;
use Tests\Feature\AskHub\AskReadyCase;

/** «أيُّ الفرص أولى؟» و«ما نقاطُ ضعفنا؟»: ما في الصفحة نفسِها، بحقِّ السائل، ولا بندَ من عند النموذج */
class ChancesAskTest extends AskReadyCase
{
    use AsksOfSections, StrategyFixture {
        AsksOfSections::seedCore insteadof StrategyFixture;
    }

    private const MODULES = ['okrs', 'ideas', 'projects', 'issues'];

    private const PAPER = ['gain_low' => '468135', 'cost_high' => '200000', 'currency' => 'KWD', 'figures_from' => 'عرضا سعرٍ', 'risk' => 'تأخر الترخيص', 'risk_likelihood' => 'medium', 'risk_effect' => 'medium', 'known' => 'ثلاث صيدليات طلبتها', 'unknown' => 'كلفة التبريد', 'find_out' => null, 'serves' => 'none', 'objective_id' => null, 'months' => null];

    private Idea $idea;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
        $this->idea = Idea::create(['title' => 'توصيل الأدوية المبردة', 'impact' => 8, 'confidence' => 6, 'ease' => 5, 'status' => 'معتمدة']);
        Idea::create(['title' => 'فكرةٌ بلا ورقة', 'impact' => 9, 'status' => 'جديدة']);
        Idea::create(['title' => 'فكرةٌ رُفضت', 'impact' => 9, 'status' => 'مرفوضة']);
        ChanceDesk::write($this->writer, (string) $this->idea->id, (string) $this->co->id, self::PAPER);
        Evidence::attach($this->writer, 'ideas', $this->idea, ['role' => 'supports', 'kind' => 'public', 'url' => 'https://example.test/x', 'seen_on' => '2026-06-01'], (string) $this->co->id);
    }

    /** يرى المبالغَ أيضاً */
    private function rich(): User
    {
        return $this->reader([$this->co->id], ['projects' => ['v' => 1, 'fieldsec' => 1]] + array_fill_keys(self::MODULES, ['v' => 1]), ['flags' => [AskPolicy::FLAG => 1]]);
    }

    public function test_الفرصُ_بدرجتها_في_صفحتها_والناقصةُ_بلا_رقم(): void
    {
        $u = $this->rich();
        $r = $this->reads('hub_opportunities', $u);
        $this->assertSame(['توصيل الأدوية المبردة', 'فكرةٌ بلا ورقة'], array_column($r['rows'], 'opportunity'));
        [$a, $b] = $r['rows'];
        $this->assertSame(ChanceDesk::scores($u, collect([$this->idea]))[$this->idea->id]['score'], $a['score']);
        $this->assertStringContainsString('468,135', $a['gain_low']);
        $this->assertStringContainsString('كيف نعرف ما لا نعرفه؟', $a['open_questions']);
        $this->assertNull($b['score']);
        $this->assertStringContainsString('المال', $b['missing']);
        $this->assertSame(['فرصٌ لها درجة' => '1', 'فرصٌ لا يكفي ما نعرفه عنها' => '1'], self::figures($r));
        $say = fn (string $x) => (string) ($this->says('hub_opportunities', $u, $x)['answer'] ?? '');
        $this->assertStringNotContainsString('731', $say('ستدرّ 731 ألف دينار.'));
    }

    public function test_المالُ_المحجوب_وورقةُ_شركةٍ_أخرى_لا_يُقالان(): void
    {
        $u = $this->asks(self::MODULES);
        $raw = self::raw($this->reads('hub_opportunities', $u));
        $this->assertStringContainsString('محجوبةٌ', $raw);
        foreach (['468', '200,000'] as $no) $this->assertStringNotContainsString($no, $raw);

        $far = $this->company('شركة باء');
        $this->on($far);
        $r = $this->reads('hub_opportunities', $this->asks(self::MODULES, [$far->id]));
        foreach (['468', 'تأخر الترخيص', 'كلفة التبريد', 'عرضا سعرٍ'] as $no) $this->assertStringNotContainsString($no, self::raw($r), $no);
        $this->assertStringNotContainsString('الدليل', (string) json_encode(array_column($r['rows'], 'paper')));
        $this->assertFalse($this->offers('hub_opportunities', $this->asks(['okrs'])), 'لا يقرأ الأفكار');
    }

    public function test_جوابُ_الفرص_يسقط_بسقوط_حقّه(): void
    {
        $u = $this->rich();
        $old = $this->saved($u, $this->says('hub_opportunities', $u, 'فرصةٌ واحدة لها درجة.'));
        $this->assertTrue($this->kept($u, $old));
        $this->hides($u, 'projects', 'budget');
        $this->assertFalse($this->kept($u, $old), 'حُجب المال');
        $u->role->update(['field_rules' => []]);
        $this->assertTrue($this->kept($u, $old));
        $this->on($this->co, false);
        $this->assertFalse($this->kept($u, $old), 'أُطفئت القدرة');
    }

    private function analysed(): \App\Models\Strategy\Plan
    {
        $p = $this->drafted();
        PlanDesk::save($this->writer, $p, 'points', null, ['kind' => 'forces', 'place' => 'buyers', 'text' => 'ثلاثةُ عملاءَ يحملون أكثرَ البيع']);
        $key = PlanDesk::latest($p)->points()->where('kind', 'forces')->value('key');
        Evidence::attach($this->writer, PointEvidence::MODULE, PointEvidence::record((string) $key), ['role' => 'supports', 'kind' => 'record', 'link' => route('m.show', ['okrs', $this->goal->id])], (string) $this->co->id);

        return $p;
    }

    public function test_التحليلُ_بدليله_والرأيُ_يُقال_رأياً(): void
    {
        $this->analysed();
        $u = $this->asks(self::MODULES);
        $r = $this->reads('hub_plan_analysis', $u);
        $this->assertSame([['داخل الشركة وحولها', 'قوة', 'بلا دليل'], ['قوى السوق الخمس', 'قوة العملاء', 'بدليل']], array_map(fn ($x) => [$x['analysis'], $x['place'], $x['standing']], $r['rows']));
        $this->assertStringContainsString('الوصول إلى مئة عميل', $r['rows'][1]['evidence']);
        $this->assertStringContainsString('مسودةٌ لم تُعتمد', $r['note']);
        $this->assertContains('okrs:' . $this->goal->id, $r['refs']);
        $this->assertCount(1, $this->reads('hub_plan_analysis', $u, ['kind' => 'forces'])['rows']);
        $this->assertSame([], $this->reads('hub_plan_analysis', $u, ['kind' => 'pestle'])['rows']);
    }

    public function test_دليلٌ_لا_يقرؤه_لا_يُسمّى_وجوابُه_يسقط_بحذف_الحقّ(): void
    {
        $this->analysed();
        $u = $this->asks(self::MODULES);
        $old = $this->saved($u, $this->says('hub_plan_analysis', $u, 'بندٌ واحدٌ بدليل.'));
        $this->assertTrue($this->kept($u, $old));
        $this->hides($u, 'okrs', 'title');
        $this->assertFalse($this->kept($u, $old));
        $this->assertStringNotContainsString('الوصول إلى مئة عميل', self::raw($this->reads('hub_plan_analysis', User::findOrFail($u->id))));
        $far = $this->company('شركة باء');
        $this->on($far);
        $this->assertFalse(AskTools::run('hub_plan_analysis', [], $this->asks(self::MODULES, [$far->id]))['ok']);
        $this->assertFalse($this->offers('hub_plan_analysis', $this->asks(['ideas'])));
    }

    public function test_قوى_السوق_تُكتب_في_صفحة_الخطة_وتُقرأ(): void
    {
        $p = $this->drafted();
        $this->actingAs($this->writer)->get(route('strategy.edit', $p->id))->assertOk()->assertSee('قوى السوق الخمس')->assertSee('بدائل');
        $this->post(route('strategy.act', $p->id), ['do' => 'points', 'kind' => 'forces', 'place' => 'substitutes', 'text' => 'المستشفى يصرف بنفسه'])->assertSessionHasNoErrors();
        $this->post(route('strategy.act', $p->id), ['do' => 'points', 'kind' => 'forces', 'place' => 'strength', 'text' => 'x'])->assertSessionHasErrors('place');
        $this->get(route('strategy.show', $p->id))->assertOk()->assertSee('قوى السوق الخمس')->assertSee('المستشفى يصرف بنفسه')->assertSee('بلا دليل');
    }
}
