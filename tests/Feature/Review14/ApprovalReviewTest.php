<?php

namespace Tests\Feature\Review14;

use App\Models\Approval;
use App\Models\Attachment;
use App\Models\ContractSigner;
use App\Models\HubNotification;
use App\Models\Purchase;
use App\Models\SignRequest;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Documents\Esign\EsignFinalizer;
use App\Support\Platform\Approvals\ApprovalChain;
use App\Support\Platform\Approvals\ApprovalChanges;
use App\Support\Platform\Approvals\ApprovalContent;
use App\Support\Platform\ApprovalService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Support\MakesApprovals;
use Tests\TestCase;

/** مراجعةٌ مستقلّة للدفعة ١٤ — الاعتمادُ والسلسلة (E-080 · D-036 · D-037 · D-038). كلُّ اختبارٍ هنا عيبٌ قائم، ويفشل حتى يُصلَح */
class ApprovalReviewTest extends TestCase
{
    use InteractsWithMobileAuth;
    use MakesApprovals;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
    }

    /** طلبُ عملٍ كما يحفظه النموذجُ في الويب: صاحبُه في `created_by` وحدَه */
    private function fromTheForm(User $by, array $more = []): Approval
    {
        $this->actingAs($by)->post(route('m.store', 'approvals'), $more + ['title' => 'شراءُ طابعة', 'type' => 'مصروف', 'amount' => 1500,
            'reason' => 'الطابعةُ الحالية تعطّلت', 'approverId' => $this->owner->id])->assertSessionHasNoErrors();

        return Approval::query()->where('title', 'شراءُ طابعة')->orderBy('id')->firstOrFail();
    }

    private function sign(Approval $ap, User $maker, string $email): SignRequest
    {
        $req = SignRequest::create(['title' => $ap->title, 'body' => 'نص', 'token' => Str::random(48), 'pass' => 'x', 'verify_code' => 'LYN-' . Str::upper(Str::random(8)),
            'doc_hash' => hash('sha256', 'نص'), 'mode' => 'مفرد', 'status' => 'وُقّع', 'link_module' => 'approvals', 'link_id' => $ap->id, 'opts' => [], 'created_by' => $maker->id]);
        ContractSigner::create(['request_id' => $req->id, 'order' => 1, 'role' => 'موقّع', 'name' => 'موقّع', 'email' => $email, 'token' => Str::random(48), 'status' => 'وُقّع']);

        return $req;
    }

    public function test_صاحب_طلب_كتبه_من_النموذج_يراه_في_قائمته_على_الجوال_ولا_تفتح_له_صفحته(): void
    {
        $by = $this->approver('writer@test.local', ['flags' => []]);
        $a = $this->fromTheForm($by);
        $h = $this->bearer($this->mobileLogin($by, 'inst-review-0001')['access_token']);

        $this->withHeaders($h)->getJson('/api/mobile/v1/approvals?mine=1')->assertOk()->assertJsonPath('data.0.id', (string) $a->id);
        $this->withHeaders($h)->getJson('/api/mobile/v1/approvals/' . $a->id)->assertOk();
    }

    public function test_عضو_لاحق_في_السلسلة_يحذف_من_قبله_ثم_يعتمد_وحده(): void
    {
        $this->hubSetting('approval.chain_ordered', '1');
        [$first, $second] = [$this->approver('first@test.local'), $this->approver('second@test.local')];
        $a = $this->workRequest($this->employee, $second, ['chain' => [$first->id, $second->id]]);
        $this->assertSame((string) $first->id, ApprovalChain::turn($a), 'المقدّمة: الدورُ للأوّل');
        $this->assertSame(403, ApprovalService::decide($a->id, 'approve', $second)->status, 'المقدّمة: الثاني لا يسبق الأوّل');

        $this->actingAs($second)->put(route('m.update', ['approvals', $a->id]), ['title' => $a->title, 'type' => $a->type, 'amount' => '1500', 'currency' => 'د.ك',
            'reason' => $a->reason, 'approverId' => $second->id, 'chain' => [$second->id], '_version' => $a->version]);
        $this->actingAs($second);
        ApprovalService::decide($a->id, 'approve', $second);

        $this->assertSame('معلّق', $a->fresh()->status, 'اعتُمد الطلبُ بموافقة الثاني وحدَه، والأوّلُ لم يُسأل');
    }

    public function test_توقيع_زميل_بلا_صلاحية_اعتماد_يعتمد_الطلب(): void
    {
        $by = $this->approver('writer@test.local', ['flags' => []]);
        $peer = $this->approver('peer@test.local', ['flags' => []]);
        $a = $this->workRequest($by);
        $this->assertSame(403, ApprovalService::decide($a->id, 'approve', $peer)->status, 'المقدّمة: من الشاشة لا يحسمه');

        EsignFinalizer::completeLinked($this->sign($a, $by, 'peer@test.local'), 'زميل', Request::create('/'));
        $this->assertSame('معلّق', $a->fresh()->status, 'اعتُمد بتوقيع من لا يملك الاعتماد');
    }

    public function test_اعتماد_يقول_ان_السجل_يطابق_المطلوب_وحقل_القرار_رد_بصمت_ولم_يكتب(): void
    {
        // أمرُ شراءٍ أعدّه المعتمِدُ نفسُه، وزميلُه يطلب نقلَه إلى «معتمد»
        $y = $this->approver('buyer@test.local');
        $this->actingAs($y);
        $po = Purchase::create(['doc_no' => 'PO-1', 'supplier_id' => Supplier::create(['name' => 'مورد'])->id, 'amount' => 90, 'status' => 'مسودة']);
        $po->forceFill(['created_by' => $y->id])->saveQuietly();
        $this->actingAs($this->employee);
        $a = ApprovalService::submit(hub_mod('purchases'), 'purchases', 'e', $po->fresh(), Request::create('/', 'POST', ['status' => 'معتمد']));

        $rows = ApprovalChanges::for($a->fresh(), $y)['rows'];
        $this->assertCount(1, $rows);
        $this->actingAs($y);
        $r = ApprovalService::decide($a->id, 'approve', $y);
        $this->assertSame(['مسودة', 200], [$po->fresh()->status, $r->status], 'المقدّمة: لم تُكتب الحالة');

        $this->assertFalse($rows[0]['applies'], 'الصفحةُ وعدت بأنّ الحالةَ ستُكتب باعتماده');
        $this->assertStringNotContainsString('يطابق المطلوب أصلاً', $r->message);
    }

    public function test_فاتورة_بدلت_بعد_موافقة_الاول_لا_تسقط_موافقته_فيعتمد_ما_لم_يره(): void
    {
        $this->hubSetting('approval.chain_ordered', '1');
        [$first, $second] = [$this->approver('first@test.local'), $this->approver('second@test.local')];
        $a = $this->workRequest($this->employee, $second, ['chain' => [$first->id, $second->id]]);
        $paper = fn (string $sum) => Attachment::create(['module' => 'approvals', 'record_id' => $a->id, 'disk' => 'local', 'path' => 'x/' . $sum . '.pdf',
            'original_name' => 'فاتورة.pdf', 'size' => 10, 'checksum' => hash('sha256', $sum)]);
        $old = $paper('1500');
        $this->actingAs($first);
        $this->assertSame(ApprovalService::STEP, ApprovalService::decide($a->id, 'approve', $first, ['seen_digest' => ApprovalContent::shown($a->fresh())])->code);

        // صاحبُ الطلب يحذف الفاتورةَ التي قرأها الأوّل ويضع غيرَها
        $old->delete();
        $paper('9500');
        $this->actingAs($second);
        ApprovalService::decide($a->id, 'approve', $second, ['seen_digest' => ApprovalContent::shown($a->fresh())]);
        $this->assertSame('معلّق', $a->fresh()->status, 'اعتُمد الطلبُ بموافقتين إحداهما على فاتورةٍ لم تعد فيه');
    }

    public function test_صاحب_دور_اوقف_بعد_ان_وصله_الدور_فلا_ينتظر_الطلب_احدا_عند_المالك(): void
    {
        $this->hubSetting('approval.chain_ordered', '1');
        [$first, $second] = [$this->approver('first@test.local'), $this->approver('second@test.local')];
        $a = $this->workRequest($this->employee, $second, ['chain' => [$first->id, $second->id]]);
        $first->forceFill(['status' => 'موقوف'])->save();

        $this->assertSame([(string) $this->owner->id], ApprovalChain::waited($a->fresh()), 'المقدّمة: لا يأخذ الخطوةَ الآن إلا المالك');
        $this->assertSame([(string) $a->id], array_map('strval', hub_approvals_awaiting($this->owner)->orderBy('id')->pluck('id')->all()),
            'الطلبُ عالقٌ ولا يظهر في ما ينتظر المالك');
    }

    public function test_تعديل_قرئ_قبل_الاعتماد_وحفظ_بعده_يبدل_المبلغ_المعتمد_ولا_يعيد_الطلب_الى_الانتظار(): void
    {
        $this->hubSetting('approval.reopen_on_change', '1');
        $boss = $this->approver('boss@test.local');
        $a = $this->workRequest($this->employee, $boss, ['amount' => 100]);

        // بين قراءة طلبِ التعديل للسجل وحفظه يعتمده المعتمِد: لا قفلَ ولا سؤالَ عن النسخة عند الكتابة
        $done = false;
        Approval::retrieved(function (Approval $x) use (&$done, $a, $boss) {
            if ($done || $x->id !== $a->id) return;
            $done = true;
            $this->assertSame(200, ApprovalService::decide($a->id, 'approve', $boss)->status);
        });
        $this->actingAs($this->employee)->put(route('m.update', ['approvals', $a->id]), ['title' => $a->title, 'type' => $a->type, 'amount' => '9000',
            'currency' => 'د.ك', 'reason' => $a->reason, 'approverId' => $boss->id, '_version' => $a->version]);

        $now = $a->fresh();
        $this->assertTrue($done);
        $this->assertNotSame(['معتمد', '9000.000'], [$now->status, (string) $now->amount], 'معتمدٌ بتسعة آلافٍ ومن اعتمده رأى مئة');
    }

    public function test_صاحب_طلب_متتابع_لا_تقول_له_بوابته_عند_من_الدور(): void
    {
        $this->hubSetting('approval.chain_ordered', '1');
        $first = $this->approver('first@test.local', [], ['name' => 'صاحبةُ الدور']);
        $a = $this->workRequest($this->employee, $second = $this->approver('second@test.local'), ['chain' => [$first->id, $second->id]]);
        $this->assertSame((string) $first->id, ApprovalChain::turn($a), 'المقدّمة: الدورُ للأولى');

        $page = strip_tags((string) $this->actingAs($this->employee)->get(route('portal.me'))->assertOk()->getContent());
        $this->assertTrue(str_contains($page, 'طلباتي المعلّقة'), 'المقدّمة: الطلبُ في بوّابته');
        $this->assertTrue(str_contains($page, 'الدورُ الآن: صاحبةُ الدور'), 'تقول له «ينتظر القرار» ولا تقول عند من: السطرُ مكتوبٌ والاستعلامُ لا يقرأ meta');
    }

    public function test_فرق_بعد_اول_الستمئة_حرف_لا_تعرضه_صفحة_القرار_ويعتمده_من_ضغط_فيها(): void
    {
        $same = str_repeat('بندُ العقد كما هو. ', 45);
        $t = $this->aTask(['desc' => $same . 'والقيمةُ مئةُ دينار']);
        $a = $this->protectedEdit($this->employee, $t, ['desc' => $same . 'والقيمةُ ألفُ دينار'], ['desc']);
        $reader = $this->approver('reads@test.local');

        $page = html_entity_decode((string) $this->actingAs($reader)->get(route('m.show', ['approvals', $a->id]))->assertOk()->getContent());
        $this->assertTrue(str_contains($page, 'اعتماد وتنفيذ'), 'المقدّمة: له أن يعتمد من هذه الصفحة');
        $this->assertTrue(str_contains($page, 'والقيمةُ ألفُ دينار'), 'الخانتان متطابقتان أمامه (٦٠ حرفاً، و٦٠٠ عند المرور بالفأرة) ولا سبيلَ في الصفحة إلى الباقي');
    }

    public function test_اطفاء_مهلة_الطلبات_لا_يوقف_سقوط_ما_ختم_بها(): void
    {
        $this->hubSetting('approval.expire_days', '3');
        $a = $this->workRequest($this->employee, $boss = $this->approver('late@test.local'));
        $this->hubSetting('approval.expire_days', '0');
        $this->travel(5)->days();

        $this->actingAs($boss);
        $this->assertSame(ApprovalService::APPROVED, ApprovalService::decide($a->id, 'approve', $boss)->code, 'المهلةُ مطفأةٌ منذ خمسة أيام والطلبُ يسقط بها، ولا تقول الشاشةُ ذلك');
    }

    public function test_طلب_كتب_من_النموذج_يعتمد_ويقال_ابلغ_الطالب_ولم_يبلغه_شيء(): void
    {
        $by = $this->approver('writer@test.local', ['flags' => []]);
        $a = $this->fromTheForm($by);
        $this->actingAs($this->owner)->post(route('approvals.approve', $a->id))->assertRedirect()->assertSessionHas('ok', 'اعتُمد الطلب وأُبلغ الطالب');

        $this->assertSame('معتمد', $a->fresh()->status);
        $this->assertNotSame(0, HubNotification::where('user_id', $by->id)->where('record_id', $a->id)->where('text', 'like', '%اعتُمد%')->count(),
            'صاحبُه في created_by وحدَه، فلم يبلغه القرار');
    }
}
