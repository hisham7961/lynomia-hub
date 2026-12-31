<?php

namespace Tests\Feature\Review20;

use App\Models\Approval;
use App\Models\User;
use App\Support\Platform\Approvals\ApprovalChain;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\Password;
use Tests\Support\MakesApprovals;
use Tests\TestCase;

/**
 * مراجعةٌ مستقلّة للدفعة ٢٠ — «حسابان يدخل بهما شخصٌ واحدٌ ليسا شخصين». كلُّ اختبارٍ هنا عيبٌ قائم، ويفشل حتى يُصلَح.
 */
class OnePersonTwoAccountsTest extends TestCase
{
    use MakesApprovals;

    private const GIVEN = 'Handed-Over-1!x';

    private const OWN = 'Chosen-Alone-2!x';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->admin = $this->approver('admin@test.local', ['flags' => ['approve' => 1, 'users' => 1]]);
    }

    /** الإداريُّ يضع كلمةَ مرورٍ لغيره من شاشة المستخدمين، ولا يطلب تبديلَها */
    private function gives(User $to): void
    {
        $this->actingAs($this->admin)->put(route('users.update', $to), ['name' => $to->name, 'email' => $to->email, 'role_id' => $to->role_id, 'status' => $to->status,
            'password' => self::GIVEN, '_ask_change' => '0'])->assertSessionHasNoErrors();
        $this->assertSame((string) $this->admin->id, $to->refresh()->password_set_by);
    }

    /** دخولٌ حقيقيّ بالبريد وكلمة المرور */
    private function signsInAs(User $u, string $password): void
    {
        auth()->logout();
        $this->flushSession();
        $this->post(route('login.attempt'), ['email' => $u->email, 'password' => $password]);
        $this->assertSame((string) $u->id, (string) auth()->id(), 'لم يدخل باسمه');
    }

    public function test_من_وضع_كلمتي_حسابين_يطلب_باحدهما_ويعتمد_بالاخر(): void
    {
        [$a, $b] = [$this->approver('a@test.local'), $this->approver('b@test.local')];
        $this->gives($a);
        $this->gives($b);

        // شخصٌ واحد يعرف الكلمتين: يكتب الطلبَ باسم الأوّل ويعتمده باسم الثاني
        $ap = $this->workRequest($a->fresh(), $b);
        $this->signsInAs($b, self::GIVEN);
        $this->post(route('approvals.approve', $ap->id));

        $this->assertSame('معلّق', (string) $ap->refresh()->status, 'اعتمد شخصٌ واحدٌ ما طلبه، بحسابين وضع كلمتيهما');
    }

    public function test_من_وضع_كلمة_صاحب_الخطوة_التالية_ياخذ_خطوتي_السلسلة(): void
    {
        $this->hubSetting('approval.chain_ordered', '1');
        $b = $this->approver('b@test.local');
        $this->actingAs($this->employee);
        $ap = Approval::create(['title' => 'شراءُ طابعة', 'type' => 'مصروف', 'status' => 'معلّق', 'requested_by' => $this->employee->id, 'chain' => [$this->admin->id, $b->id]]);
        $this->assertSame((string) $this->admin->id, $ap->refresh()->turn_id);
        $this->gives($b);

        $this->actingAs($this->admin->fresh())->post(route('approvals.approve', $ap->id))->assertRedirect();
        $this->assertSame((string) $b->id, $ap->refresh()->turn_id);
        $this->signsInAs($b, self::GIVEN);
        $this->post(route('approvals.approve', $ap->id));

        $this->assertSame('معلّق', (string) $ap->refresh()->status, 'أخذ شخصٌ واحدٌ خطوتَي السلسلة المتتابعة: الأولى باسمه والثانيةَ بكلمةٍ وضعها');
    }

    public function test_دور_عند_من_لا_يعتمد_لان_الطالب_وضع_كلمته_لا_يظهر_في_قائمة_المالك(): void
    {
        $this->hubSetting('approval.chain_ordered', '1');
        $b = $this->approver('b@test.local');
        $this->gives($b);
        $this->actingAs($this->admin->fresh());
        $ap = Approval::create(['title' => 'شراءُ طابعة', 'type' => 'مصروف', 'status' => 'معلّق', 'requested_by' => $this->admin->id, 'chain' => [$b->id]]);
        $ap->refresh();
        // الدورُ عنده ولا يقدر أن يعتمد، فيُقال لمالك النظام «يأخذ خطوتَه مالكُ النظام»
        $this->assertSame('they_set_your_password', TwoPeople::oneOf($b->fresh(), $ap));
        $this->assertSame([(string) $this->owner->id], ApprovalChain::waited($ap));

        $this->actingAs($this->owner);
        $this->assertContains((string) $ap->id, hub_approvals_awaiting($this->owner)->pluck('id')->map('strval')->all(), 'ينتظر الطلبُ مالكَ النظام ولا يظهر فيما ينتظره');
    }

    public function test_من_بدل_بريد_زميله_ثم_فتح_رابط_كلمة_المرور_يعتمد_طلبه(): void
    {
        $b = $this->approver('b@test.local');
        $this->gives($b);
        $this->assertSame('you_set_their_password', TwoPeople::oneOf($this->admin->fresh(), [(string) $b->id]));

        // يكتب الإداريُّ بريدَه مكان بريد زميله، ويفتح رابطَ «نسيت كلمة المرور» الذي يصله هو
        $this->actingAs($this->admin->fresh())->put(route('users.update', $b), ['name' => $b->name, 'email' => 'admin.second@test.local', 'role_id' => $b->role_id, 'status' => $b->status])->assertSessionHasNoErrors();
        auth()->logout();
        $token = Password::broker()->createToken($b->fresh());
        $this->post(route('password.update'), ['token' => $token, 'email' => 'admin.second@test.local', 'password' => self::OWN, 'password_confirmation' => self::OWN])->assertRedirect(route('login'));

        $this->signsInAs($b->fresh(), self::OWN);
        $ap = $this->workRequest($b->fresh(), $this->admin);
        $this->actingAs($this->admin->fresh())->post(route('approvals.approve', $ap->id));
        $this->assertSame('معلّق', (string) $ap->refresh()->status, 'زال أثرُ من وضع الكلمة وهو الذي اختار الجديدة، فاعتمد طلبَه');
    }
}
