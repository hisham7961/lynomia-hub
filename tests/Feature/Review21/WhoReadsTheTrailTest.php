<?php

namespace Tests\Feature\Review21;

use App\Models\Fabric\ReconciliationCase;
use App\Models\User;
use App\Support\Fabric\Reconcile\ByHand;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ReadsAPage;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** ما يبقى في سجلّ التدقيق من قرارٍ بين المصادر، ولمن يظهر */
class WhoReadsTheTrailTest extends TestCase
{
    use FabricWorld;
    use MoneyOnItsWay;
    use ReadsAPage;
    use ThingsOfTheWorld;

    private const WHY = 'خصمٌ اتُّفق عليه مع مورّدنا';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-02 09:00:00');
        $this->openTheFabric();
        $this->allWasRead();
        $gate = $this->sourceOf($this->ours, 'gate', ['kind' => 'payment_account', 'name' => 'بوابة الدفع']);
        $this->ordered($this->shop, '1', '100', '2026-05-20');
        $this->charged($gate, 'p-1', '2026-05-20', '90', ['order_number' => '1']);
        $this->reconciled('2026-05-20', '2026-05-20');
    }

    /** المالكُ يقبل فرقَ شركتنا من شاشتها، وفي شريطه العلويّ ما في `$bar` */
    private function accepts(array $bar): void
    {
        $case = (int) $this->caseOf('order_payment', '1')->id;
        $as = $this->actingAs($this->owner)->withSession($bar);
        $form = $this->forms($as->get(route('sourcereview.case', $case))->assertOk()->getContent(), route('sourcereview.accept', $case))[0];
        $as->post(route('sourcereview.accept', $case), $form + ['why' => self::WHY])->assertRedirect();
        $this->assertSame(['order_payment 1 | 100 - 90 | accepted: discrepancy'], $this->cases());
    }

    /** قيدُ القبول كما يفتحه هذا المدقّق، وفارغاً إن لم يكن له */
    private function reads(User $auditor): string
    {
        $page = $this->actingAs($auditor)->flushSession()->get(route('audit.show', (int) DB::table('audits')->where('action', ByHand::AUDIT[ReconciliationCase::ACCEPTED])->value('id')));

        return $page->isOk() ? $this->words($page->getContent()) : '';
    }

    /** مدقّقٌ حسابُه في الشركة الأخرى وحدَها: اللوحةُ العليا كانت عليها حين قُبل الفرق */
    public function test_مدقق_شركة_أخرى_يقرأ_فرق_شركتنا_وسببه_ومدققنا_لا_يراه(): void
    {
        $this->accepts(['hub.company' => (string) $this->theirs->id]);
        $sees = fn ($company): bool => str_contains($this->reads($this->reader(['companies', 'fin'], [$company], ['flags' => ['audit' => 1]])), self::WHY);

        $this->assertSame(['شركتُنا' => true, 'الأخرى' => false], ['شركتُنا' => $sees($this->ours), 'الأخرى' => $sees($this->theirs)]);
    }

    /** مدقّقٌ في شركتنا لا يرى المستندات الماليّة، فلا يفتح شاشةَ المراجعة أصلاً */
    public function test_مدقق_لا_يرى_المالية_يقرأ_مبلغ_الفرق_من_سجل_التدقيق(): void
    {
        $this->accepts(['hub.company' => (string) $this->ours->id]);
        $auditor = $this->reader(['companies'], [$this->ours], ['flags' => ['audit' => 1]]);
        $this->actingAs($auditor)->get(route('sourcereview.case', (int) $this->caseOf('order_payment', '1')->id))->assertForbidden();

        $read = $this->reads($auditor);
        $this->assertSame(['السبب' => false, 'المبلغ' => false], ['السبب' => str_contains($read, self::WHY), 'المبلغ' => str_contains($read, 'difference قبل: — بعد: 10')]);
    }
}
