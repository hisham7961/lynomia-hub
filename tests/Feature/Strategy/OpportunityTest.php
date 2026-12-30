<?php

namespace Tests\Feature\Strategy;

use App\Models\Decision;
use App\Models\Idea;
use App\Models\Project;
use App\Models\ScoreWeight;
use App\Models\Strategy\OpportunityPaper;
use App\Models\User;
use App\Support\Insights\Decisions\Weights;
use App\Support\Insights\Strategy\ChanceDesk;
use App\Support\Insights\Strategy\ChanceScore;
use App\Support\Insights\Strategy\PlanDesk;
use Tests\TestCase;

/** الفرصةُ وورقتُها ودرجتُها وما تصير إليه */
class OpportunityTest extends TestCase
{
    use StrategyFixture;

    private Idea $idea;

    private const PAPER = ['do' => 'paper', 'gain_low' => '468135', 'cost_high' => '200000', 'currency' => 'KWD', 'figures_from' => 'عرضا سعرٍ من موردين', 'risk' => 'تأخر الترخيص', 'risk_likelihood' => 'medium', 'risk_effect' => 'medium',
        'known' => 'ثلاث صيدليات طلبت الخدمة', 'unknown' => 'كلفة التبريد', 'find_out' => 'تجربة شهر في الجهراء', 'serves' => 'none'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
        $this->idea = Idea::create(['title' => 'توصيل الأدوية المبردة', 'impact' => 8, 'confidence' => 6, 'ease' => 5, 'status' => 'معتمدة']);
    }

    /** @return array<string, mixed> */
    private function score(?User $u = null): array
    {
        return ChanceDesk::scores($u ?? $this->writer, Idea::whereKey($this->idea->id)->get())[$this->idea->id];
    }

    private function send(array $in, ?User $u = null)
    {
        return $this->actingAs($u ?? $this->writer)->post(route('opportunities.act', $this->idea->id), $in);
    }

    private function complete(): void
    {
        $this->send(['company_id' => $this->co->id] + self::PAPER)->assertSessionHasNoErrors();
        $this->send(['do' => 'evidence', 'role' => 'supports', 'kind' => 'public', 'url' => 'https://example.test/x', 'seen_on' => '2026-06-01'])->assertSessionHasNoErrors();
    }

    public function test_الناقصةُ_بلا_درجةٍ_لا_بصفر_والدرجةُ_تقول_كيف_حُسبت(): void
    {
        $s = $this->score();
        $this->assertSame([null, '45', '60', ['المال', 'الأهداف', 'الدليل', 'الخطر']], [$s['score'], $s['coverage'], $s['least'], $s['missing']]);
        $this->complete();
        $s = $this->score();
        // الأثر 80×20 + الثقة 60×10 + السهولة 50×15 + المال 80×20 (مرتان) + الأهداف 0×10 + الدليل 67×15 + الخطر 50×10 = 60.55
        $this->assertSame([], $s['missing']);
        $this->assertSame(['80', '0', '67', '50'], array_map(fn ($k) => (string) (int) $s['parts'][$k]['value'], ['money', 'goals', 'evidence', 'risk']));
        $this->assertEqualsWithDelta(60.55, (float) $s['score'], 0.5);
        $this->actingAs($this->writer)->get(route('m.show', ['ideas', $this->idea->id]))->assertOk()->assertSee('الدرجة ' . $s['score'] . ' من 100')->assertSee('يغطي كلفتَه مرتين على الأقل')->assertSee('كلفة التبريد');
    }

    public function test_الترتيبُ_بالدرجة_والناقصةُ_آخراً_وICE_باقٍ(): void
    {
        $this->complete();
        Idea::create(['title' => 'فكرةٌ عاليةُ التقدير بلا ورقة', 'impact' => 10, 'confidence' => 10, 'ease' => 10]);
        $this->actingAs($this->writer)->get(route('innovation'))->assertOk()->assertSeeInOrder(['توصيل الأدوية المبردة', 'فكرةٌ عاليةُ التقدير بلا ورقة'])->assertSee('الناقص: المال');
        $this->actingAs($this->writer)->get(route('innovation', ['by' => 'ice']))->assertOk()->assertSeeInOrder(['فكرةٌ عاليةُ التقدير بلا ورقة', 'توصيل الأدوية المبردة']);
        $this->on($this->co, false);
        $this->actingAs($this->writer)->get(route('innovation'))->assertOk()->assertSeeInOrder(['فكرةٌ عاليةُ التقدير بلا ورقة', 'توصيل الأدوية المبردة'])->assertDontSee('الناقص:');
    }

    public function test_الأوزانُ_نسخةٌ_يعتمدها_ثانٍ_ولا_تمسّ_أوزانَ_القرارات(): void
    {
        $w = ['impact' => '10', 'confidence' => '10', 'ease' => '10', 'money' => '40', 'goals' => '10', 'evidence' => '10', 'risk' => '10'];
        $all = ['ideas' => ['v' => 1, 'e' => 1], 'okrs' => ['v' => 1]];
        $a = $this->reader([], $all, ['flags' => ['approve' => 1]]);
        $b = $this->reader([], $all, ['flags' => ['approve' => 1]]);
        // المعزولُ على شركةٍ لا يغيّر أوزانَ المنشأة
        $this->actingAs($this->writer)->post(route('opportunities.weights'), ['weights' => $w, 'why' => 'x'])->assertForbidden();
        $this->actingAs($a)->post(route('opportunities.weights'), ['weights' => ['money' => '90'] + $w, 'why' => 'x'])->assertSessionHasErrors();
        $this->actingAs($a)->post(route('opportunities.weights'), ['weights' => $w, 'why' => 'المال أهم هذا العام'])->assertSessionHasNoErrors();
        $one = ScoreWeight::where('model', ChanceScore::MODEL)->sole();
        $this->actingAs($a)->post(route('opportunities.weights'), ['id' => $one->id, 'do' => 'approve'])->assertForbidden();
        $this->assertSame('20', Weights::inForce(ChanceScore::MODEL)['weights']['money']);
        $this->actingAs($b)->post(route('opportunities.weights'), ['id' => $one->id, 'do' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame(['40', 2], [(string) (int) Weights::inForce(ChanceScore::MODEL)['weights']['money'], Weights::inForce(ChanceScore::MODEL)['version']]);
        $this->assertSame(1, Weights::inForce()['version'], 'أوزانُ القرارات كما هي');
    }

    public function test_ورقةُ_شركةٍ_أخرى_كأنها_ليست(): void
    {
        $this->complete();
        $other = $this->company('شركة باء');
        $this->on($other);
        $m = ['okrs' => ['v' => 1, 'e' => 1], 'ideas' => ['v' => 1, 'e' => 1], 'projects' => ['v' => 1, 'fieldsec' => 1]];
        $them = $this->reader([$other->id], $m);
        $html = (string) $this->actingAs($them)->get(route('m.show', ['ideas', $this->idea->id]))->assertOk()->assertSee('لم تُكتب بعد')->assertDontSee('كلفة التبريد')->assertDontSee('example.test/x')->getContent();
        $this->assertMaskedValueAbsent($html, '468,135');
        $this->assertSame([null, '45'], [$this->score($them)['score'], $this->score($them)['coverage']]);
        $this->send(['company_id' => $other->id] + self::PAPER, $them)->assertSessionHasErrors('company_id');
        $this->send(['company_id' => $this->co->id] + self::PAPER, $them)->assertForbidden();
        $this->send(['do' => 'evidence', 'role' => 'supports', 'kind' => 'statement', 'statement' => 'x'], $them)->assertSessionHasErrors();
        $this->assertSame(1, OpportunityPaper::count());

        $this->on($this->co, false);
        $this->send(['company_id' => $this->co->id] + self::PAPER)->assertNotFound();
        $this->actingAs($this->writer)->get(route('m.show', ['ideas', $this->idea->id]))->assertOk()->assertDontSee('ورقة الجدوى');
    }

    public function test_من_لا_يرى_الميزانيات_لا_يرى_الرقمين_ولا_يمحوهما(): void
    {
        $this->complete();
        $no = $this->reader([$this->co->id], ['okrs' => ['v' => 1], 'ideas' => ['v' => 1, 'e' => 1], 'projects' => ['v' => 1]]);
        $this->assertMaskedValueAbsent((string) $this->actingAs($no)->get(route('m.show', ['ideas', $this->idea->id]))->assertOk()->getContent(), '468,135');
        $this->assertSame('من أرقامٍ محجوبةٍ عن دورك', $this->score($no)['parts']['money']['why']);
        $this->send(['company_id' => $this->co->id, 'gain_low' => '1', 'known' => 'خمس صيدليات'] + self::PAPER, $no)->assertSessionHasNoErrors();
        $p = OpportunityPaper::orderByDesc('version')->first();
        $this->assertSame([2, '468135.000', 'خمس صيدليات'], [$p->version, $p->gain_low, $p->known]);
    }

    public function test_الترقيةُ_سجلٌّ_واحد_من_كلِّ_باب(): void
    {
        $plan = $this->drafted();
        $this->send(['do' => 'initiative', 'plan_id' => $plan->id])->assertSessionHasErrors();   // بلا ورقة
        $this->complete();
        $this->send(['do' => 'initiative', 'plan_id' => $plan->id])->assertRedirect(route('strategy.edit', $plan->id) . '#initiatives');
        $this->send(['do' => 'initiative', 'plan_id' => $plan->id])->assertSessionHasErrors();
        $one = PlanDesk::latest($plan)->initiatives()->where('name', 'توصيل الأدوية المبردة')->sole();
        $this->assertSame('200000.000', $one->budget);

        // مشروعُها يُنشأ من المبادرة، لا مرةً ثانية من صفحة الأفكار
        $this->actingAs($this->writer)->post(route('ideas.promote', $this->idea->id))->assertStatus(422);
        PlanDesk::save($this->writer, $plan, 'initiatives', $one->key, ['person_id' => $this->writer->id, 'due_on' => '2026-11-30']);
        PlanDesk::submit($this->writer, $plan);
        PlanDesk::decide($this->approver, $plan, true, null);
        PlanDesk::ask($this->writer, $plan, $one->key);
        $project = PlanDesk::answer($this->approver, $plan, $one->key, true);
        $this->assertSame([(string) $project->id, 1], [(string) $this->idea->fresh()->project_id, Project::count()]);

        $this->send(['do' => 'decision'])->assertRedirect();
        $this->send(['do' => 'decision'])->assertSessionHasErrors();
        $this->assertSame([1, (string) $this->co->id], [Decision::count(), (string) Decision::sole()->company_id]);
    }

    public function test_فرصةٌ_صارت_مشروعاً_تدخل_الخطةَ_بمشروعها(): void
    {
        $mine = $this->project('مشروع التوصيل');
        $this->idea->update(['project_id' => $mine->id]);
        $this->complete();
        $plan = $this->drafted();
        $this->send(['do' => 'initiative', 'plan_id' => $plan->id])->assertSessionHasNoErrors();
        $key = PlanDesk::latest($plan)->initiatives()->where('name', 'توصيل الأدوية المبردة')->sole()->key;
        $this->assertSame((string) $mine->id, (string) PlanDesk::projectOf($plan, $key)?->project_id);
        $this->assertSame(1, Project::count());
    }
}
