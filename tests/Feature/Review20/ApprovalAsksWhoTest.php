<?php

namespace Tests\Feature\Review20;

use App\Models\Purchase;
use App\Models\Role;
use App\Models\User;
use App\Support\Platform\ApprovalService;
use Illuminate\Http\Request;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Support\AsksWhoIsThere;
use Tests\Support\MakesApprovals;
use Tests\TestCase;

/**
 * مراجعةٌ مستقلّة للدفعة ٢٠ — «تأكيدُ الهوية قبل الاعتماد» (`approval.stepup`). كلُّ اختبارٍ هنا عيبٌ قائم، ويفشل حتى يُصلَح.
 *
 * نصُّ الإعداد: «من يعتمد طلبَ موافقةٍ أو أمرَ شراءٍ أو مسيّرَ رواتب يؤكّد هويّتَه… من الويب والتطبيق».
 */
class ApprovalAsksWhoTest extends TestCase
{
    use AsksWhoIsThere, InteractsWithMobileAuth, MakesApprovals;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->hubSetting('approval.stepup', '1');
        $this->forgetIdentity();
    }

    /** يعتمد المشتريات بمفتاحها وحدَه، بلا راية الاعتماد الجامعة */
    private function buyer(): User
    {
        $r = Role::create(['name' => 'معتمد المشتريات', 'scope' => 'all', 'flags' => [], 'matrix' => ['purchases' => ['v' => 1, 'a' => 1, 'e' => 1, 'approve' => 1], 'approvals' => ['v' => 1]]]);

        return User::create(['name' => 'معتمد المشتريات', 'email' => 'buyer@test.local', 'password' => 'Secret!2026x', 'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    private function order(): Purchase
    {
        $p = Purchase::create(['doc_no' => 'PO-' . uniqid(), 'status' => 'بانتظار الاعتماد', 'amount' => 100, 'date' => now()->toDateString()]);
        $p->forceFill(['created_by' => $this->employee->id])->saveQuietly();

        return $p->refresh();
    }

    public function test_معتمد_بمفتاح_المشتريات_وحده_يعتمد_طلبا_بلا_تاكيد_هويته(): void
    {
        $buyer = $this->buyer();
        $p = $this->order();
        $this->actingAs($this->employee);
        $ap = ApprovalService::submit(hub_mod('purchases'), 'purchases', 'e', $p, Request::create('/', 'POST', ['notes' => 'مورّدٌ أقرب']), ['notes']);

        $this->actingAs($buyer)->from('/')->post(route('approvals.approve', $ap->id));
        $this->assertSame('معلّق', (string) $ap->refresh()->status, 'اعتمد من الويب ولم يُسأل من هو');
    }

    public function test_معتمد_بمفتاح_المشتريات_وحده_يعتمد_من_الجوال_بلا_تاكيد_هويته(): void
    {
        $buyer = $this->buyer();
        $p = $this->order();
        $this->actingAs($this->employee);
        $ap = ApprovalService::submit(hub_mod('purchases'), 'purchases', 'e', $p, Request::create('/', 'POST', ['notes' => 'مورّدٌ أقرب']), ['notes']);
        $this->flushSession();
        app('auth')->forgetGuards();
        $h = $this->bearer($this->mobileLogin($buyer, 'inst-review20-01')['access_token']);

        $this->withHeaders($h)->postJson("/api/mobile/v1/approvals/{$ap->id}/approve");
        $this->assertSame('معلّق', (string) $ap->refresh()->status, 'اعتمد من التطبيق ولم يُسأل من هو');
    }

    public function test_امر_شراء_يعتمد_من_البطاقة_والجملة_والنموذج_بلا_تاكيد_الهوية(): void
    {
        $boss = $this->approver('boss@test.local');
        $this->actingAs($boss)->from('/')->post(route('purchases.act', ($p = $this->order())->id), ['do' => 'approve'])->assertRedirectContains('/stepup');
        $this->assertSame('بانتظار الاعتماد', $p->refresh()->status, 'زرُّ الاعتماد يسأل');

        $doors = [
            'سحب البطاقة' => fn (Purchase $o) => $this->postJson(route('m.status', ['purchases', $o->id]), ['status' => 'معتمد']),
            'الإجراء الجماعي' => fn (Purchase $o) => $this->from('/')->post(route('m.bulk', 'purchases'), ['do' => 'status', 'ids' => [$o->id], 'status' => 'معتمد']),
            'نموذج التعديل' => fn (Purchase $o) => $this->from('/')->put(route('m.update', ['purchases', $o->id]), ['no' => $o->doc_no, 'date' => $o->date->toDateString(), 'amount' => '100', 'status' => 'معتمد']),
        ];
        $open = [];
        foreach ($doors as $name => $door) {
            $o = $this->order();
            $this->actingAs($boss);
            $door($o);
            if ((string) $o->refresh()->status === 'معتمد') $open[] = $name;
        }
        $this->assertSame([], $open, 'أبوابٌ اعتمد منها أمرَ الشراء ولم يُسأل من هو');
    }

    public function test_امر_شراء_يعتمد_من_الجوال_بلا_تاكيد_الهوية(): void
    {
        $boss = $this->approver('boss@test.local');
        [$one, $two] = [$this->order(), $this->order()];
        $this->flushSession();
        app('auth')->forgetGuards();
        $h = $this->bearer($this->mobileLogin($boss, 'inst-review20-02')['access_token']);

        $this->withHeaders($h)->postJson("/api/mobile/v1/purchases/{$one->id}/actions/status", ['to' => 'معتمد'], ['Idempotency-Key' => 'k-1']);
        $this->withHeaders($h)->patchJson("/api/mobile/v1/purchases/{$two->id}", ['status' => 'معتمد'], ['Idempotency-Key' => 'k-2']);
        $this->assertSame(['بانتظار الاعتماد', 'بانتظار الاعتماد'], [$one->refresh()->status, $two->refresh()->status], 'اعتُمد أمرُ الشراء من التطبيق ولم يُسأل من هو');
    }

    public function test_من_طلبه_يسال_من_هو_ثم_يقال_له_لا_تعتمد_طلبك(): void
    {
        $boss = $this->approver('boss@test.local');
        $ap = $this->workRequest($boss, $this->owner);

        // العقد: «من لا حق له 403 قبل أن يُسأل»
        $this->actingAs($boss)->from('/')->post(route('approvals.approve', $ap->id))->assertForbidden();
    }
}
