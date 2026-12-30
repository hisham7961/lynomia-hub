<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Decision;
use App\Models\DecisionRound;
use App\Models\EvidenceLink;
use App\Models\Project;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Support\Insights\CeoBoard;
use App\Support\Insights\Decisions\Criteria;
use App\Support\Insights\Decisions\DecisionCase;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Insights\Decisions\Weights;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Strategy/{Board/ADecisionLivesTest,Evidence/EvidenceDeskTest,
 * Evidence/EvidenceAnswerTest,Scoring/ChangeOfWeightsTest}.php، مكتوبةً على سجلّات Hub وصلاحياته.
 */
class DecisionCaseTest extends TestCase
{
    private Decision $d;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-05-10 09:00:00');
        $this->seedCore();
        $this->d = Decision::create(['title' => 'افتتاح فرع', 'reason' => 'الطلب يزيد', 'exec_id' => $this->employee->id, 'owner_id' => $this->owner->id]);
        $this->actingAs($this->owner)->identityConfirmed();
    }

    private function do(array $in, ?Decision $d = null)
    {
        return $this->post(route('decisions.case', ($d ?? $this->d)->id), $in);
    }

    private function round(): DecisionRound
    {
        return DecisionCase::current($this->d->id);
    }

    private function ready(): string
    {
        $this->do(['do' => 'option', 'name' => 'فرع في الشمال', 'gain' => '900.125', 'worst' => '10', 'cash_need' => '100', 'law' => 'clear',
            'goals' => 'serves', 'ability' => 'enough', 'reaction' => 'none', 'risk' => 'تأخر الترخيص', 'risk_likelihood' => 'low', 'risk_effect' => 'low'])->assertSessionHasNoErrors();
        $option = $this->round()->options->last()->id;
        $this->do(['do' => 'plan', 'cash_available' => '1000', 'measure' => 'الإيراد الشهري', 'measure_unit' => 'د.ك', 'before_value' => '100',
            'expected_value' => '200.500', 'higher_is_better' => '1', 'tolerance' => '10', 'review_on' => '2026-08-01'])->assertSessionHasNoErrors();
        $this->do(['do' => 'choose', 'option' => $option, 'why' => 'أقرب إلى العملاء'])->assertSessionHasNoErrors();

        return $option;
    }

    private function agreed(): string
    {
        $option = $this->ready();
        $this->do(['do' => 'agree'])->assertSessionHasNoErrors();
        $this->assertSame('agreed', $this->round()->state);

        return $option;
    }

    /* ── من المسودة إلى النتيجة ── */

    public function test_doing_nothing_is_always_among_the_options_and_cannot_be_taken_out(): void
    {
        $this->do(['do' => 'option', 'name' => 'فرع في الشمال']);
        $options = $this->round()->options;
        $this->assertSame([DecisionCase::NOTHING, 'فرع في الشمال'], $options->pluck('name')->all());

        $this->do(['do' => 'drop', 'option' => $options[0]->id])->assertStatus(422);
        foreach (range(1, 4) as $i) $this->do(['do' => 'option', 'name' => "خيار {$i}"])->assertRedirect();
        $this->do(['do' => 'option', 'name' => 'سابع'])->assertStatus(422);
        $this->assertCount(6, $this->round()->options()->get());
    }

    public function test_a_case_is_agreed_only_when_nothing_is_lacking(): void
    {
        $this->d->update(['exec_id' => null]);
        $this->do(['do' => 'agree'])->assertSessionHasErrors('case');
        $this->assertNull(DecisionCase::current($this->d->id), 'محاولةُ اعتمادٍ لا تترك جولةً وراءها');

        $this->ready();
        $this->assertSame(['حدد المسؤول عن التنفيذ.'], DecisionCase::notReady($this->d->fresh(), $this->round()));
        $this->do(['do' => 'agree'])->assertSessionHasErrors('case');

        $this->d->update(['exec_id' => $this->employee->id]);
        $this->get(route('m.show', ['decisions', $this->d->id]))->assertOk()->assertSee('اعتمد القرار');
        $this->do(['do' => 'agree'])->assertSessionHasNoErrors();
        $this->assertSame('agreed', $this->round()->state);
        $this->assertDatabaseHas('audits', ['action' => DecisionCase::AUDIT_ACTION, 'name' => 'اعتماد: افتتاح فرع', 'module' => 'decisions', 'record_id' => $this->d->id]);
    }

    public function test_what_the_law_forbids_is_not_agreed(): void
    {
        $option = $this->ready();
        $this->do(['do' => 'option', 'option' => $option, 'name' => 'فرع في الشمال', 'law' => 'blocked'])->assertSessionHasNoErrors();

        $this->assertSame(['القانون يمنع الخيار المختار.'], DecisionCase::notReady($this->d, $this->round()));
    }

    public function test_a_decision_in_force_is_not_edited_but_copied(): void
    {
        $option = $this->agreed();
        $this->do(['do' => 'evidence', 'option' => $option, 'role' => 'supports', 'kind' => 'statement', 'statement' => 'قال مدير المبيعات'])->assertSessionHasNoErrors();

        foreach ([['do' => 'option', 'name' => 'آخر'], ['do' => 'plan', 'expected_value' => '1'], ['do' => 'choose', 'option' => $option, 'why' => 'غيره'],
            ['do' => 'drop', 'option' => $option]] as $late) {
            $this->do($late)->assertStatus(422);
        }
        try {
            $this->d->fresh()->update(['title' => 'عنوان آخر']);
            $this->fail('عُدّل نصُّ قرارٍ نافذ');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('title', $e->errors());
        }
        $this->d->fresh()->update(['status' => 'قيد التنفيذ', 'due' => '2026-07-01']);   // والمتابعةُ مفتوحة

        $api = ['Authorization' => 'Bearer ' . $this->apiToken($this->owner)];
        $this->withHeaders($api)->patchJson('/api/v1/decisions/' . $this->d->id, ['title' => 'من الواجهة'])->assertStatus(422);
        $this->assertSame('افتتاح فرع', $this->d->fresh()->title);
        $this->flushHeaders()->actingAs($this->owner);

        $first = $this->round();
        $this->do(['do' => 'reopen', 'why' => 'تغيّر الإيجار'])->assertSessionHasNoErrors();
        $second = $this->round();
        $this->assertSame([2, 'draft', 'replaced'], [$second->round, $second->state, $first->fresh()->state]);
        $this->assertSame(['200.500', 'أقرب إلى العملاء'], [$first->fresh()->expected_value, $first->fresh()->chosen_why]);
        $this->assertSame($first->options->pluck('name')->all(), $second->options->pluck('name')->all());
        $this->assertSame(1, EvidenceLink::where('option_id', $second->options->last()->id)->count(), 'الدليلُ يُنسخ مع خياره');
        $this->assertNull($second->review_on, 'الجولةُ الجديدة تحدد يومها');
        $this->d->fresh()->update(['title' => 'عنوان آخر']);
        $this->assertSame('افتتاح فرع', $first->fresh()->agreed['title']);
        $this->get(route('m.show', ['decisions', $this->d->id]))->assertOk()->assertSee('الجولات السابقة');
    }

    public function test_the_model_itself_guards_an_agreed_round(): void
    {
        $this->agreed();
        foreach ([fn () => $this->round()->update(['expected_value' => 1]), fn () => $this->round()->options->last()->update(['gain' => 1]),
            fn () => $this->round()->options->last()->delete(), fn () => $this->round()->delete()] as $i => $write) {
            try {
                $write();
                $this->fail("كتابةٌ على جولةٍ معتمدة ({$i})");
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_outcome_is_told_after_its_day_once_and_in_the_same_unit(): void
    {
        $this->agreed();
        $this->do(['do' => 'outcome', 'actual' => '260', 'unit' => 'د.ك'])->assertStatus(422);
        $this->assertSame(0, DecisionCase::toReview($this->owner));

        $this->travelTo('2026-08-01 08:00:00');
        $this->assertSame(1, DecisionCase::toReview($this->owner));
        $this->assertContains('قرارات حان يوم مراجعتها', array_column(CeoBoard::awaiting($this->owner), 'label'));
        $this->get(route('m.show', ['decisions', $this->d->id]))->assertOk()->assertSee('حان يوم المراجعة');

        $this->do(['do' => 'outcome', 'actual' => '260', 'unit' => 'دولار'])->assertSessionHasErrors('unit');
        $this->do(['do' => 'outcome', 'actual' => '260', 'unit' => 'KWD', 'note' => 'موسم'])->assertSessionHasNoErrors();
        $round = $this->round();
        $this->assertSame(['judged', 'better', '260.000'], [$round->state, $round->outcome, $round->actual_value]);
        $this->do(['do' => 'outcome', 'actual' => '1', 'unit' => 'د.ك'])->assertStatus(422);
        $this->assertSame(0, DecisionCase::toReview($this->owner));
        $this->get(route('m.show', ['decisions', $this->d->id]))->assertOk()->assertSee('أفضل من المتوقع')->assertSee('29.68٪')
            ->assertSee('لا يثبت أن القرار هو الذي حرّكه');
    }

    /* ── الدليل ── */

    public function test_evidence_is_a_link_to_a_record_with_what_it_said_that_day(): void
    {
        $option = $this->ready();
        $p = Project::create(['name' => 'فرع الجنوب', 'budget' => 1500, 'status' => 'قيد التنفيذ']);
        $link = ['do' => 'evidence', 'option' => $option, 'role' => 'supports', 'kind' => 'record', 'link' => route('m.show', ['projects', $p->id]), 'field' => 'الميزانية'];
        $budget = collect(hub_mod('projects')['fields'])->firstWhere('col', 'budget');
        $link['field'] = $budget['label'];
        $this->do($link)->assertSessionHasNoErrors();
        $this->do($link)->assertSessionHasNoErrors();
        $this->assertSame(1, EvidenceLink::count(), 'الدليلُ نفسُه مرتين صفٌّ واحد');

        $page = $this->get(route('m.show', ['decisions', $this->d->id]))->assertOk()->assertSee('فرع الجنوب')->assertSee($budget['label'] . ': 1500')->assertDontSee('بعد إسناده');
        $this->assertStringContainsString('مصدر واحد يمكن التحقق منه', $page->getContent());

        $p->update(['budget' => 1800]);
        $this->get(route('m.show', ['decisions', $this->d->id]))->assertSee('بعد إسناده')->assertSee('1500');
        $this->assertSame(Evidence::LOW, Evidence::read($this->owner, 'decisions', $this->d->id)['strength'][$option]['level']);

        $p->delete();
        $this->get(route('m.show', ['decisions', $this->d->id]))->assertOk()->assertSee('لم يعد موجوداً')->assertDontSee('فرع الجنوب');

        $this->do(['do' => 'withdraw', 'evidence' => EvidenceLink::value('id')])->assertRedirect();
        $this->assertCount(0, Evidence::read($this->owner, 'decisions', $this->d->id)['rows']);
        $this->assertSame(1, EvidenceLink::count(), 'السحبُ أثرٌ لا محو');
    }

    public function test_each_kind_of_evidence_names_its_source(): void
    {
        $this->ready();
        foreach ([['kind' => 'public', 'url' => 'https://example.com/a'], ['kind' => 'public', 'seen_on' => '2026-05-01'], ['kind' => 'public', 'url' => 'javascript:alert(1)', 'seen_on' => '2026-05-01'],
            ['kind' => 'statement'], ['kind' => 'estimate'], ['kind' => 'record', 'link' => 'https://example.com'],
            ['kind' => 'record', 'link' => route('m.show', ['decisions', $this->d->id])]] as $bare) {
            $this->do(['do' => 'evidence', 'role' => 'supports'] + $bare)->assertSessionHasErrors();
        }
        $this->assertSame(0, EvidenceLink::count());
        $this->get(route('m.show', ['decisions', $this->d->id]))->assertSee('قول بلا دليل');
    }

    /* ── العزلُ والحجب ── */

    public function test_a_reader_of_one_company_neither_opens_nor_writes_the_case_of_another(): void
    {
        [$a, $b] = [Company::create(['name_ar' => 'ألف']), Company::create(['name_ar' => 'باء'])];
        $this->d->update(['company_id' => $a->id]);
        $this->ready();
        $isolated = $this->employee;
        $isolated->forceFill(['companies' => [$b->id]])->save();
        $this->assertSame([(string) $b->id], hub_company_ids($isolated->fresh()));

        $this->actingAs($isolated->fresh());
        $this->get(route('m.show', ['decisions', $this->d->id]))->assertNotFound();
        $this->do(['do' => 'option', 'name' => 'دخيل'])->assertNotFound();
        $this->assertCount(2, $this->round()->options);

        $this->travelTo('2026-05-10');
        DecisionRound::query()->where('decision_id', $this->d->id)->update(['state' => 'agreed', 'review_on' => '2026-05-01']);
        $this->assertSame([1, 0], [DecisionCase::toReview($this->owner), DecisionCase::toReview($isolated->fresh())]);
    }

    public function test_evidence_of_one_company_is_not_attached_to_the_decision_of_another(): void
    {
        [$a, $b] = [Company::create(['name_ar' => 'ألف']), Company::create(['name_ar' => 'باء'])];
        $this->d->update(['company_id' => $a->id]);
        $theirs = Project::create(['name' => 'مشروع باء', 'company_id' => $b->id]);
        $ours = Project::create(['name' => 'مشروع ألف', 'company_id' => $a->id]);

        $attach = fn ($p) => $this->do(['do' => 'evidence', 'role' => 'supports', 'kind' => 'record', 'link' => route('m.show', ['projects', $p->id])]);
        $attach($theirs)->assertSessionHasErrors('link');
        $attach($ours)->assertSessionHasNoErrors();
        $this->assertSame([$ours->id], EvidenceLink::pluck('source_id')->all());
    }

    public function test_a_source_a_reader_may_not_open_is_withheld_and_not_named(): void
    {
        $option = $this->ready();
        $p = Project::create(['name' => 'مشروع سري جداً']);
        $this->do(['do' => 'evidence', 'option' => $option, 'role' => 'supports', 'kind' => 'record', 'link' => route('m.show', ['projects', $p->id]), 'statement' => 'أرباحه ارتفعت'])->assertSessionHasNoErrors();

        $matrix = $this->viewer->role->matrix;
        unset($matrix['projects'], $matrix['tasks']);
        $this->viewer->role->update(['matrix' => $matrix]);
        $this->actingAs($this->viewer->fresh());

        $this->get(route('m.show', ['decisions', $this->d->id]))->assertOk()->assertSee('هناك دليل لا يمكنك الاطلاع عليه')
            ->assertDontSee('مشروع سري جداً')->assertDontSee('أرباحه ارتفعت')->assertSee('لا تملك عرض المهام');

        // ومن لا يفتح السجلَّ لا يُسنده، والجوابُ جوابُ ما لا وجود له
        $matrix['decisions'] = ['v' => 1, 'e' => 1];
        $this->viewer->role->update(['matrix' => $matrix]);
        $this->actingAs($this->viewer->fresh());
        foreach ([$p->id, '00000000-0000-4000-8000-000000000000'] as $id) {
            $this->do(['do' => 'evidence', 'role' => 'supports', 'kind' => 'record', 'link' => "/m/projects/{$id}"])
                ->assertSessionHasErrors(['link' => 'لا يوجد سجل يمكنك فتحه بهذا الرابط.']);
        }
        $this->do(['do' => 'withdraw', 'evidence' => EvidenceLink::value('id')])->assertNotFound();
    }

    public function test_a_hidden_field_stays_hidden_in_the_evidence_and_in_the_case(): void
    {
        $option = $this->ready();
        $budget = collect(hub_mod('projects')['fields'])->firstWhere('col', 'budget');
        $p = Project::create(['name' => 'فرع الجنوب', 'budget' => 918273]);
        $this->do(['do' => 'evidence', 'option' => $option, 'role' => 'supports', 'kind' => 'record', 'link' => route('m.show', ['projects', $p->id]), 'field' => $budget['key']])->assertSessionHasNoErrors();
        $this->do(['do' => 'evidence', 'option' => $option, 'role' => 'contradicts', 'kind' => 'statement', 'statement' => 'كلامٌ محجوب'])->assertSessionHasNoErrors();

        $this->employee->role->update(['field_rules' => ['projects' => [$budget['key'] => 'hide'], 'decisions' => ['reason' => 'hide', 'execId' => 'hide']]]);
        $this->actingAs($this->employee->fresh());
        $page = $this->get(route('m.show', ['decisions', $this->d->id]))->assertOk()->assertSee('فرع الجنوب');
        $this->assertMaskedValueAbsent('918273', $page->getContent());
        foreach (['كلامٌ محجوب', 'أقرب إلى العملاء', 'تأخر الترخيص', 'الإيراد الشهري'] as $hidden) $page->assertDontSee($hidden);

        // ومن حُجب عنه السببُ لا يكتب في القضية
        $this->do(['do' => 'choose', 'option' => $option, 'why' => 'تجاوز'])->assertForbidden();
    }

    public function test_only_whoever_owns_the_decision_or_may_approve_agrees_to_it(): void
    {
        $this->ready();
        $this->actingAs($this->viewer);
        $this->do(['do' => 'option', 'name' => 'آخر'])->assertForbidden();
        $this->actingAs($this->employee);
        $this->do(['do' => 'agree'])->assertForbidden();
        $this->d->update(['owner_id' => $this->employee->id]);
        $this->do(['do' => 'agree'])->assertSessionHasNoErrors();
        $this->assertSame((string) $this->employee->id, $this->round()->agreed_by);
    }

    /* ── المهام ── */

    public function test_the_tasks_of_a_decision_are_those_of_the_hub(): void
    {
        $this->agreed();
        $this->get(route('m.show', ['decisions', $this->d->id]))->assertSee('فلا أحد ينفذه');
        Task::create(['title' => 'توقيع عقد الإيجار', 'decision_id' => $this->d->id, 'status' => 'جديدة']);
        $this->get(route('m.show', ['decisions', $this->d->id]))->assertSee('توقيع عقد الإيجار')->assertDontSee('فلا أحد ينفذه');
    }

    /* ── الأوزان ── */

    public function test_weights_change_as_a_version_that_a_second_person_approves(): void
    {
        $this->agreed();
        $new = ['money' => '10', 'cash' => '10', 'law' => '30', 'goals' => '20', 'ability' => '10', 'reaction' => '10', 'risk' => '10'];
        $this->post(route('decisions.weights'), ['weights' => ['money' => '20'] + $new, 'why' => 'x'])->assertSessionHasErrors('weights');
        $this->post(route('decisions.weights'), ['weights' => $new, 'why' => 'القانون أهم'])->assertSessionHasNoErrors();
        $waiting = Weights::waiting();
        $this->assertSame(Criteria::WEIGHTS, Weights::inForce()['weights'], 'الاقتراحُ لا يسري');

        $this->post(route('decisions.weights'), ['id' => $waiting->id, 'do' => 'approve'])->assertForbidden();
        $this->actingAs($this->employee)->post(route('decisions.weights'), ['id' => $waiting->id, 'do' => 'approve'])->assertForbidden();

        $role = Role::create(['name' => 'معتمِد', 'scope' => 'all', 'flags' => ['approve' => 1], 'matrix' => ['decisions' => ['v' => 1, 'e' => 1]]]);
        $second = User::create(['name' => 'ثانٍ', 'email' => 'second@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
        $this->actingAs($second)->post(route('decisions.weights'), ['id' => $waiting->id, 'do' => 'approve'])->assertSessionHasNoErrors();

        $this->assertSame([$new, 2], [Weights::inForce()['weights'], Weights::inForce()['version']]);
        $this->assertSame(1, $this->round()->agreed['version'], 'القرارُ النافذ بأوزانه يومَ اعتُمد');
        // 100×25 + 40×15 + 50×15 + 100×15 + 50×10 + 50×10 + 45×10
        $this->assertSame('68.00', DecisionCase::page($this->owner, $this->d->fresh())['weighing']['rows'][$this->round()->chosen_option_id]['score']);
        $this->post(route('decisions.weights'), ['id' => $waiting->id, 'do' => 'refuse'])->assertStatus(422);
    }

    public function test_whoever_is_kept_to_one_company_does_not_change_the_weights_of_all(): void
    {
        $b = Company::create(['name_ar' => 'باء']);
        $this->employee->forceFill(['companies' => [$b->id]])->save();
        $this->actingAs($this->employee->fresh())->post(route('decisions.weights'), ['weights' => Criteria::WEIGHTS, 'why' => 'x'])->assertForbidden();
        $this->assertSame(0, DB::table('score_weights')->count());
    }
}
