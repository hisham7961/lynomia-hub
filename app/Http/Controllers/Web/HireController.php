<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Candidate;
use App\Models\Employee;

/**
 * تعيين المرشح بنقرة: كانت «تم التعيين» تنشئ مهمة تجهيزٍ فقط ويُعاد إدخال
 * بيانات الموظف يدوياً — على نمط ترقية الفكرة لمشروع، ينشأ الملف الوظيفي
 * من بيانات المرشح ويُربط الطرفان (idempotent عبر meta).
 */
class HireController extends Controller
{
    public function hire(\Illuminate\Http\Request $r, string $id)
    {
        abort_unless(hub_can(auth()->user(), 'recruit', 'e'), 403, 'التعيين يتطلب صلاحية تعديل التوظيف');
        abort_unless(hub_can(auth()->user(), 'hr', 'a'), 403, 'التعيين يتطلب صلاحية إضافة ملفات وظيفية');
        $c = hub_scope(Candidate::query(), 'recruit')->findOrFail($id);

        $meta = (array) ($c->meta ?? []);
        if (! empty($meta['employee_id']) && Employee::find($meta['employee_id'])) {
            return redirect()->route('m.show', ['hr', $meta['employee_id']])
                ->with('ok', 'عُيّن من قبل — هذا ملفه الوظيفي');
        }

        // حارسُ الدور وتأكيدُ الهويّة قبل المعاملة: لا يُعيَّن أحدٌ ثم يُردّ طلبُ حسابه
        $role = \App\Models\Role::find(hub_str($r->input('role_id', '')));
        if ($role && \App\Support\Workforce\Staff::mayOpenAccounts()) {
            \App\Support\Security\Escalation::guardAssign(auth()->user(), $role);
            if (\App\Support\Security\Escalation::sensitive($role)
                && ($resp = hub_require_stepup(route('m.show', ['recruit', $c->id], false)))) return $resp;
        }

        // **التعيينُ ذرّيّ** (v2.319): كان `Employee::create` ثمّ فتحُ الحساب ثمّ
        // كتابةُ `meta['employee_id']` — وهو **حارسُ عدم التكرار** نفسُه. فتعثُّرٌ
        // بينهما يترك ملفاً وظيفياً يتيماً وحارساً لم يُكتب، فالتعيينُ التالي
        // يُنشئ ملفاً ثانياً للمرشح نفسه. المعاملةُ تجعلها كلاً أو لا شيء.
        [$emp, $temp] = \Illuminate\Support\Facades\DB::transaction(function () use ($c, $r, $meta) {
        $emp = Employee::create([
            'name' => $c->name,
            'title' => $c->job,
            'dept' => $c->dept,
            'email' => $c->email,
            'phone' => $c->phone,
            'salary' => is_numeric($c->expect) ? (float) $c->expect : null,
            'hired' => now()->toDateString(),
            'status' => 'نشط',
            'company_id' => $c->company_id,
            'notes' => 'عُيّن من مسار التوظيف — مرشح ' . $c->name,
        ]);

        /*
         * **حسابُ النظام مع التعيين لا بعده بأسبوع**: كان التعيين يُنشئ الملف
         * الوظيفي وحده، فيبقى الموظف الجديد بلا حساب حتى يتذكّر أحدهم — ولا
         * أحد يراجع صلاحياته لأن لا شيء يُنبّه. الآن: دورٌ يُختار لحظة التعيين،
         * وكلمةُ مرورٍ مؤقتة تُعرض مرةً واحدة، و**إشعارٌ لكل من يدير المستخدمين
         * لمراجعة الصلاحيات**. وحارس التصعيد نفسه يسري: الملكية لا يمنحها إلا مالك.
         */
        /*
         * سكّةٌ واحدة للطرفين: App\Support\Workforce\Staff. كان الشرط هنا نسخةً ثانية —
         * و`$roleId && hub_can(users,'v') || $roleId && hub_flag(users)` تُقرأ
         * **بالأسبقية** فتُجيز فتحَ حسابٍ لمن يملك **عرض** المستخدمين وحده.
         * العرضُ ليس المنح. الرايةُ وحدها تفتح الحسابات، ويفرضها الرافد نفسه.
         */
        $temp = null;
        $roleId = hub_str($r->input('role_id', ''));
        // والبوّابةُ واحدةٌ في Staff (الجولة 2 · G15): المالك، أو رايةُ إدارةِ المستخدمين
        // كما كان، أو مفتاحُ `hr:staffAccounts` — فمن يُعيّن يفتح الحسابَ في الحركة
        // نفسِها بدل أن ينتظر رابعاً. الرافدُ نفسُه يفرضها ثانيةً فلا نسخةَ تتفرّق.
        if ($roleId !== '' && \App\Support\Workforce\Staff::mayOpenAccounts()) {
            $temp = \App\Support\Workforce\Staff::makeAccount($emp, $roleId);
        }

        $c->stage = 'تم التعيين';
        $c->meta = $meta + ['employee_id' => $emp->id];
        $c->save();

            return [$emp, $temp];
        });

        \App\Support\Platform\FlowRunner::fire('status', 'recruit', $c, 'تم التعيين');
        hub_audit('تعيين مرشح', 'recruit', $c->id, $c->name);

        $msg = '🎉 عُيّن المرشح — أكمل ملفه الوظيفي (الراتب والإقامة والعهدة)';
        if ($temp) {
            // تُعرض مرةً واحدة: لا تُخزَّن ولا تُرسَل بريداً — سلّمها بيدك
            $msg .= ' · أُنشئ حسابه، وكلمة المرور المؤقتة: ' . $temp . ' (تُعرض مرةً واحدة — يبدّلها عند أول دخول)';
        }

        return redirect()->route('m.show', ['hr', $emp->id])->with('ok', $msg);
    }
}
