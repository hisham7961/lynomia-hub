<?php

namespace Tests\Feature\Strategy;

use App\Models\Strategy\Plan;
use App\Models\Strategy\PlanReview;
use App\Models\User;
use App\Support\Insights\Strategy\PlanDesk;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** الخطةُ من الهاتف: حسابُ الشاشة نفسُه وبابُها نفسُه، والمراجعةُ واحدةٌ ولو أُعيد الطلب */
class StrategyMobileTest extends TestCase
{
    use InteractsWithMobileAuth, StrategyFixture;

    private const B = '/api/mobile/v1/ops/plans';

    private Plan $p;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
        $this->p = $this->approved();
        PlanDesk::link($this->writer, $this->p, $this->initiativeKey($this->p), (string) $this->project('مشروعٌ سريّ')->id);
    }

    private function as(User $u): static
    {
        return $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
    }

    public function test_القراءةُ_والمراجعةُ_مرةً_واحدة(): void
    {
        $h = $this->as($this->writer);
        $h->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.plans', true);
        $h->getJson(self::B)->assertOk()->assertJsonPath('data.items.0.sentence', 'تأخر 1 من 2، وعلى المسار أو تحقق 1.')->assertJsonPath('data.items.0.gone_pct', 50);
        $x = $h->getJson(self::B . '/' . $this->p->id)->assertOk()->assertJsonPath('data.lines.0.state', 'behind')->assertJsonPath('data.lines.0.pct', 20)->assertJsonPath('data.lines.0.source', 'by_hand')
            ->assertJsonPath('data.lines.1.record_name', 'مشروعٌ سريّ')->assertJsonPath('data.analysis.0.standing', 'بلا دليل')->assertJsonPath('data.review.may', true)->json('data');
        $url = self::B . '/' . $this->p->id . '/reviews';
        $h->postJson($url, [], ['Idempotency-Key' => 'k-0'])->assertStatus(422);
        $body = ['why' => [$x['review']['asks'][0]['key'] => 'تأخر الترخيص'], 'next_on' => '2026-08-01'];
        $id = $h->postJson($url, $body, ['Idempotency-Key' => 'k-1'])->assertCreated()->assertJsonPath('data.review.may', false)->json('data.review_id');
        $h->postJson($url, $body, ['Idempotency-Key' => 'k-1'])->assertCreated()->assertJsonPath('data.review_id', $id);
        $h->postJson($url, $body)->assertStatus(422);
        $this->assertSame(1, PlanReview::count());
        $this->kr->update(['current_value' => 90]);
        $h->getJson($url . '/' . $id)->assertOk()->assertJsonPath('data.lines.0.pct', 20)->assertJsonPath('data.lines.0.said', 'تأخر الترخيص')->assertJsonPath('data.decision', null);
    }

    public function test_من_لا_يقرأ_المشاريع_لا_يصله_الاسم(): void
    {
        $r = $this->as($this->reader([$this->co->id], ['okrs' => ['v' => 1], 'krs' => ['v' => 1]]))->getJson(self::B . '/' . $this->p->id)->assertOk()->assertJsonPath('data.lines.1.state', 'withheld')->assertJsonPath('data.lines.1.record_id', null)->assertJsonPath('data.review.may', false);
        $this->assertStringNotContainsString('مشروعٌ سريّ', json_encode($r->json(), JSON_UNESCAPED_UNICODE));
    }

    public function test_قارئٌ_لا_يسجّل_مراجعة(): void
    {
        $this->as($this->reader([$this->co->id], ['okrs' => ['v' => 1]]))->postJson(self::B . '/' . $this->p->id . '/reviews', [])->assertForbidden();
    }

    public function test_شركةٌ_أخرى(): void
    {
        $other = $this->company('شركة باء');
        $this->on($other);
        $h = $this->as($this->reader([$other->id], ['okrs' => ['v' => 1, 'e' => 1]]));
        $h->getJson(self::B)->assertOk()->assertJsonPath('data.items', []);
        $h->getJson(self::B . '?company=' . $this->co->id)->assertNotFound();
        $h->getJson(self::B . '/' . $this->p->id)->assertNotFound();
        $h->postJson(self::B . '/' . $this->p->id . '/reviews', [])->assertNotFound();
    }

    public function test_قدرةٌ_مطفأة(): void
    {
        $this->on($this->co, false);
        $h = $this->as($this->writer);
        $h->getJson(self::B)->assertForbidden();
        $h->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.plans', false);
    }

    public function test_دورٌ_بلا_الأهداف(): void
    {
        $this->as($this->reader([$this->co->id], ['projects' => ['v' => 1]]))->getJson(self::B . '/' . $this->p->id)->assertForbidden();
    }
}
