<?php

namespace Tests\Feature\Duties;

use App\Models\Attachment;
use App\Models\ContinuityExercise;
use App\Models\EvidenceLink;
use App\Models\Task;
use App\Models\User;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyWatch;
use App\Support\Platform\CompanyFeatures;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** من الهاتف: الحالةُ نفسُها، ودليلٌ يُرفع مرّةً ولو أُعيد، وتمرينٌ ومهمّتُه، والإشعارُ يفتح شاشتَه */
class DutiesMobileTest extends TestCase
{
    use DutiesFixture, InteractsWithMobileAuth;

    private const B = '/api/mobile/v1/ops/';

    private const M = ['compliance' => ['v' => 1, 'e' => 1], 'issues' => ['v' => 1], 'policies' => ['v' => 1, 'e' => 1], 'tasks' => ['v' => 1, 'a' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDuties();
    }

    private function as(User $u): static
    {
        return $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
    }

    public function test_الالتزامُ_يُقرأ_ويُسند_دليلُه_من_الهاتف(): void
    {
        $u = $this->person(self::M);
        $d = $this->duty(['title' => 'رخصةُ البلدية', 'due' => '2027-03-01']);
        (new DutyWatch())->check($this->co->id);
        $h = $this->as($u);
        $h->getJson(self::B . 'overview')->assertOk()->assertJsonPath('data.access.compliance', true)->assertJsonPath('data.access.continuity', true);
        $h->getJson(self::B . 'compliance')->assertOk()->assertJsonPath('data.counts.late', 1)->assertJsonPath('data.week.0.id', $d->id)->assertJsonPath('data.items.0.state', 'late')->assertJsonPath('data.followup.proposed', true)->assertJsonMissingPath('data.week.0.url');
        $h->getJson(self::B . 'compliance?state=ok')->assertOk()->assertJsonPath('data.count', 0);
        $one = self::B . 'compliance/compliance/' . $d->id;
        $h->getJson($one)->assertOk()->assertJsonPath('data.can_attach', true)->assertJsonPath('data.duty.state_label', 'متأخر');

        $file = $this->paper();
        $body = ['file' => $file, 'valid_until' => '2028-03-01', 'next_due' => '2028-03-01'];
        foreach ([1, 2] as $x) $h->post($one . '/evidence', $body, ['Idempotency-Key' => 'e-1', 'Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.duty.state', 'ok')->assertJsonPath('data.evidence.0.label', 'رخصة.pdf');
        $this->assertSame([1, 1], [EvidenceLink::count(), Attachment::count()]);
        $h->postJson($one . '/evidence', [])->assertStatus(422);

        $far = $this->as($this->person(self::M, [$this->other->id]));
        $far->getJson($one)->assertNotFound();
        $far->getJson(self::B . 'compliance')->assertForbidden();
        $reads = $this->as($this->person(['compliance' => ['v' => 1]]));
        $reads->getJson($one)->assertOk()->assertJsonPath('data.can_attach', false);
        $reads->post($one . '/evidence', ['file' => $this->paper()], ['Accept' => 'application/json'])->assertForbidden();
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, false, 'إطفاء');
        $this->as($u)->getJson($one)->assertNotFound();
    }

    public function test_التمرينُ_يُسجَّل_مرّةً_وتُفتح_مهمّتُه(): void
    {
        $u = $this->person(self::M);
        $p = $this->plan();
        $this->approved($p, $u);
        $h = $this->as($u);
        $h->getJson(self::B . 'continuity')->assertOk()->assertJsonPath('data.items.0.id', $p->id)->assertJsonPath('data.items.0.state', 'untried');
        $h->getJson(self::B . 'continuity/' . $p->id)->assertOk()->assertJsonPath('data.can_record', true)->assertJsonPath('data.exercises', []);
        $to = self::B . 'continuity/' . $p->id . '/exercises';
        $body = ['day' => '2027-03-10', 'kind' => 'full', 'outcome' => 'failed', 'took_minutes' => 400, 'found' => 'لا كهرباءَ احتياطيّة', 'open_task' => true];
        foreach ([1, 2] as $x) $h->postJson($to, $body, ['Idempotency-Key' => 'x-1'])->assertCreated()->assertJsonPath('data.exercises.0.in_time', false)->assertJsonPath('data.plan.state', 'failed');
        $this->assertSame([1, 1], [ContinuityExercise::count(), Task::count()]);
        $h->postJson($to, ['found' => ''] + $body)->assertStatus(422);
        $this->as($this->person(['policies' => ['v' => 1]]))->postJson($to, $body)->assertForbidden();
        $this->as($this->person(self::M, [$this->other->id]))->postJson($to, $body)->assertNotFound();
        $this->as($this->person(['tasks' => ['v' => 1]]))->getJson(self::B . 'continuity')->assertForbidden();
    }

    public function test_المتابعةُ_مهمّةٌ_واحدةٌ_من_الهاتف(): void
    {
        $u = $this->person(self::M);
        $this->duty(['due' => '2027-03-01', 'owner_id' => $u->id]);
        (new DutyWatch())->check($this->co->id);
        $h = $this->as($u);
        $n = $h->getJson('/api/mobile/v1/notifications')->assertOk()->json('data');
        $n = ($n['items'] ?? $n['notifications'] ?? $n)[0];
        $this->assertNotEmpty($n['screen'] ?? $n['target'] ?? $n['module'] ?? null);
        $b = ['company' => $this->co->id];
        $h->postJson(self::B . 'compliance/followup', $b)->assertCreated()->assertJsonPath('data.task.id', Task::sole()->id);
        $h->postJson(self::B . 'compliance/followup', $b)->assertOk()->assertJsonPath('data.created', false);
        $h->postJson(self::B . 'compliance/followup/reject', $b)->assertStatus(422);
        $h->postJson(self::B . 'continuity/followup', ['company' => $this->other->id])->assertNotFound();
        $this->assertSame(1, Task::count());
    }
}
