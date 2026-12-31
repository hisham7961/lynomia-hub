<?php

namespace App\Support\Law;

use App\Models\Approval;
use App\Models\Attachment;
use App\Models\Document;
use App\Models\GovernanceAct;
use App\Models\LegalDividendPayment;
use App\Models\LegalEntityFact;
use App\Models\User;
use App\Support\Access\CompanyAuthority;
use App\Support\Platform\Approvals\ApprovalContent;
use App\Support\Platform\Approvals\ApprovalLife;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\ApprovalService;
use App\Support\Platform\Modules\RecordDesk;
use App\Support\Platform\TwoPeople;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Governance/GovernanceRegistry.php
 *
 * اعتمادُ المحضر وإلغاؤه: طلبٌ في الموافقات القائمة (`ApprovalService`)، يحسمه من صفحة المحضر من لم يطلبه ولم يكتب في المحضر. ويقع على
 * ما قرأه وحدَه: إن تغيّر المحضرُ أو ورقتُه بعد الطلب أو بعد فتح الصفحة لم يُحسم شيء. وطلبُ الموافقة لا يحمل شيئاً ممّا في المحضر.
 */
final class ActDesk
{
    public const AUDIT = 'طلب على محضر';

    // ── ما يُقرأ ──

    /** ما ينقصه ليُطلب اعتمادُه @return array<string, string> مفتاحُ الحقل ⇒ ما يُقال */
    public static function lacks(GovernanceAct $a): array
    {
        return array_filter([
            'kind' => blank($a->kind) ? 'نوعُه' : null,
            'decidedOn' => $a->decided_on === null ? 'يومُ القرار' : ($a->decided_on->toDateString() > today()->toDateString() ? 'يومُ القرار: لم يأتِ بعد' : null),
            'body' => blank($a->body) ? 'من قرّر' : null,
            'resolution' => blank($a->resolution) ? 'نصُّ القرار' : null,
            'documentId' => ($why = self::paper($a)['why']) === null ? null : 'الورقةُ الموقعة' . ($why === '' ? '' : ': ' . $why),
            'amount' => $a->isDividend() && $a->amount === null ? 'المبلغُ الموزع وعملتُه' : null,
        ]);
    }

    /** الورقةُ الموقعة، ولماذا لا تصلح (فراغٌ: لم تُربط)، وبصمةُ ما فيها @return array{doc: ?Document, why: ?string, print: string} */
    public static function paper(GovernanceAct $a): array
    {
        $d = blank($a->document_id) ? null : Document::withTrashed()->find($a->document_id);
        if ($d === null) return ['doc' => null, 'why' => filled($a->document_id) ? 'لم تعد في الملفات' : '', 'print' => ''];
        $files = Attachment::where('module', Document::MODULE)->where('record_id', $d->id)->orderBy('id')->get(['id', 'checksum'])->map(fn (Attachment $f) => [$f->id, $f->checksum])->all();

        return ['doc' => $d, 'why' => match (true) {
            $d->trashed() => 'حُذفت من الملفات',
            $d->doc_status === 'ملغى' => 'مكتوبٌ في الملفات أنها ملغاة',
            blank($d->att_id) && blank($d->link) && $files === [] => 'ليس في سجلِّها ملفٌّ ولا رابط',
            default => null,
        }, 'print' => hash('sha256', (string) json_encode([$d->id, $d->att_id, $d->link, $files]))];
    }

    /** بصمةُ المحضر وورقتِه كما هما الآن */
    public static function seen(GovernanceAct $a): string
    {
        return hash('sha256', $a->id . '|' . (int) $a->version . '|' . self::paper($a)['print']);
    }

    /** @return Collection<int, Approval> طلباتُ اعتماده وإلغائه، والأحدثُ أولاً */
    private static function requests(GovernanceAct $a): Collection
    {
        return Approval::where('mod', GovernanceAct::MODULE)->where('record_id', $a->id)->where('op', 'e')->orderByDesc('created_at')->orderByDesc('id')->get()
            ->filter(fn (Approval $p) => RecordDesk::pageOf($p) !== null)->values()->toBase();
    }

    private static function waits(Approval $p): bool
    {
        return $p->isPending() && ! ApprovalLife::expired($p);
    }

    /** الطلبُ الذي ينتظر، وأتغيّر المحضرُ أو ورقتُه بعده؟ @return array{ap: Approval, to: string, stale: bool}|null */
    public static function pending(GovernanceAct $a): ?array
    {
        $p = self::requests($a)->first(self::waits(...));
        if ($p === null) return null;

        return ['ap' => $p, 'to' => (string) ($p->payload['status'] ?? ''), 'stale' => ! hash_equals((string) ($p->meta['content'] ?? ''), self::seen($a))];
    }

    /** آخرُ طلبٍ إن رُدّ ولم يُطلب بعده */
    public static function refused(GovernanceAct $a): ?Approval
    {
        $p = self::requests($a)->get(0);

        return $p?->status === 'مرفوض' ? $p : null;
    }

    /** ما يستند إلى محضرٍ معتمد، فلا يُلغى قبله @return list<string> */
    public static function rests(GovernanceAct $a): array
    {
        $paid = LegalDividendPayment::live()->where('legal_act_id', $a->id)->count();
        $facts = LegalEntityFact::where('source_module', GovernanceAct::MODULE)->where('source_id', $a->id)->whereNull('withdrawn_at')->count();

        return array_values(array_filter([$paid ? "دفعاتٌ كُتبت من أرباحه ($paid)" : null, $facts ? "حقائقُ في ملفِّ الكيان هو مصدرُها ($facts)" : null]));
    }

    // ── من يفعل ──

    /** لماذا لا يطلب هذا الحسابُ اعتمادَه أو إلغاءَه؟ null = يطلب */
    public static function whyNotAsk(User $u, GovernanceAct $a): ?string
    {
        return match (true) {
            ! CompanyAuthority::may($u, 'acts', 'e', $a) => 'يطلب ذلك من يكتب المحاضر',
            ! self::readsState($u) => 'حالُ المحضر لا تظهر لحسابك، فيطلب ذلك من يراها',
            ! self::readsAll($u, $a) => 'في المحضر ما لا يظهر لحسابك، فيطلب ذلك من يقرؤه كاملاً',
            default => null,
        };
    }

    /** لماذا لا يردُّ هذا الحسابُ الطلب؟ */
    public static function whyNotReject(User $u, Approval $p): ?string
    {
        return self::whyNotDecide($u, (string) $p->record_id) ?? (TwoPeople::blocks($u, $p) ? TwoPeople::WHY : null);
    }

    /** لماذا لا يحسم هذا الحسابُ في المحاضر أصلاً؟ يُسأل قبل أن يُعرف أينتظر طلب */
    private static function whyNotDecide(User $u, GovernanceAct|string $a): ?string
    {
        return match (true) {
            ! TwoPeople::isPerson($u) || ! CompanyAuthority::may($u, 'acts', 'e', $a) || ! (hub_approver($u) || CompanyAuthority::may($u, 'acts', 'approve', $a)) => 'اعتمادُ المحاضر لحامل إذنه',
            ! self::readsState($u) => 'حالُ المحضر لا تظهر لحسابك، فيحسمه من يراها',
            default => null,
        };
    }

    /** لماذا لا يعتمده؟ وحسابُه وحسابُ من طلبه أو كتب فيه لشخصٍ واحد: لا يعتمد، وله أن يردّ */
    public static function whyNotApprove(User $u, GovernanceAct $a, Approval $p): ?string
    {
        // وعند الاعتماد من أعدّ ورقتَه كمن كتب فيه
        $doc = $a->status === GovernanceAct::DRAFT ? self::paper($a)['doc'] : null;
        $paper = $doc === null ? [] : Hands::onPaper($doc);

        return self::whyNotReject($u, $p) ?? match (true) {
            RecordDesk::writing(GovernanceAct::MODULE, (string) $a->id, fn () => hub_field_mode($u, 'acts', 'status')) !== '' => 'حالُ المحضر ليست ممّا يكتبه دورُك',
            $a->status === GovernanceAct::DRAFT && TwoPeople::blocks($u, $a) => 'كتبتَ في هذا المحضر، فيعتمده غيرُك',
            in_array((string) $u->id, $paper, true) && ! hub_is_owner($u) => 'الورقةُ الموقعةُ أنت من رفعها أو بدّلها، فيعتمد المحضرَ غيرُك',
            ($one = TwoPeople::oneOf($u, [...TwoPeople::authors($p), ...($a->status === GovernanceAct::DRAFT ? TwoPeople::authors($a) : []), ...$paper])) !== null => ApprovalWords::of($one),
            ! self::readsAll($u, $a) => 'في المحضر ما لا يظهر لحسابك، فيعتمده من يقرؤه كاملاً',
            ! self::opensPaper($u, $a) => 'ورقتُه الموقعةُ لا تظهر لحسابك، فيعتمده من يفتحها',
            default => null,
        };
    }

    public static function readsState(User $u): bool
    {
        return hub_field_mode($u, 'acts', 'status') !== 'hide';
    }

    public static function opensPaper(User $u, GovernanceAct $a): bool
    {
        return filled($a->document_id) && hub_field_mode($u, 'acts', 'documentId') !== 'hide' && (bool) hub_read('files', $u)?->where('id', $a->document_id)->exists();
    }

    /** لا يُخفى عنه حقلٌ ممّا يُعتمد عليه، مملوءاً كان أو خالياً. والمبلغُ لا شأنَ له إلا بتوزيع الأرباح */
    public static function readsAll(User $u, GovernanceAct $a): bool
    {
        $but = $a->isDividend() ? [] : ['amount', 'currency'];
        foreach (hub_mod('acts')['fields'] as $f) {
            if (in_array($f['col'], array_diff(ActRules::CONTENT, $but), true) && hub_field_mode($u, 'acts', $f['key']) === 'hide') return false;
        }

        return true;
    }

    // ── ما يُفعل ──

    /** يُطلب اعتمادُه أو إلغاؤه. ولا يتغيّر في المحضر شيءٌ حتى يُحسم */
    public static function ask(User $by, GovernanceAct $act, string $to, string $reason = ''): Approval
    {
        return self::alone($act, function (GovernanceAct $a) use ($by, $to, $reason) {
            $why = self::whyNotAsk($by, $a);
            abort_if($why !== null, 403, (string) $why);
            $cancel = $to === GovernanceAct::CANCELLED;
            self::refuse($a->status !== ($cancel ? GovernanceAct::APPROVED : GovernanceAct::DRAFT), 'do', 'تغيّرت حالُ المحضر، فلا يُطلب هذا الآن.');
            $now = self::pending($a);
            self::refuse($now !== null && ! $now['stale'], 'do', 'طُلب هذا من قبل، وهو ينتظر من يحسمه.');
            if ($cancel) {
                self::refuse(mb_strlen(trim($reason)) < 10, 'reason', 'اكتب لماذا يُلغى، بجملةٍ يفهمها من يحسم.');
                self::free($a);
                $a->setAttribute('cancel_reason', hub_fit(trim($reason), 500));
                RecordDesk::writing(GovernanceAct::MODULE, (string) $a->id, fn () => $a->save());
            } else {
                self::whole($a);
            }
            self::drop($a, 'طُلب من جديدٍ بعد أن تغيّر المحضر');
            // الطلبُ يقرؤه من لا يقرأ المحاضر، فيُسمّى المحضرُ برقمه ويومه لا بعنوانه
            $named = (clone $a)->setAttribute('title', self::name($a));
            $p = RecordDesk::writing(GovernanceAct::MODULE, (string) $a->id, fn () => ApprovalService::submit(['label' => 'حال محضر إلى «' . $to . '»'] + hub_mod('acts'), GovernanceAct::MODULE, 'e', $named, Request::create('/', 'POST', ['status' => $to]), ['status']));
            // وهو طلبُ شركته: يفتحه من يعمل فيها، ولا يراه غيرُه
            $p->forceFill(['company_id' => $a->company_id, 'meta' => (array) $p->meta + ['content' => self::seen($a)]]);
            // ويُنتظر ممّن يقدر على حسمه: من كتب في المحضر لا يعتمده، فلا يُعلَّق في صندوقه
            $able = array_values(array_filter(hub_approvers_for(GovernanceAct::MODULE, (string) $a->id), fn (string $id) => ($x = User::find($id)) !== null && self::whyNotApprove($x, $a, $p) === null));
            if ($able !== [] && ! in_array($p->approver_id, $able, true)) $p->setAttribute('approver_id', $able[0]);
            // تتمّةُ التقديم لا تعديلٌ بعده: تُختم بصمتُه من جديد ولا يُكتب في سيرته أنه تغيّر
            if ($p->payload_digest !== null) $p->payload_digest = ApprovalContent::digest($p);
            $p->saveQuietly();
            self::log($a, $cancel ? 'طُلب إلغاؤه' : 'طُلب اعتمادُه', $cancel ? trim($reason) : null);

            return $p;
        });
    }

    /**
     * @param  string  $seen  بصمةُ ما عُرض على من يعتمد
     * @param  string  $asked  رقمُ الطلب الذي عُرض: قد يُحسم ويحلّ محلَّه غيرُه والصفحةُ مفتوحة. وفارغٌ من تطبيقٍ أقدم
     * @return string ما يُقال له
     */
    public static function decide(User $by, GovernanceAct $act, bool $approves, string $seen, string $note = '', string $asked = ''): string
    {
        return self::alone($act, function (GovernanceAct $a) use ($by, $approves, $seen, $note, $asked) {
            $why = self::whyNotDecide($by, $a);
            abort_if($why !== null, 403, (string) $why);
            $now = self::pending($a);
            self::refuse($now === null, 'do', 'لا طلبَ ينتظر الحسمَ على هذا المحضر.');
            assert($now !== null);
            [$p, $to] = [$now['ap'], $now['to']];
            self::refuse($asked !== '' && $asked !== (string) $p->id, 'do', 'حُسم الطلبُ الذي فتحتَه، وعلى المحضر طلبٌ آخر. اقرأه ثم احسمه.');
            $why = $approves ? self::whyNotApprove($by, $a, $p) : self::whyNotReject($by, $p);
            abort_if($why !== null, 403, (string) $why);
            self::refuse(! $approves && trim($note) === '', 'note', 'اكتب لماذا يُردّ، ليُصحَّح.');
            if ($approves) {
                self::refuse($now['stale'], 'do', 'تغيّر المحضرُ أو ورقتُه بعد الطلب، فلا يُحسم. يُطلب من جديدٍ على ما صار إليه.');
                self::refuse(! hash_equals(self::seen($a), $seen), 'do', 'تغيّر المحضرُ أو ورقتُه بعد أن فتحتَ الصفحة. اقرأه كما هو الآن ثم احسمه.');
                $to === GovernanceAct::CANCELLED ? self::free($a) : self::whole($a);
            }
            $r = RecordDesk::writing(GovernanceAct::MODULE, (string) $a->id, fn () => ApprovalService::decide($p, $approves ? 'approve' : 'reject', $by, ['seen' => $p->version, 'note' => $note]));
            abort_if($r->status === 403, 403, $r->message);
            self::refuse($r->status >= 400 || ($r->code === ApprovalService::APPROVED && ! $r->did), 'do', $r->message);
            if ($r->code === ApprovalService::APPROVED && $to === GovernanceAct::APPROVED) {
                $doc = self::paper($a)['doc'];
                TwoPeople::recordOwner($by, GovernanceAct::MODULE, $a, $to, $doc === null ? [] : Hands::onPaper($doc));
            }

            return match ($r->code) {
                ApprovalService::APPROVED => $to === GovernanceAct::APPROVED ? 'اعتُمد المحضر' : 'أُلغي المحضر، وبقي سببُه في صفحته',
                ApprovalService::REJECTED => 'رُدّ الطلبُ وأُبلغ طالبُه',
                default => $r->message,
            };
        });
    }

    /** تُطوى طلباتُه المعلّقة: حُذف المحضر، أو حلّ محلَّها طلبٌ على ما صار إليه */
    public static function drop(GovernanceAct $a, string $why): void
    {
        foreach (self::requests($a) as $p) ApprovalLife::fold($p, $a->exists && ! $a->trashed() ? ApprovalLife::SUPERSEDED : ApprovalLife::WITHDRAWN, $why);
    }

    /** المحضرُ بلا ما فيه، لمن قد لا يقرؤه */
    public static function name(GovernanceAct $a): string
    {
        return implode('، ', array_filter([filled($a->minute_no) ? 'رقم ' . $a->minute_no : null, $a->decided_on?->toDateString()])) ?: 'بلا رقم';
    }

    /** لا يُطلب ولا يُعتمد ناقصاً */
    private static function whole(GovernanceAct $a): void
    {
        $lacks = self::lacks($a);
        self::refuse($lacks !== [], 'do', 'ينقص المحضر: ' . implode('، ', $lacks) . '.');
    }

    /** لا يُلغى ما يستند إليه غيرُه */
    private static function free(GovernanceAct $a): void
    {
        $rests = self::rests($a);
        self::refuse($rests !== [], 'reason', 'على المحضر ما يستند إليه: ' . implode('، و', $rests) . '. صحّحها أو أزلها أولاً.');
    }

    /** المحضرُ أولاً ثم طلبُه: القفلُ قبل القراءة @template T @param callable(GovernanceAct): T $do @return T */
    private static function alone(GovernanceAct $act, callable $do): mixed
    {
        return DB::transaction(function () use ($act, $do) {
            $a = GovernanceAct::whereKey($act->id)->lockForUpdate()->get()->get(0);
            abort_if($a === null, 404);

            return $do($a);
        });
    }

    private static function log(GovernanceAct $a, string $what, ?string $reason): void
    {
        hub_audit(self::AUDIT, GovernanceAct::MODULE, (string) $a->id, hub_fit($what . ': ' . self::name($a), 300), ['company_id' => $a->company_id, 'reason' => hub_fit($reason, 400)]);
    }

    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
