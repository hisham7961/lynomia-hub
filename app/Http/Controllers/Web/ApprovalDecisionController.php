<?php

namespace App\Http\Controllers\Web;

use App\Support\Access\CompanyAuthority;
use App\Support\Platform\ApprovalResult;
use App\Support\Platform\Approvals\ApprovalLife;
use App\Support\Platform\ApprovalService;
use App\Support\Security\StepUp;
use Illuminate\Http\Request;

/**
 * حسم الموافقات المُلزِمة: الاعتماد يُنفّذ العملية المؤجلة (تعديل بالحمولة المخزنة أو حذف)،
 * والرفض يوقفها — وفي الحالين يُشعَر طالب التنفيذ.
 *
 * **المنطقُ في `App\Support\Platform\ApprovalService` (Mobile Readiness · الطور D · Critic F2):**
 * المعاملةُ وقفلُ الصفّ وحارسُ التقادم وإعادةُ الحمولة وإشعارُ الطالب صارت في خدمةٍ
 * مشتركةٍ يستدعيها الويبُ والجوالُ معاً — فلا يُنسخ منطقُ الأعمال ولا يُستدعى معالجُ
 * الويب (الذي يعيد 302) من الجوال. وهذا المتحكّم يترجم نتيجةَ الخدمة (`ApprovalResult`)
 * إلى إعادةِ التوجيه ورسالةِ الجلسة **كما كان تماماً** (سلوكُ الويب حرفاً بحرف).
 *
 * يبقى وارثاً `ModuleController` (لا يزال fill/queueApproval يسكنان فيه لباقي المسارات).
 */
class ApprovalDecisionController extends ModuleController
{
    public function approve(Request $r, string $id)
    {
        if (StepUp::forApprovals() && (hub_approver() || CompanyAuthority::approver(auth()->user())) && ($stop = hub_require_stepup())) return $stop;

        return $this->renderDecision(
            ApprovalService::decide($id, 'approve', auth()->user(), ['seen' => $r->input('seen'), 'seen_digest' => $r->input('seen_digest'), 'seen_step' => $r->input('seen_step')]));
    }

    public function reject(Request $r, string $id)
    {
        return $this->renderDecision(
            ApprovalService::decide($id, 'reject', auth()->user(),
                ['note' => $r->input('note'), 'seen' => $r->input('seen'), 'seen_digest' => $r->input('seen_digest')])
        );
    }

    /** صاحبُ الطلب يسحبه قبل أن يُحسم */
    public function withdraw(Request $r, string $id)
    {
        $r->validate(['note' => ['nullable', 'string', 'max:500']]);

        return $this->renderDecision(ApprovalLife::withdraw($id, auth()->user(), $r->input('note')));
    }

    /** استرجاعُ قرارٍ لم يُنفَّذ به شيء ولم يُبنَ عليه */
    public function takeBack(Request $r, string $id)
    {
        $d = $r->validate(['reason' => ['required', 'string', 'min:3', 'max:500']], [], ['reason' => 'سبب الاسترجاع']);

        return $this->renderDecision(ApprovalLife::takeBack($id, auth()->user(), $d['reason']));
    }

    /**
     * ترجمةُ نتيجةِ الخدمة إلى عرضِ الويب — **حرفاً بحرف** كما كان المعالجُ الأصليّ:
     *  · تقادمٌ أو مهلةٌ انتهت ⇒ `back()->withErrors` (رسالةُ جلسة، لم يُنفَّذ شيء).
     *  · اعتمادٌ/خطوةٌ/رفضٌ/سحبٌ/استرجاعٌ ⇒ `back()->with('ok', …)` برسالته.
     *  · ممنوعٌ/محسومٌ سلفاً/غيرُ قابلٍ للتنفيذ ⇒ `abort($status, $message)` بالرمز نفسِه.
     */
    protected function renderDecision(ApprovalResult $res)
    {
        return match ($res->code) {
            ApprovalService::VERSION_CONFLICT,
            ApprovalService::EXPIRED          => back()->withErrors(['approval' => $res->message]),
            ApprovalService::APPROVED,
            ApprovalService::REJECTED,
            ApprovalService::STEP,
            ApprovalService::WITHDRAWN,
            ApprovalService::TAKEN_BACK       => back()->with('ok', $res->message),
            default                           => abort($res->status, $res->message),
        };
    }
}
