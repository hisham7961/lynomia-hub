<?php

namespace Tests\Feature\Review20;

use App\Models\Project;
use App\Models\ScoreWeight;
use App\Models\User;
use App\Support\Insights\Decisions\Weights;
use App\Support\Insights\Strategy\ChanceScore;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanPrint;
use App\Support\Platform\TwoPeople;
use Tests\Feature\Strategy\StrategyFixture;
use Tests\TestCase;

/**
 * مراجعةٌ مستقلّة للدفعة ٢٠ — من يعتمد. كلُّ اختبارٍ هنا عيبٌ قائم، ويفشل حتى يُصلَح.
 *
 * العقد (CONTRACT «الوصول: المعاني» 2): «شخصان لا حسابان. `TwoPeople` وحده يحكم. من وضع كلمة مرور غيره لا يعتمد طلبه،
 * ولا العكس». والبابان اللذان يعتمدان الخطةَ وأوزانَها لا يسألانه.
 */
class SecondPersonOnPlansTest extends TestCase
{
    use StrategyFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
    }

    /** المعتمِدُ وضع كلمةَ مرور الكاتب ولم يبدّلها صاحبُها */
    private function knows(User $approver, User $writer): void
    {
        $writer->forceFill(['password_set_by' => $approver->id])->saveQuietly();
        $this->assertSame('you_set_their_password', TwoPeople::oneOf($approver->refresh(), [(string) $writer->id]));
    }

    public function test_من_وضع_كلمة_مرور_كاتب_الخطة_يعتمد_خطته(): void
    {
        $p = $this->drafted();
        PlanDesk::submit($this->writer, $p);
        $this->knows($this->approver, $this->writer);

        $this->actingAs($this->approver)->post(route('strategy.act', $p->id), ['do' => 'approve', 'seen' => PlanPrint::of(PlanDesk::latest($p))]);
        $this->assertSame('draft', $p->refresh()->state, 'اعتمد الخطةَ من يدخل باسم كاتبها');
    }

    public function test_من_وضع_كلمة_مرور_طالب_مشروع_المبادرة_ينشئه_له(): void
    {
        $p = $this->approved();
        PlanDesk::ask($this->writer, $p, $key = $this->initiativeKey($p));
        $this->knows($this->approver, $this->writer);

        $this->actingAs($this->approver)->post(route('strategy.act', $p->id), ['do' => 'project_yes', 'key' => $key]);
        $this->assertSame(0, Project::where('name', 'فتح فرع الجهراء')->count(), 'اعتمد المشروعَ من يدخل باسم طالبه');
    }

    public function test_من_وضع_كلمة_مرور_مقترح_الاوزان_يعتمدها(): void
    {
        $all = ['decisions' => ['v' => 1, 'e' => 1], 'ideas' => ['v' => 1, 'e' => 1]];
        foreach ([[Weights::MODEL, 'decisions.weights'], [ChanceScore::MODEL, 'opportunities.weights']] as [$model, $route]) {
            [$one, $two] = [$this->reader([], $all, ['flags' => ['approve' => 1]]), $this->reader([], $all, ['flags' => ['approve' => 1]])];
            $w = Weights::propose($one, Weights::MODELS[$model][0], 'تجربة', $model);
            $this->knows($two, $one);

            $this->identityConfirmed()->actingAs($two)->post(route($route), ['id' => $w->id, 'do' => 'approve']);
            $this->assertSame('proposed', ScoreWeight::whereKey($w->id)->value('state'), 'اعتمد الأوزانَ من يدخل باسم مقترحها: ' . $model);
        }
    }
}
