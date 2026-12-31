<?php

namespace Tests\Feature\Review18;

use App\Models\AuditEntry;
use App\Models\Contract;
use App\Models\EvidenceLink;
use App\Models\FinDocument;
use App\Models\User;
use Tests\Feature\Duties\DutiesFixture;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** تاريخُ السجلّ المسنَد دليلاً صار يكتبه من يُسنده. واليومُ 2027-03-10 */
class EvidenceDateTest extends TestCase
{
    use DutiesFixture, InteractsWithMobileAuth;

    private const B = '/api/mobile/v1/ops/compliance/compliance/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDuties();
    }

    private function phone(User $u): static
    {
        return $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
    }

    public function test_فاتورةٌ_دُفعت_قبل_سنتين_تُثبت_التزامَ_اليوم_بتاريخٍ_كتبه_من_أسندها(): void
    {
        $d = $this->duty(['title' => 'رسومُ الرخصة', 'due' => '2027-03-05']);
        $paid = FinDocument::create(['doc_no' => 'INV-25', 'kind' => 'فاتورة مشتريات', 'company_id' => $this->co->id, 'date' => '2025-03-01', 'total' => 100, 'state' => 'مدفوعة']);
        // له الإرفاقُ وحدَه، لا تعديلُ الالتزام
        $h = $this->phone($this->person(['compliance' => ['v' => 1, 'attach' => 1], 'fin' => ['v' => 1]]));

        // بلا تاريخٍ مكتوب: يُحكم بتاريخ المستند نفسِه، وهو قبل وقت هذا الموعد
        $r = $h->postJson(self::B . $d->id . '/evidence/link', ['link' => 'm/fin/' . $paid->id])->assertCreated();
        $this->assertSame('late', $r->json('data.duty.state'));

        // والمكتوبُ المخالفُ يُردّ بتاريخه في سجلّه (كان يُقبل فيصير الالتزامُ «ملتزم»)
        $r = $h->postJson(self::B . $d->id . '/evidence/link', ['link' => 'm/fin/' . $paid->id, 'seen_on' => '2027-03-01'])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertStringContainsString('2025-03-01', (string) $r->json('message'));
        $r = $h->getJson(self::B . $d->id)->assertOk();
        $this->assertNotSame('ok', $r->json('data.duty.state'), 'مستندٌ تاريخُه في سجلّه 2025-03-01: ' . $r->json('data.duty.why'));
    }

    public function test_من_له_الإرفاقُ_وحدَه_يُسقط_دليلَ_غيره_بإعادة_إسناده_بلا_تاريخٍ_ولا_قيدٍ_في_التدقيق(): void
    {
        $d = $this->duty(['title' => 'صيانةُ المصعد', 'due' => '2027-03-05']);
        $c = Contract::create(['title' => 'عقدُ الصيانة', 'type' => 'توريد', 'company_id' => $this->co->id, 'status' => 'ساري']);
        $all = ['compliance' => ['v' => 1, 'e' => 1], 'contracts' => ['v' => 1]];
        $url = self::B . $d->id . '/evidence/link';
        $this->phone($this->person($all))->postJson($url, ['link' => 'm/contracts/' . $c->id, 'seen_on' => '2027-03-01'])->assertCreated()->assertJsonPath('data.duty.state', 'ok');
        $e = EvidenceLink::sole();
        $audits = fn () => AuditEntry::query()->where('module', 'compliance')->where('record_id', $d->id)->count();

        $adds = $this->phone($this->person(['compliance' => ['v' => 1, 'attach' => 1], 'contracts' => ['v' => 1]]));
        $before = $audits();
        $adds->getJson(self::B . $d->id)->assertOk()->assertJsonPath('data.evidence.0.can_withdraw', false);
        $adds->postJson(self::B . $d->id . '/evidence/' . $e->id . '/withdraw')->assertForbidden();
        $r = $adds->postJson($url, ['link' => 'm/contracts/' . $c->id]);

        $now = $e->fresh();
        $this->assertTrue($now->seen_on?->toDateString() === '2027-03-01' || $audits() > $before, 'مُحي تاريخُ دليلِ غيره فصار الالتزامُ «' . $r->json('data.duty.state_label') . '»، ومُسنِدُه في السجلّ ما زال ' . ($now->added_by === $e->added_by ? 'الأوّل' : 'الثاني') . '، ولا قيدَ في التدقيق');
    }
}
