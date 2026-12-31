<?php

namespace Tests\Feature\Strategy;

use App\Models\Decision;
use App\Models\Idea;
use App\Models\Policy;
use App\Models\Project;
use App\Models\ScoreWeight;
use App\Models\User;
use App\Support\Insights\Decisions\Weights;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyScreen;
use App\Support\Insights\Duties\Written;
use App\Support\Insights\Strategy\ChanceScore;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanPrint;
use App\Support\Platform\CompanyFeatures;
use Tests\TestCase;

/**
 * الخطةُ ومشروعُ المبادرة والأوزانُ ونسخُ الإجراءات: يعتمدها شخصٌ ثانٍ لا حسابٌ ثانٍ (`TwoPeople`). ومن لا يعتمدها
 * يُقال له لماذا مكانَ الزرّ، ولا يُسأل عن هويّته، ويبقى له أن يعيدها أو يرفضها.
 */
class SecondPersonHereTest extends TestCase
{
    use StrategyFixture;

    private const SAYS = 'فلا تُعدّان شخصين';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
    }

    /** ثالثٌ وضع كلمتَيهما */
    private function oneHand(User $x, User $y): void
    {
        foreach ([$x, $y] as $u) $u->forceFill(['password_set_by' => $this->owner->id])->saveQuietly();
    }

    private function ownWord(User $u): void
    {
        $u->forceFill(['password_set_by' => null])->saveQuietly();
    }

    /** بلا تأكيد هويّة: من لا يعتمد يُقال له ذلك أوّلاً */
    private function unconfirmed(): void
    {
        session()->forget('stepup.ok_until');
        $this->flushSession();
    }

    public function test_a_plan(): void
    {
        $p = $this->drafted();
        PlanDesk::submit($this->writer, $p);
        $this->oneHand($this->approver, $this->writer);
        $yes = ['do' => 'approve', 'seen' => PlanPrint::of(PlanDesk::latest($p))];

        foreach (['', '?version=1'] as $q) $this->actingAs($this->approver)->get(route('strategy.show', $p->id) . $q)->assertOk()->assertSee(self::SAYS)->assertDontSee('value="approve"', false)->assertSee('value="return"', false);
        $this->unconfirmed();
        $this->post(route('strategy.act', $p->id), $yes)->assertForbidden()->assertSee(self::SAYS);
        $this->assertSame('draft', $p->refresh()->state);
        // والمالكُ يعتمدها، ويعيدها للتعديل من لا يعتمدها
        $this->post(route('strategy.act', $p->id), ['do' => 'return', 'note' => 'أكمل الأهداف'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('draft', PlanDesk::latest($p)->state);

        PlanDesk::submit($this->writer, $p);
        $this->ownWord($this->writer);
        $this->identityConfirmed()->get(route('strategy.show', $p->id))->assertDontSee(self::SAYS)->assertSee('value="approve"', false);
        $this->post(route('strategy.act', $p->id), ['seen' => PlanPrint::of(PlanDesk::latest($p))] + $yes)->assertSessionHasNoErrors();
        $this->assertSame('in_force', $p->refresh()->state);
    }

    public function test_who_wrote_part_of_it_counts_and_the_owner_may(): void
    {
        $p = $this->drafted();
        $v = PlanDesk::latest($p);
        $v->update(['writers' => [...(array) $v->writers, (string) $this->owner->id]]);
        PlanDesk::submit($this->writer, $p);
        $this->approver->forceFill(['password_set_by' => $this->owner->id])->saveQuietly();   // كاتبٌ غيرُ من أرسلها
        $this->identityConfirmed()->actingAs($this->approver)->post(route('strategy.act', $p->id), ['do' => 'approve', 'seen' => PlanPrint::of(PlanDesk::latest($p))])->assertForbidden();
        $this->oneHand($this->writer, $this->writer);
        $this->actingAs($this->owner)->post(route('strategy.act', $p->id), ['do' => 'approve', 'seen' => PlanPrint::of(PlanDesk::latest($p))])->assertSessionHasNoErrors();
        $this->assertSame('in_force', $p->refresh()->state);
    }

    public function test_the_project_of_an_initiative(): void
    {
        $p = $this->approved();
        PlanDesk::ask($this->writer, $p, $key = $this->initiativeKey($p));
        $this->oneHand($this->approver, $this->writer);

        $this->actingAs($this->approver)->get(route('strategy.show', $p->id))->assertOk()->assertSee(self::SAYS)->assertDontSee('value="project_yes"', false)->assertSee('value="project_no"', false);
        $this->unconfirmed();
        $this->post(route('strategy.act', $p->id), ['do' => 'project_yes', 'key' => $key])->assertForbidden()->assertSee(self::SAYS);
        $this->post(route('strategy.act', $p->id), ['do' => 'project_no', 'key' => $key, 'note' => 'ليس الآن'])->assertSessionHasNoErrors();
        $this->assertSame('refused', PlanDesk::projectOf($p, $key)?->state);

        PlanDesk::ask($this->writer, $p, $key);
        $this->ownWord($this->approver);
        $this->identityConfirmed()->actingAs($this->approver->fresh())->post(route('strategy.act', $p->id), ['do' => 'project_yes', 'key' => $key])->assertSessionHasNoErrors();
        $this->assertSame(1, Project::where('name', 'فتح فرع الجهراء')->count());
    }

    /** لا استثناءَ للمالك في الأوزان: من اقترح لا يعتمد ولو كان المالك، ومن يدخل حسابَ من اقترح كذلك */
    public function test_the_weights_even_for_the_owner(): void
    {
        $all = ['decisions' => ['v' => 1, 'e' => 1], 'ideas' => ['v' => 1, 'e' => 1], 'okrs' => ['v' => 1]];
        Idea::create(['title' => 'توصيل إلى الجهراء', 'company_id' => $this->co->id, 'status' => 'جديدة']);
        $d = Decision::create(['title' => 'مستودعٌ ثان', 'company_id' => $this->co->id, 'status' => 'لم يبدأ']);
        $pages = [Weights::MODEL => "/m/decisions/{$d->id}", ChanceScore::MODEL => route('innovation')];
        foreach ([Weights::MODEL => 'decisions.weights', ChanceScore::MODEL => 'opportunities.weights'] as $model => $route) {
            $one = $this->reader([], $all, ['flags' => ['approve' => 1]]);
            $w = Weights::propose($one, Weights::MODELS[$model][0], 'تجربة', $model);
            $one->forceFill(['password_set_by' => $this->owner->id])->saveQuietly();
            $this->unconfirmed();
            $this->actingAs($this->owner)->post(route($route), ['id' => $w->id, 'do' => 'approve'])->assertForbidden()->assertSee(self::SAYS);
            $this->get($pages[$model])->assertOk()->assertSee(self::SAYS)->assertDontSee('name="do" value="approve"', false)->assertSee('name="do" value="refuse"', false);
            $this->post(route($route), ['id' => $w->id, 'do' => 'refuse'])->assertSessionHasNoErrors();
            $this->assertSame('refused', ScoreWeight::whereKey($w->id)->value('state'));

            // وفتحُ المالك حسابَه لا يجعله إيّاه، حيث تُطلب القاعدةُ الأشدّ
            $w = Weights::propose($one, Weights::MODELS[$model][0], 'تجربة', $model);
            $one->forceFill(['password_set_by' => null, 'made_by' => $this->owner->id])->saveQuietly();
            $this->hubSetting('approval.makers_apart', '1');
            $this->identityConfirmed()->post(route($route), ['id' => $w->id, 'do' => 'approve'])->assertSessionHasNoErrors();
            $this->assertSame('in_force', ScoreWeight::whereKey($w->id)->value('state'));
        }
    }

    public function test_a_written_version(): void
    {
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, (string) $this->co->id, true, 'تجربة');
        $m = ['policies' => ['v' => 1, 'a' => 1, 'e' => 1, 'approve' => 1], 'compliance' => ['v' => 1]];
        [$writer, $second] = [$this->reader([$this->co->id], $m), $this->reader([$this->co->id], $m)];
        $p = Policy::create(['title' => 'إقفال الشهر', 'cat' => Written::PROCEDURE, 'status' => 'مسودة', 'company_id' => $this->co->id]);
        Written::write($writer, $p, ['body' => 'الخطوة الأولى']);
        $v = Written::send($writer, $p);
        $this->oneHand($writer, $second);

        $to = route('compliance.written', $p->id);
        $this->actingAs($second)->get("/m/policies/{$p->id}")->assertOk()->assertSee(self::SAYS)->assertDontSee('value="approve"', false)->assertSee('value="return"', false);
        $this->unconfirmed();
        $this->post($to, ['do' => 'approve', 'seen' => $v->seen()])->assertForbidden()->assertSee(self::SAYS);
        $waits = fn (User $u) => (new \ReflectionMethod(DutyScreen::class, 'waiting'))->invoke(null, $u, (string) $this->co->id);
        $this->assertSame([0, 1], [count($waits($second)), count($waits($this->owner))]);
        $this->post($to, ['do' => 'return', 'why' => 'أكمل الخطوات'])->assertSessionHasNoErrors();
        $this->assertSame('draft', $v->refresh()->state);

        Written::send($writer, $p);
        $this->ownWord($second);
        $this->identityConfirmed()->actingAs($second->fresh())->post($to, ['do' => 'approve', 'seen' => $v->refresh()->seen()])->assertSessionHasNoErrors();
        $this->assertSame('in_force', $v->refresh()->state);
    }
}
