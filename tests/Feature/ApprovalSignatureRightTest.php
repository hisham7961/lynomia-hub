<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\Company;
use App\Models\ContractSigner;
use App\Models\HubNotification;
use App\Models\Role;
use App\Models\SignRequest;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * **توقيعُ وثيقة الطلب يُحسب حسماً ممّن يحقّ له الحسمُ وحدَه** — كان كلُّ توقيعٍ يعتمد، فيعتمد زميلٌ بلا صلاحيةٍ
 * ما تردّه عنه الشاشة. من البابين الحقيقيين: إنشاءُ الرابط، ثم الفتحُ برمز البريد والتوقيع أو الرفض.
 */
class ApprovalSignatureRightTest extends TestCase
{
    private User $boss;

    private User $writer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->boss = $this->person('boss@test.local', ['approve' => 1]);
        $this->writer = $this->person('writer@test.local');
    }

    private function person(string $mail, array $flags = [], array $more = []): User
    {
        $all = collect(array_keys(config('hub.modules')))->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]])->all();
        $role = Role::create(['name' => 'دور ' . $mail, 'scope' => 'all', 'flags' => $flags, 'matrix' => $all]);

        return User::create($more + ['name' => 'شخص ' . $mail, 'email' => $mail, 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now()]);
    }

    /** طلبُ شراءٍ ينتظر المدير */
    private function request(array $more = []): Approval
    {
        $a = Approval::create($more + ['title' => 'شراءُ طابعة', 'type' => 'مصروف', 'amount' => 1500, 'reason' => 'الحاليةُ تعطّلت',
            'approver_id' => $this->boss->id, 'requested_by' => $this->writer->id, 'status' => 'معلّق']);
        $a->forceFill(['created_by' => $this->writer->id])->saveQuietly();

        return $a->fresh();
    }

    /** رابطُ توقيعٍ ينشئه هذا الشخص؛ وبلا بريدٍ هو المسارُ القديم بكلمة سرّ */
    private function link(Approval $a, User $maker, ?string $mail): SignRequest
    {
        $this->actingAs($maker)->post('/esign', ['title' => 'وثيقة ' . $a->title, 'free_body' => 'أوافق على ما في الطلب.', 'pass' => 'p1234', 'link_module' => 'approvals', 'link_id' => $a->id]
            + ($mail ? ['signers' => json_encode([['name' => 'الموقّع', 'email' => $mail, 'role' => 'موقّع']], JSON_UNESCAPED_UNICODE)] : []));
        auth()->logout();

        return SignRequest::where('link_id', $a->id)->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
    }

    private function sign(Approval $a, User $maker, ?string $mail, bool $refuse = false): string
    {
        $req = $this->link($a, $maker, $mail);
        $s = ContractSigner::where('request_id', $req->id)->orderBy('order')->firstOrFail();
        $s->forceFill(['otp_code' => Hash::make('123456'), 'otp_expires_at' => now()->addMinutes(10)])->save();
        $this->post("/sign/{$s->token}/unlock", $mail ? ['otp' => '123456'] : ['pass' => 'p1234']);
        $refuse
            ? $this->post("/sign/{$s->token}/decline", ['reason' => 'لا ميزانية'])->assertOk()
            : $this->post("/sign/{$s->token}", ['signer_name' => 'الموقّع', 'signature' => 'data:image/png;base64,' . base64_encode(str_repeat('توقيع', 40))])->assertOk();
        $this->assertSame($refuse ? 'رُفض' : 'وُقّع', $req->fresh()->status, 'المقدّمة: التوقيعُ محفوظٌ على وثيقته');

        return (string) $a->fresh()->status;
    }

    public function test_a_colleague_without_the_right_does_not_decide_by_signing(): void
    {
        $this->person('peer@test.local');
        foreach ([$this->writer, $this->owner] as $maker) {
            $this->assertSame('معلّق', $this->sign($this->request(), $maker, 'peer@test.local'), 'اعتُمد بتوقيع من لا يملك الاعتماد');
            $this->assertSame('معلّق', $this->sign($this->request(), $maker, 'peer@test.local', refuse: true), 'رُفض بيد من لا يملك الرفض');
        }
        $this->assertSame('معلّق', $this->sign($this->request(), $this->owner, 'Peer@Test.local'), 'اختلافُ حالة الأحرف لا يجعل صاحبَ الحساب غريباً');
        // والتوقيعُ محفوظ، ويُقال لأصحاب النظام لماذا لم يعتمد به الطلب
        foreach (['%ولم يُعتمد بها الطلب%', '%رُفض توقيع%والطلبُ باقٍ كما هو%'] as $said) {
            $this->assertTrue(HubNotification::where('user_id', $this->owner->id)->where('text', 'LIKE', $said . 'لا يملك حسمَ هذا الطلب%')->exists(), $said);
        }
    }

    public function test_who_the_request_waits_on_decides_by_signing(): void
    {
        $a = $this->request();
        $this->assertSame('معتمد', $this->sign($a, $this->writer, 'boss@test.local'));
        $this->assertSame((string) $this->boss->id, (string) $a->fresh()->decided_by, 'يُعرف من حسمه');
        $this->assertSame('مرفوض', $this->sign($this->request(), $this->writer, 'boss@test.local', refuse: true));
    }

    /** والقرارُ بالتوقيع يبلغ صاحبَ الطلب كما يبلغه القرارُ من الشاشة */
    public function test_who_asked_is_told_what_the_signature_decided(): void
    {
        $told = fn (Approval $a): array => HubNotification::where('user_id', $this->writer->id)->where('record_id', $a->id)->where('kind', 'approval')->orderBy('id')->pluck('text')->all();
        $this->sign($yes = $this->request(), $this->writer, 'boss@test.local');
        $this->assertSame(['اعتُمد طلبك: شراءُ طابعة — بقرار من ' . $this->boss->name], $told($yes));
        $this->sign($no = $this->request(), $this->boss, 'cfo@outside.example', refuse: true);
        $this->assertSame(['رُفض طلبك: شراءُ طابعة — السبب: لا ميزانية — بتوقيع وثيقته'], $told($no));
        $this->person('peer@test.local');
        $this->sign($open = $this->request(), $this->writer, 'peer@test.local');
        $this->assertSame([], $told($open));
    }

    public function test_an_approver_decides_only_what_the_screen_would_let_them(): void
    {
        // معتمِدٌ لا ينتظره الطلب
        $this->person('other@test.local', ['approve' => 1]);
        $this->assertSame('معلّق', $this->sign($this->request(), $this->writer, 'other@test.local'), 'اعتمده من لا ينتظره الطلب');

        // والمطلوبُ منه صار مقيَّداً بشركةٍ أخرى، أو أُوقف، أو انتهى حسابُه
        [$mine, $other] = [Company::create(['name_ar' => 'شركة النخيل']), Company::create(['name_ar' => 'شركة الصفصاف'])];
        $this->boss->forceFill(['companies' => [$other->id]])->save();
        $this->assertSame('معلّق', $this->sign($this->request(['company_id' => $mine->id]), $this->writer, 'boss@test.local'), 'اعتمد طلبَ شركةٍ خارج نطاقه');
        $this->boss->forceFill(['companies' => null, 'company_reach' => 'all', 'status' => 'موقوف'])->save();
        $this->assertSame('معلّق', $this->sign($this->request(), $this->writer, 'boss@test.local'), 'اعتمد بحسابٍ موقوف');
        $this->boss->forceFill(['status' => 'نشط', 'expires_at' => now()->subDays(2)->toDateString()])->save();
        $this->assertSame('معلّق', $this->sign($this->request(), $this->writer, 'boss@test.local'), 'اعتمد بحسابٍ انتهى');
        $this->boss->forceFill(['expires_at' => now()->toDateString()])->save();
        $this->assertSame('معتمد', $this->sign($this->request(), $this->writer, 'boss@test.local'), 'يومُه الأخيرُ له');
    }

    /** من لا حسابَ له يُحسب توقيعُه بحقّ من أرسل إليه الرابط: يحسم الطلبَ بنفسه فله أن يرسله، ومن لا يحسمه لا يفتح له الرابطُ باباً */
    public function test_a_signer_without_an_account_counts_only_through_who_may_decide(): void
    {
        foreach ([null, 'cfo@outside.example'] as $mail) {
            $this->assertSame('معتمد', $this->sign($this->request(), $this->owner, $mail));
            $this->assertSame('معتمد', $this->sign($this->request(), $this->boss, $mail));
            $this->assertSame('مرفوض', $this->sign($this->request(), $this->boss, $mail, refuse: true));
            $this->assertSame('معلّق', $this->sign($this->request(), $this->writer, $mail), 'اعتُمد من رابطٍ أنشأه من لا يحسم');
            $this->assertSame('معلّق', $this->sign($this->request(), $this->person(($mail ?: 'nobody@x.example') . '.maker@test.local', ['approve' => 1]), $mail), 'اعتُمد من رابطِ معتمِدٍ لا ينتظره الطلب');
        }
    }
}
