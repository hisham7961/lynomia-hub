<?php

namespace Tests\Feature\Platform;

use App\Models\Approval;
use App\Models\ContractSigner;
use App\Models\SignRequest;
use App\Models\User;
use App\Support\Documents\Esign\EsignFinalizer;
use App\Support\Platform\ApprovalService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\Support\MakesApprovals;
use Tests\TestCase;

/** E-080: معدُّ الطلب لا يعتمده، ولا يُعتمد غيرُ ما عُرض، والتغيّرُ يُسقط الحسم. */
class ApprovalContentTest extends TestCase
{
    use MakesApprovals;

    // ── عيوبٌ كانت قائمة ──

    public function test_restoring_an_old_version_never_reopens_a_decided_request(): void
    {
        $this->seedCore();
        $t = $this->aTask();
        $ap = $this->protectedEdit($this->employee, $t, ['status' => 'قيد التنفيذ'], ['status']);
        $this->actingAs($this->owner);
        $this->assertTrue(ApprovalService::decide($ap, 'approve', $this->owner)->decided());

        $this->post(route('m.version.restore', ['approvals', $ap->id, 1]));
        $after = $ap->fresh();
        $this->assertSame('معتمد', $after->status, 'استعادةُ نسخةٍ أعادت طلباً نُفّذ إلى الانتظار، فيُنفَّذ مرّتين');
        $this->assertNotNull($after->decided_at);
        $this->assertSame((string) $this->owner->id, (string) $after->decided_by);

        // ومن يملك التعديلَ دون الملكيّة لا يمحو أثرَ القرار ولا الحمولة
        $this->actingAs($this->employee)->post(route('m.version.restore', ['approvals', $ap->id, 1]));
        $this->assertSame((string) $this->owner->id, (string) $ap->fresh()->decided_by);
        $this->assertSame(['status' => 'قيد التنفيذ'], (array) $ap->fresh()->payload);
    }

    public function test_a_field_hidden_from_the_approver_is_not_shown_to_them(): void
    {
        $this->seedCore();
        $t = $this->aTask(['description' => 'التفصيلُ الحاليّ 918273']);
        $ap = $this->protectedEdit($this->employee, $t, ['title' => 'عنوانٌ جديد', 'desc' => 'تفصيلٌ مطلوب 645546'], ['title', 'desc']);
        $blind = $this->approver('blind@test.local', ['field_rules' => ['tasks' => ['desc' => 'hide']]]);

        $html = $this->actingAs($blind)->get("/m/approvals/{$ap->id}")->assertOk()->getContent();
        $this->assertMaskedValueAbsent($html, '918273', 'القيمةُ الحاليّة لحقلٍ محجوبٍ عُرضت على معتمِدٍ لا يراه');
        $this->assertMaskedValueAbsent($html, '645546', 'القيمةُ المطلوبة لحقلٍ محجوبٍ عُرضت على معتمِدٍ لا يراه');
        $this->assertStringContainsString('عنوانٌ جديد', $html);
        // ومن يراه يراه
        $this->assertStringContainsString('645546', (string) $this->actingAs($this->owner)->get("/m/approvals/{$ap->id}")->getContent());
    }

    public function test_custom_fields_survive_and_are_shown_when_a_request_touches_them(): void
    {
        $this->seedCore();
        $this->hubSetting('custom.fields', json_encode(['tasks' => [
            ['key' => 'po_no', 'label' => 'رقمُ أمر العميل', 'type' => 'text'], ['key' => 'urgent', 'label' => 'عاجل', 'type' => 'bool']]]));
        $t = $this->aTask();
        $t->forceFill(['custom' => ['po_no' => 'PO-774411', 'urgent' => true]])->save();

        // طلبٌ على الحالة وحدَها: ما لم يُذكر فيه لا يُمحى
        $ap = $this->protectedEdit($this->employee, $t, ['status' => 'قيد التنفيذ'], ['status']);
        $this->actingAs($this->owner);
        $this->assertTrue(ApprovalService::decide($ap, 'approve', $this->owner)->decided());
        $custom = (array) $t->fresh()->custom;
        $this->assertSame('PO-774411', $custom['po_no'] ?? null, 'اعتمادُ تغيير الحالة محا حقلاً مخصّصاً لم يذكره الطلب');
        $this->assertTrue((bool) ($custom['urgent'] ?? false));

        // وطلبٌ يغيّرها يُري المعتمدَ ما سيتغيّر
        $ap2 = $this->protectedEdit($this->employee, $t, ['custom' => ['po_no' => 'PO-990022', 'urgent' => '1']], ['custom']);
        $html = (string) $this->actingAs($this->owner)->get("/m/approvals/{$ap2->id}")->assertOk()->getContent();
        $this->assertStringContainsString('رقمُ أمر العميل', $html, 'يُنفَّذ باعتماده تغييرٌ لا تعرضه الصفحة');
        $this->assertStringContainsString('PO-990022', $html);
    }

    // ── بابُ التوقيع ──

    private function signFor(Approval $ap, User $by, ?string $email = null): SignRequest
    {
        $this->actingAs($by);
        $req = SignRequest::create(['title' => 'اعتماد: ' . $ap->title, 'body' => 'نص', 'token' => Str::random(48), 'pass' => 'x',
            'verify_code' => 'LYN-' . Str::upper(Str::random(8)), 'doc_hash' => hash('sha256', 'نص'), 'mode' => 'مفرد', 'status' => 'وُقّع',
            'link_module' => 'approvals', 'link_id' => $ap->id, 'opts' => [], 'created_by' => $by->id]);
        ContractSigner::create(['request_id' => $req->id, 'order' => 1, 'role' => 'موقّع', 'name' => 'موقّع', 'email' => $email,
            'token' => Str::random(48), 'status' => 'وُقّع']);

        return $req;
    }

    public function test_the_author_cannot_approve_their_own_request_by_signing_it(): void
    {
        $this->seedCore();
        $me = $this->approver('me@test.local');
        $ap = $this->workRequest($me);
        // أنشأ طلبَ التوقيع لنفسه ووقّعه ببريده
        EsignFinalizer::completeLinked($this->signFor($ap, $me, 'me@test.local'), 'أنا', Request::create('/'));
        $this->assertSame('معلّق', $ap->fresh()->status, 'اعتمد صاحبُ الطلب طلبَه من باب التوقيع');

        // وبلا بريدٍ يعرّف الموقّع: من أنشأ الرابط هو صاحبُ الطلب
        EsignFinalizer::completeLinked($this->signFor($ap, $me), 'فلان', Request::create('/'));
        $this->assertSame('معلّق', $ap->fresh()->status, 'اعتمد طلبَه بتوقيعٍ لا يُعرف صاحبُه من رابطٍ أنشأه هو');

        // وتوقيعُ غيره يعتمده كما كان، ويُعرف من حسمه
        $boss = $this->approver('boss@test.local');
        EsignFinalizer::completeLinked($this->signFor($ap, $me, 'boss@test.local'), 'المدير', Request::create('/'));
        $this->assertSame('معتمد', $ap->fresh()->status);
        $this->assertSame((string) $boss->id, (string) $ap->fresh()->decided_by);
    }
}
