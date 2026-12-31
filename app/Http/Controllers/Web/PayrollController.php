<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Support\Finance\JournalPosting;
use App\Support\Platform\Modules\FieldMask;
use App\Support\Platform\TwoPeople;
use Illuminate\Http\Request;

/**
 * مسيّر الرواتب الحقيقي: كانت الوحدة عنواناً وإجمالياً يُكتب بالإصبع بلا
 * سطر منطقٍ واحد في المشروع كله. التوليد يبني سطراً لكل موظفٍ نشط من راتبه
 * وبدلاته، والاعتماد يقفل المسيّر ويولّد قيد يومية (خلف إعداد الترحيل الآلي)،
 * والصرف يختم تاريخه.
 */
class PayrollController extends Controller
{
    public function act(Request $r, string $id)
    {
        abort_unless(hub_can(auth()->user(), 'payroll', 'e'), 403, 'إجراءات المسيّر تتطلب صلاحية تعديل الرواتب');
        $run = hub_scope(PayrollRun::query(), 'payroll')->findOrFail($id);

        return match (hub_str($r->input('do'))) {
            'generate' => $this->generate($run),
            'adjust'   => $this->adjust($r, $run),
            'approve'  => $this->approve($run),
            'pay'      => $this->pay($run),
            default    => abort(422),
        };
    }

    /**
     * تعديلات المسودة: إضافي/خصم/سلفة لكل سطر. كانت الأعمدة معروضةً في الشاشة
     * ومخزَّنةً في الجدول **بلا مسار إدخالٍ إطلاقاً**، و`net` يتجاهلها — فالمحاسب
     * لا يستطيع إدخال خصمٍ ولا سلفة، ولو أمكنه لما دخلت الصافي ولا القيد.
     * الصافي = الأساسي + البدلات + الإضافي − الخصم − السلفة، والإجمالي من السطور.
     */
    protected function adjust(Request $r, PayrollRun $run)
    {
        abort_unless($run->status === 'مسودة' || blank($run->status), 422,
            'المسيّر ' . $run->status . ' — التعديل على المسودة فقط');

        $lines = PayrollLine::where('run_id', $run->id)->orderBy('id')->get();
        abort_if($lines->isEmpty(), 422, 'ولّد سطور المسيّر أولاً');

        // التحقق على الكل قبل كتابة أي سطر — لا كتابة نصفية عند رفض سطرٍ لاحق
        $dirty = [];
        // والصافي السالبُ يُحسب منه الراتبُ لمن حُجب عنه
        $blind = FieldMask::hidden('payroll', ['total', 'currency']) || FieldMask::hidden('hr', 'salary');
        foreach ($lines as $l) {
            // **سقفٌ عدديّ من العمود نفسه** (v2.318): كان `round((float)…)` وحده،
            // فقيمةٌ تسع العمود (`decimal(16,3)`) تُفيض `net` أو مجموعَ المسيّر
            // فترمي MySQL `22003` غيرَ ملتقطة — ٥٠٠ على مسارٍ مصادَق، ونصُّ
            // الاستعلام وقيمُ الربط يُخزَّنان في مركز الأخطاء. والحدُّ يُطبَّق قبل
            // أيّ كتابة (الحلقةُ كلُّها تحقُّقٌ ثمّ كتابة).
            $cap = (float) (hub_col_num_max('payroll_lines', 'net') ?? 9999999999999.999);
            $val = function (string $k) use ($r, $l, $cap) {
                $raw = data_get($r->input($k), $l->id);
                if ($raw === null || $raw === '') return null;                 // لم يُرسَل — يبقى كما هو
                $n = hub_num($raw);
                abort_unless($n !== null, 422, 'قيمة تعديلٍ ليست رقماً');
                abort_if($n < 0, 422, 'قيمة التعديل لا تكون سالبة — الخصم يُدخل موجباً في خانته');
                abort_if($n > $cap, 422, 'قيمة التعديل تتجاوز ما يسعه الحقل — راجع الرقم');
                return round($n, 3);
            };
            $ot = $val('ot') ?? (float) $l->overtime;
            $de = $val('de') ?? (float) $l->deduct;
            $ad = $val('ad') ?? (float) $l->advance;
            $net = round((float) $l->base + (float) $l->allow + $ot - $de - $ad, 3);
            abort_if($net < 0, 422,
                'الخصومات والسلف تتجاوز مستحق السطر' . ($blind ? '' : ' (' . \App\Support\Finance\Currency::format($net, $run->currency) . ')') . ' — لا صافي سالب في مسيّر');
            abort_if($net > $cap, 422, 'صافي السطر يتجاوز ما يسعه الحقل — راجع التعديلات');
            $dirty[$l->id] = ['overtime' => $ot, 'deduct' => $de, 'advance' => $ad, 'net' => $net];
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($lines, $dirty, $run) {
            foreach ($lines as $l) $l->update($dirty[$l->id]);
            $run->total = array_sum(array_column($dirty, 'net'));
            TwoPeople::stamp($run, 'prepared_by', auth()->user(), add: true);   // من أعدّ الأرقام لا يعتمدها
            $run->save();
        });
        hub_audit('تعديل مسيّر', 'payroll', $run->id,
            $run->name . ' — إجمالي ' . \App\Support\Finance\Currency::format($run->total, $run->currency));

        return back()->with('ok', '💾 حُفظت التعديلات — الإجمالي الجديد ' . FieldMask::text('payroll', 'total', \App\Support\Finance\Currency::format($run->total, $run->currency)));
    }

    /** التوليد على المسودة فقط — يعاد بأمان: يمسح السطور ويبنيها من جديد */
    protected function generate(PayrollRun $run)
    {
        abort_unless($run->status === 'مسودة' || blank($run->status), 422,
            'المسيّر ' . $run->status . ' — التوليد على المسودة فقط');

        // hub_scope على استعلام الموظفين: كان خاماً، فتشغيلةٌ بلا company_id
        // تسحب موظفي كل الشركات — ومنشئٌ معزولٌ بشركةٍ يسحب من لا يراهم ويخلط
        // عملاتهم في مجموعٍ وقيدٍ واحد. النطاق يحصر السحب بما يراه المنشئ.
        $emps = hub_scope(Employee::query(), 'hr')
            ->whereNull('deleted_at')
            // **NULL NOT IN (…) يُقيَّم «مجهولاً» لا «صحيحاً»** على المحرّكين معاً،
            // فموظفٌ بحالةٍ فارغة كان يسقط من كلّ مسيّرٍ صامتاً: راتبٌ لا يُصرَف
            // ولا رسالةَ تقول لماذا. «بلا حالة» ليست «منتهيةَ خدمته».
            ->where(fn ($q) => $q->whereNull('status')
                ->orWhereNotIn('status', ['منتهية خدمته', 'مستقيل', 'موقوف']))
            ->when($run->company_id, fn ($q) => $q->where('company_id', $run->company_id))
            ->orderBy('name')->get();
        abort_if($emps->isEmpty(), 422, 'لا موظفين نشطين لهذا النطاق — أضف ملفاتهم الوظيفية أولاً');

        // عملةٌ واحدة للتشغيلة: تشغيلةٌ بلا شركةٍ محدَّدة قد تضمّ موظفي شركاتٍ
        // بعملاتٍ مختلفة، فيُجمع الإجمالي والقيد على عملاتٍ غير متجانسة — كذبةُ
        // رقمٍ واحد. نرفضها ونطلب تحديد شركة التشغيلة كي تتوحّد العملة. (تشغيلةٌ
        // بشركةٍ محدَّدة موحّدةُ العملة سلفاً فلا يمسّها الحارس.)
        if (blank($run->company_id)) {
            $def = trim((string) setting('app.currency', ''));
            $curs = \App\Models\Company::whereIn('id', $emps->pluck('company_id')->filter()->unique()->all())
                ->pluck('currency')->map(fn ($c) => trim((string) $c) ?: $def);
            if ($emps->whereNull('company_id')->isNotEmpty()) $curs = $curs->push($def);
            $distinct = $curs->filter()->unique()->values();
            abort_if($distinct->count() > 1, 422,
                'تشغيلةٌ بلا شركة تجمع موظفين بعملاتٍ مختلفة (' . $distinct->implode('، ')
                . ') في مجموعٍ واحد — حدّد شركةَ التشغيلة كي تتوحّد العملة');
        }

        PayrollLine::where('run_id', $run->id)->delete();
        $total = 0.0;
        foreach ($emps as $e) {
            $base = (float) ($e->salary ?? 0);
            $allow = (float) ($e->allow ?? 0);
            $net = $base + $allow;
            $total += $net;
            PayrollLine::create(['run_id' => $run->id, 'emp_id' => $e->id,
                'base' => $base, 'allow' => $allow, 'net' => $net]);
        }

        $run->total = $total;
        TwoPeople::stamp($run, 'prepared_by', auth()->user(), add: true);
        $run->save();
        hub_audit('توليد مسيّر', 'payroll', $run->id, $run->name . ' — ' . $emps->count() . ' موظفاً');

        return back()->with('ok', '🧾 وُلّد المسيّر: ' . $emps->count() . ' موظفاً بإجمالي ' . FieldMask::text('payroll', 'total', \App\Support\Finance\Currency::format($total, $run->currency))
            . ' — عدّل السطور إن لزم ثم اعتمده');
    }

    private static function undecided(PayrollRun $run): void
    {
        abort_unless($run->status === 'مسودة' || blank($run->status), 422, 'المسيّر ' . $run->status . ' أصلاً');
    }

    /** الاعتماد يقفل التوليد ويولّد قيد الرواتب (خلف إعداد الترحيل الآلي) */
    protected function approve(PayrollRun $run)
    {
        // اعتمادُ الرواتبِ الدقيق (payroll.approve) أو رايةُ الاعتمادِ الجامعة (توافقٌ خلفيّ)
        abort_unless(hub_can(auth()->user(), 'payroll', 'approve') || hub_approver(), 403,
            'اعتماد المسيّرات للمالكين وحاملي صلاحية اعتماد الرواتب');
        self::undecided($run);   // ما حُسم يُقال إنه حُسم قبل أن تُطلب كلمةُ المرور

        // معاملةٌ على صفٍّ مقفول: فحصُ الحالة + القلب + القيد يقرأ الحالة المُثبَتة
        // لا نسخةً قديمة في الذاكرة — فنقرتان متزامنتان (نقر مزدوج/تبويبان/معتمدان)
        // تتسلسلان فلا يُرحَّل قيدُ الرواتب مرتين (مصروفٌ مضاعف في الدفتر)، على نمط
        // FinController::pay و ApprovalDecisionController المقفولَين. القيدُ نفسه بلا
        // حاجزِ فرادةٍ في القاعدة (doc_no غير فريد)، فالقفلُ هو الحاجز.
        \Illuminate\Support\Facades\DB::transaction(function () use (&$run) {
            $run = PayrollRun::whereKey($run->getKey())->lockForUpdate()->firstOrFail();
            self::undecided($run);
            abort_if(($why = TwoPeople::whyNot(auth()->user(), $run)) !== null, 403, (string) $why);
            abort_if((float) $run->total <= 0 || ! PayrollLine::where('run_id', $run->id)->exists(), 422,
                'ولّد سطور المسيّر أولاً — لا يُعتمد مسيّر فارغ');

            // الإجمالي مشتقٌّ من مجموع السطور: إن خالفه الحقلُ المخزّن (تلاعبٌ مباشر
            // في القاعدة أو تعديلٌ التفَّ على القفل) لا يُرحَّل قيدٌ يبني على رقمٍ
            // مختلَق — أعِد التوليد. والقيدُ يبني على المجموع لا على الحقل.
            $sum = (float) PayrollLine::where('run_id', $run->id)->sum('net');
            abort_if(abs($sum - (float) $run->total) > 0.005, 422,
                'إجمالي المسيّر (' . FieldMask::text('payroll', 'total', \App\Support\Finance\Currency::format($run->total, $run->currency)) . ') يخالف مجموع سطوره ('
                . FieldMask::text('payroll', 'total', \App\Support\Finance\Currency::format($sum, $run->currency)) . ') — أعِد توليد المسيّر قبل اعتماده');
            $run->total = $sum;

            $run->status = 'معتمد';
            $run->save();
            $this->autoJournal($run);
        });
        hub_audit('اعتماد مسيّر', 'payroll', $run->id, (string) $run->name);

        return back()->with('ok', '✅ اعتُمد المسيّر — سجّل الصرف عند التحويل الفعلي');
    }

    protected function pay(PayrollRun $run)
    {
        abort_unless($run->status === 'معتمد', 422, 'اعتمد المسيّر أولاً ثم سجّل صرفه');
        $run->status = 'مدفوع';
        $run->pay_date = now()->toDateString();
        $run->save();

        return back()->with('ok', '💸 سُجّل صرف المسيّر بتاريخ اليوم');
    }

    /**
     * قيد رواتب موزون: مدين مصروفات، دائن صندوق/بنك — من خريطة finance.accounts.
     *
     * (TECH_DEBT #29) عبر المحرّك الواحد `JournalPosting::postBalanced` — ورابطُ المصدر
     * `(payroll, id, approval)` يجعل المسيّرَ الواحدَ قيداً واحداً مهما أُعيد اعتمادُه (مسيّرٌ
     * أُرجع إلى المسودة ثم اعتُمد كان يُرحّل مصروفَ رواتبٍ ثانياً في دفترٍ مقفول).
     */
    protected function autoJournal(PayrollRun $run): void
    {
        if (! JournalPosting::enabled()) return;
        try {
            $map = JournalPosting::accountsMap();
            // حلٌّ مُحصَّرٌ بالشركة ثم بترتيب id (لا قرعة)
            $exp = JournalPosting::resolveAccount($map['exp'] ?? null, $run->company_id);
            $cash = JournalPosting::resolveAccount($map['bank'] ?? null, $run->company_id)
                ?: JournalPosting::resolveAccount($map['cash'] ?? null, $run->company_id);
            if (! $exp || ! $cash) return;

            // المعاملةُ والتوازنُ والرقمُ والتدقيقُ ومنعُ الترحيل المزدوج — كلُّها في المحرّك
            JournalPosting::postBalanced([
                'doc_no' => 'JE-PAYROLL-' . now()->format('ymHis'),
                'date' => now()->toDateString(),
                'description' => 'قيد رواتب: ' . $run->name . ($run->month ? ' — ' . $run->month : ''),
                'reference' => (string) $run->name, 'state' => 'مرحّل',
                'company_id' => $run->company_id,
                'meta' => ['posted_at' => now()->toIso8601String(), 'auto' => 'payroll', 'payroll_id' => $run->id],
            ], [
                ['acc_id' => $exp, 'debit' => (float) $run->total, 'credit' => 0, 'memo' => 'مصروف رواتب'],
                ['acc_id' => $cash, 'debit' => 0, 'credit' => (float) $run->total, 'memo' => 'صرف الرواتب'],
            ], ['module' => PayrollRun::MODULE, 'id' => $run->id, 'key' => 'approval']);
        } catch (\Throwable $e) {
            report($e);   // القيد الآلي لا يُفشل الاعتماد نفسه
        }
    }
}
