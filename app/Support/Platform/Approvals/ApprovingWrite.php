<?php

namespace App\Support\Platform\Approvals;

use App\Models\Change;
use App\Models\ChangeOrder;
use App\Models\ContractApprovalStep;
use App\Models\EmployeeCustodyMove;
use App\Models\FinDocument;
use App\Models\Idea;
use App\Models\InternalRequest;
use App\Models\LeaveRequest;
use App\Models\PayrollRun;
use App\Models\Purchase;
use App\Models\Quote;
use App\Models\Task;
use App\Support\Platform\TwoPeople;
use App\Support\Security\StepUp;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;

/**
 * **أيُّ كتابةٍ تعتمد سجلاً؟** جدولٌ واحدٌ يُقرأ عند الحفظ نفسِه، فيسري على كلِّ بابٍ يحفظ السجل: أزرارُ الاعتماد،
 * ونموذجُ التعديل، وسحبُ البطاقة، والإجراءُ الجماعيّ، والاستيراد، والاستعادةُ من نسخة، والجوال.
 *
 * حين يُشغَّل `approval.stepup` يُسأل المعتمِدُ عن هويّته قبل أن تُكتب القيمة، وبعد أن فحص البابُ حقَّه. وما لا يحفظ
 * حالةً في سجلّه يسأل بنفسه من موضعه عبر `ask()`: حسمُ طلب الموافقة (`ApprovalService::judge`)، وإرسالُ عرضٍ تجاوز
 * العتبة (`QuoteActions::send`).
 */
final class ApprovingWrite
{
    /** غرضُ التأكيد في الجوال: واحدٌ لكلِّ اعتماد، فمن اعتمد طلباً ينفّذ اعتماداً لا يُسأل مرّتين */
    public const PURPOSE = 'action:approvals:approve';

    /**
     * `النموذج ⇐ العمود ⇐ [ما يعتمد، ما لا يعتمد الخارجُ منه من جديد]`.
     *
     * ولا يُكتب في الثانية إلا ما يَسأل هو نفسُه أو يشتقّه النظام، وإلا صار طريقاً حول السؤال: يُنقل السجلُّ إلى
     * «قيد التنفيذ» بلا سؤالٍ ثم إلى «معتمد».
     */
    public const TABLE = [
        Purchase::class => ['status' => [TwoPeople::PAST_DECISION['purchases'], TwoPeople::PAST_DECISION['purchases']]],
        PayrollRun::class => ['status' => [TwoPeople::PAST_DECISION['payroll'], TwoPeople::PAST_DECISION['payroll']]],
        // موافقةُ المدير ثم الموارد ثم الاعتماد: قراراتُ أشخاصٍ مختلفين، فيُسأل كلٌّ عند قراره
        LeaveRequest::class => ['status' => [['موافقة المدير', 'موافقة الموارد البشرية', 'معتمد'], ['معتمد']]],
        ChangeOrder::class => ['status' => [['معتمد', 'مطبَّق'], ['معتمد', 'مطبَّق']]],
        Quote::class => ['status' => [['معتمد'], ['معتمد']]],
        Change::class => ['status' => [['معتمد'], ['معتمد']]],
        InternalRequest::class => ['status' => [['معتمد'], ['معتمد']], 'decision' => [['مقبول'], ['مقبول']]],
        Idea::class => ['status' => [['معتمدة'], ['معتمدة']]],
        Task::class => ['approval' => [['معتمدة'], ['معتمدة']]],
        // «مدفوعة» تُشتقّ من الدفعات، وعكسُ الدفعة يعيدها «معتمدة»: اشتقاقٌ لا اعتماد
        FinDocument::class => ['state' => [['معتمدة'], ['معتمدة', 'مدفوعة', 'مدفوعة جزئياً']]],
        ContractApprovalStep::class => ['status' => [['موافق'], ['موافق']]],
        // مصروفُ العهدة يُسجَّل معتمَداً بيد من يعتمده
        EmployeeCustodyMove::class => ['kind' => [['expense'], ['expense']]],
    ];

    /** يُستدعى مرّةً عند الإقلاع */
    public static function watch(): void
    {
        foreach (array_keys(self::TABLE) as $class) {
            Event::listen(["eloquent.creating: {$class}", "eloquent.updating: {$class}"], self::confirm(...));
        }
    }

    /** أهذه الكتابةُ اعتماد؟ */
    public static function approves(Model $m): bool
    {
        foreach (self::TABLE[$m::class] ?? [] as $col => [$asks, $past]) {
            if ($m->isDirty($col) && in_array((string) $m->getAttribute($col), $asks, true)
                && ! in_array((string) $m->getRawOriginal($col), $past, true)) return true;
        }

        return false;
    }

    public static function confirm(Model $m): void
    {
        if (self::approves($m)) self::ask();
    }

    /** السؤالُ نفسُه، لمن يعتمد بلا حالةٍ تُكتب في سجلّه @param bool $always اعتمادٌ رسميٌّ يسأل ولو أُطفئ الإعداد */
    public static function ask(bool $always = false): void
    {
        if ($always || StepUp::forApprovals()) StepUp::demand(self::PURPOSE);
    }
}
