<?php

namespace App\Support\Law;

use App\Models\GovernanceAct;
use App\Models\User;
use App\Support\Finance\Currency;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Modules\RecordDesk;
use App\Support\Platform\RecordCompany;
use App\Support\Platform\TwoPeople;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Governance/{GovernanceRegistry,ActField,ActReferences}.php
 *
 * ما لا يصحّ في محضر. يُسأل عند كلِّ حفظ، فلا يلتفّ عليه استيرادٌ ولا استعادةُ نسخةٍ ولا بابُ الموافقات العامّ. ولا نصابَ ولا مدّةَ
 * قانونيّةً هنا: ما يلزم المحضرَ في بلده يعرفه من كتبه ومن اعتمده.
 */
final class ActRules
{
    /** ما يُعتمد عليه. من كتب منه شيئاً لا يعتمد المحضر، ومن لا يقرأه كلَّه لا يطلب اعتمادَه ولا يعتمده */
    public const CONTENT = ['title', 'company_id', 'kind', 'body', 'minute_no', 'decided_on', 'effective_on', 'attended', 'resolution', 'document_id', 'meeting_id', 'decision_id', 'amount', 'currency', 'notes', 'custom'];

    /** ما يُكتب على محضرٍ معتمدٍ أو ملغى */
    private const STILL = ['tags', 'archived', 'meta', 'version', 'updated_by', 'updated_at'];

    /** ما يستند إليه المحضر: حقلُه ⇒ عمودُه ووحدتُه وما يُقال */
    private const RESTS = [
        'documentId' => ['document_id', 'files', 'اختر ورقةً من ملفات الشركة نفسِها.'],
        'meetingId' => ['meeting_id', 'meetings', 'اختر اجتماعاً للشركة نفسِها.'],
        'decisionId' => ['decision_id', 'decisions', 'اختر قراراً للشركة نفسِها.'],
    ];

    public static function check(GovernanceAct $a): void
    {
        $was = $a->exists ? ((string) $a->getOriginal('status') ?: GovernanceAct::DRAFT) : null;
        if (blank($a->status)) $a->status = $was ?? GovernanceAct::DRAFT;
        $to = (string) $a->status;
        if ($was === null || ($was === GovernanceAct::DRAFT && $to === $was)) {
            self::refuse($to !== GovernanceAct::DRAFT, 'status', 'يُكتب المحضرُ مسودةً، ثم يُطلب اعتمادُه من صفحته.');
            self::draft($a);

            return;
        }
        $desk = RecordDesk::writes(GovernanceAct::MODULE, (string) $a->id);
        self::refuse($was !== $to && ! ($desk && self::follows($was, $to)), 'status', 'يُعتمد المحضرُ ويُلغى من صفحته، بعد طلبٍ يحسمه غيرُ طالبه.');
        self::refuse(array_diff(array_keys($a->getDirty()), self::STILL, $desk ? ['status', 'cancel_reason'] : []) !== [], 'title', 'هذا المحضرُ «' . $was . '»، فلا يُعدّل. إن كان فيه خطأٌ فاطلب إلغاءَه من صفحته واكتب غيرَه.');
        if ($was === $to) return;
        $a->setAttribute($to === GovernanceAct::APPROVED ? 'approved_by' : 'cancelled_by', auth()->id());
        $a->setAttribute($to === GovernanceAct::APPROVED ? 'approved_at' : 'cancelled_at', now());
        if ($to === GovernanceAct::APPROVED) $a->setAttribute('approved_paper', ActDesk::paper($a)['print']);
    }

    /** المعتمدُ والملغى يبقيان، والمسودةُ تُحذف. والحالُ من القاعدة: قد يكون اعتُمد بعد أن قُرئ */
    public static function mayDelete(GovernanceAct $a): void
    {
        $now = GovernanceAct::withTrashed()->whereKey($a->id)->value('status');
        self::refuse($now !== null && $now !== GovernanceAct::DRAFT, 'title', 'محضرٌ «' . $now . '» لا يُحذف. إن كان خطأً فاطلب إلغاءَه من صفحته، فيبقى بسببه.');
    }

    /** من مسودةٍ إلى معتمد، ومن معتمدٍ إلى ملغى. ولا يعود محضرٌ إلى ما كان */
    private static function follows(string $was, string $to): bool
    {
        return [$was, $to] === [GovernanceAct::DRAFT, GovernanceAct::APPROVED] || [$was, $to] === [GovernanceAct::APPROVED, GovernanceAct::CANCELLED];
    }

    private static function draft(GovernanceAct $a): void
    {
        $company = (string) $a->company_id;
        $moved = $a->isDirty(['company_id', 'deleted_at']);   // وما عاد من السلة يُسأل كما لو كُتب الآن
        $wrong = array_filter([
            'companyId' => match (true) {
                $company === '' => 'اختر الشركةَ صاحبةَ المحضر.',
                $moved && ! CompanyFeatures::on(EntityScope::FEATURE, $company) => 'المحاضرُ غيرُ مفعَّلةٍ لهذه الشركة.',
                default => null,
            },
            'minuteNo' => filled($a->minute_no) && ($moved || $a->isDirty('minute_no')) && self::isNumbered($a, $company) ? 'هذا الرقمُ على محضرٍ آخر للشركة نفسِها.' : null,
        ] + ($a->isDirty(['kind', 'amount', 'currency']) ? self::money($a) : []));
        foreach (self::RESTS as $field => [$col, $module, $why]) {
            if (filled($a->{$col}) && ($moved || $a->isDirty($col)) && ! self::belongs($module, (string) $a->{$col}, $company)) $wrong[$field] = $why;
        }
        if ($wrong !== []) throw ValidationException::withMessages($wrong);
        $u = auth()->user();
        if ($u instanceof User && $a->isDirty(self::CONTENT)) TwoPeople::stamp($a, 'prepared_by', $u, add: true);
    }

    /** المبلغُ لتوزيع الأرباح وحدَه، وبعملته @return array<string, ?string> */
    private static function money(GovernanceAct $a): array
    {
        if ($a->amount === null) return [];
        if (! $a->isDividend()) return $a->isDirty('amount') ? ['amount' => 'المبلغُ لتوزيع الأرباح وحدَه. امسحه، أو اختر النوعَ «' . GovernanceAct::DIVIDEND . '».'] : ['kind' => 'على المحضر مبلغٌ موزَّع، فيبقى نوعُه «' . GovernanceAct::DIVIDEND . '» حتى يُمسح المبلغ.'];
        $amount = BigDecimal::of((string) $a->getAttributes()['amount']);   // كما كُتب، قبل أن يُقرَّب إلى منازل العمود

        return ['currency' => Currency::known((string) $a->currency) ? null : 'اختر عملةَ المبلغ.', 'amount' => match (true) {
            ! $amount->isPositive() => 'اكتب مبلغاً أكبر من صفر.',
            Currency::known((string) $a->currency) && $amount->strippedOfTrailingZeros()->getScale() > Currency::decimals((string) $a->currency) => 'المبلغُ أدقُّ ممّا تقبله هذه العملة.',
            default => null,
        }];
    }

    /** ما أُلغي يُكتب من جديدٍ برقمه: الورقةُ ورقمُها كما هما */
    private static function isNumbered(GovernanceAct $a, string $company): bool
    {
        return GovernanceAct::where('company_id', $company)->where('minute_no', $a->minute_no)->where('status', '!=', GovernanceAct::CANCELLED)->when($a->exists, fn ($q) => $q->whereKeyNot($a->id))->exists();
    }

    /** قائمٌ، ومن الشركة نفسِها أو بلا شركة */
    private static function belongs(string $module, string $id, string $company): bool
    {
        $row = DB::table((string) hub_mod($module)['table'])->whereNull('deleted_at')->where('id', $id)->get()->get(0);

        return $row !== null && in_array(RecordCompany::of($module, $row), [null, $company], true);
    }

    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
