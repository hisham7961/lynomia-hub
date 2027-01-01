<?php

namespace Tests\Feature\Law;

use App\Models\Approval;
use App\Models\GovernanceAct;
use App\Models\LegalCaseCost;
use App\Models\User;
use App\Models\UserCompanyPermission;
use App\Support\Documents\DocumentPolicy;
use App\Support\Law\ActDesk;
use Tests\TestCase;

/** فعلٌ في شركةٍ بعينها (D-017) على ما فوق حقول القضية والمحضر والورقة: إذنُ الملف القانوني من الدور، والفعلُ من المنحة، ويُسألان معاً */
class LawInOneCompanyTest extends TestCase
{
    use LawFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
    }

    /** @param list<string> $ops */
    private function given(User $u, string $module, array $ops = ['e']): User
    {
        UserCompanyPermission::create(['user_id' => $u->id, 'company_id' => $this->co->id, 'module' => $module, 'ops' => $ops, 'starts_at' => now(), 'reason' => 'أمينُ سرِّ شركةٍ واحدة', 'granted_by' => $this->owner->id]);

        return $u->fresh();
    }

    private function both(): array
    {
        return [$this->co->id, $this->sister->id];
    }

    public function test_the_minutes_of_one_company_are_asked_and_decided_there_only(): void
    {
        $see = ['v' => 1, 'fieldsec' => 1];
        $asks = $this->given($this->secretary($see, $this->both()), 'acts');
        $says = $this->given($this->secretary($see, $this->both(), ['matrix' => ['approvals' => ['v' => 1]]]), 'acts', ['e', 'approve']);
        [$here, $there] = [$this->minutes(), $this->minutes(['company_id' => $this->sister->id, 'document_id' => $this->signed(['company_id' => $this->sister->id])->id])];

        $this->actingAs($asks)->get('/m/acts/' . $here->id)->assertOk()->assertSee(route('law.minute', $here->id));
        $this->get('/m/acts/' . $there->id)->assertOk()->assertDontSee(route('law.minute', $there->id));
        $this->post(route('law.minute', $there->id), ['do' => 'ask'])->assertForbidden();
        $this->post(route('law.minute', $here->id), ['do' => 'ask'])->assertSessionHas('ok');
        $p = Approval::where('mod', 'acts')->sole();
        $this->assertSame([$here->id, $says->id], [$p->record_id, $p->approver_id]);   // يُسند إلى من يقدر على حسمه فيها

        $this->confirmed($says)->get('/m/acts/' . $here->id)->assertOk()->assertSee('value="approve"', false);
        $this->post(route('law.minute', $here->id), ['do' => 'approve', 'seen' => ActDesk::seen($here->fresh())])->assertSessionHasNoErrors()->assertSessionHas('ok');
        $this->assertSame(GovernanceAct::APPROVED, $here->fresh()->status);

        // وفي الأخرى يحسمه من له دورُها
        $this->actingAs($this->secretary(only: $this->both()))->post(route('law.minute', $there->id), ['do' => 'ask'])->assertSessionHas('ok');
        $this->confirmed($says)->post(route('law.minute', $there->id), ['do' => 'approve', 'seen' => ActDesk::seen($there->fresh())])->assertForbidden();
        $this->assertSame(GovernanceAct::DRAFT, $there->fresh()->status);
    }

    /** والمنحةُ لا تقوم مقامَ إذن الملف القانوني، ولا تبقى بعد سحبه أو بعد أن يُقصر صاحبُها على مشاريعه */
    public function test_the_right_of_the_file_is_still_asked(): void
    {
        $m = $this->minutes();
        $u = $this->given($this->person(self::READ, $this->both(), ['matrix' => ['acts' => ['v' => 1], 'files' => ['v' => 1]]]), 'acts');
        $this->actingAs($u)->get('/m/acts/' . $m->id)->assertForbidden();
        $this->post(route('law.minute', $m->id), ['do' => 'ask'])->assertForbidden();
        $u = $this->given($this->secretary(['v' => 1], $this->both()), 'acts');
        $this->actingAs($u)->get('/m/acts/' . $m->id)->assertOk();
        $u->role->update(['scope' => 'proj']);
        $this->actingAs($u->fresh())->get('/m/acts/' . $m->id)->assertForbidden();
        $this->put('/m/acts/' . $m->id, ['title' => 'غيرُه'])->assertForbidden();
    }

    public function test_the_cost_of_a_case_is_written_in_its_company_only(): void
    {
        $u = $this->given($this->person(self::READ, $this->both(), ['matrix' => ['cases' => ['v' => 1, 'fieldsec' => 1]]]), 'cases');
        [$here, $there] = [$this->lawsuit(), $this->lawsuit(['company_id' => $this->sister->id])];
        $row = ['do' => 'add', 'kind' => 'رسم قضائي', 'amount' => '25', 'currency' => 'KWD', 'spent_on' => '2027-03-01', 'note' => 'محكمة'];
        $this->actingAs($u)->get('/m/cases/' . $here->id)->assertOk()->assertSee(route('law.case.cost', $here->id));
        $this->get('/m/cases/' . $there->id)->assertOk()->assertDontSee(route('law.case.cost', $there->id));
        $this->post(route('law.case.cost', $here->id), $row)->assertSessionHasNoErrors()->assertSessionHas('ok');
        $this->post(route('law.case.cost', $there->id), $row)->assertForbidden();
        $this->assertSame([$here->id], LegalCaseCost::query()->orderBy('id')->pluck('legal_case_id')->all());

        $this->phone($u);
        $this->getJson("/api/mobile/v1/ops/law/cases/{$here->id}")->assertOk();
        $this->postJson("/api/mobile/v1/ops/law/cases/{$here->id}/cost", ['amount' => '30'] + $row)->assertSuccessful();
        $this->postJson("/api/mobile/v1/ops/law/cases/{$there->id}/cost", ['amount' => '30'] + $row)->assertForbidden();
        $this->assertSame(2, LegalCaseCost::query()->where('legal_case_id', $here->id)->count());
    }

    public function test_a_paper_is_marked_where_its_record_may_be_changed(): void
    {
        $u = $this->given($this->person(self::READ + [DocumentPolicy::PRIVILEGED => 1], $this->both(), ['matrix' => ['files' => ['v' => 1], 'contracts' => ['v' => 1], 'cases' => ['v' => 1]]]), 'files');
        [$here, $there] = [$this->signed(), $this->signed(['company_id' => $this->sister->id])];
        $mark = ['do' => 'mark', 'reason' => 'مشورةُ المكتب في النزاع'];
        $this->actingAs($u)->post(route('law.paper', ['document', $there->id]), $mark)->assertForbidden();
        $this->post(route('law.paper', ['document', $here->id]), $mark)->assertSessionHasNoErrors()->assertSessionHas('ok');
        $this->assertSame([true, false], [$here->fresh()->privileged_at !== null, $there->fresh()->privileged_at !== null]);
    }
}
