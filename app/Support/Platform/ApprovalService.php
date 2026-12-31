<?php

namespace App\Support\Platform;

use App\Http\Controllers\Web\ModuleController;
use App\Models\Approval;
use App\Models\ContractSigner;
use App\Models\SignRequest;
use App\Models\User;
use App\Support\Access\CompanyAuthority;
use App\Support\Platform\Approvals\ApprovalChain;
use App\Support\Platform\Approvals\ApprovalChanges;
use App\Support\Platform\Approvals\ApprovalContent;
use App\Support\Platform\Approvals\ApprovalEvents;
use App\Support\Platform\Approvals\ApprovalLife;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\Approvals\ApprovingWrite;
use App\Support\Platform\Approvals\HeldSecrets;
use App\Support\Platform\Approvals\SignedDecision;
use App\Support\Security\IdentityNeeded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * **خدمةُ الموافقات المشتركة** — منطقُ الحسمِ وتصفيفِ الطلب في مكانٍ واحد يستدعيه
 * الويبُ والجوالُ معاً — Mobile Readiness · الطور D · Critic F2/F3.
 *
 * **لماذا (Critic F2):** `ApprovalDecisionController::approve/reject` كانا موصولَين
 * بطبقة عرض الويب — يعيدان `back()->withErrors(...)` عند التقادم و`back()->with('ok')`
 * عند النجاح. فاستدعاؤهما من الجوال يعطي 302/HTML لا رمزاً آليّاً، والبديلُ نسخُ
 * الجسمِ = ازدواجُ قاعدة الأعمال المحظور. فالجسمُ (المعاملة + قفلُ الصفّ + حارسُ
 * تقادمِ `meta.ver` + إعادةُ الحمولة الملتقطة + إشعارُ الطالب) هنا، يعيد
 * `ApprovalResult` محايداً، وكلُّ سطحٍ يترجمه.
 *
 * **وتصفيفُ الطلب (`submit`) للطور D · F3:** الكتابةُ المحمية في الجوال لا تعيد
 * «نفّذها من الواجهة» المسدودة — بل تُصفّ طلباً حقيقيّاً بهذه السكّة نفسِها التي
 * يستعملها الويبُ (`ModuleController::queueApproval`)، ثم تعيد `APPROVAL_REQUIRED`
 * بوجهةِ اعتماداتٍ للجوال (`{approvals, id}`).
 *
 * **حتميّةٌ (CLAUDE.md):** القفلُ داخل المعاملة (`lockForUpdate` + `DB::transaction`)،
 * والبحثُ بـ`findOrFail` (مفتاحٌ أوّليّ — صفٌّ واحد). كلُّ الطرائق ساكنة.
 */
class ApprovalService
{
    /* رموزُ النتيجة (تقرؤها ApprovalResult والسطحان) */
    public const APPROVED         = 'approved';
    public const REJECTED         = 'rejected';
    public const VERSION_CONFLICT = 'version_conflict';
    public const FORBIDDEN        = 'forbidden';
    public const ALREADY_DECIDED  = 'already_decided';
    public const NOT_EXECUTABLE   = 'not_executable';
    public const EXPIRED          = 'expired';
    public const WITHDRAWN        = 'withdrawn';
    public const TAKEN_BACK       = 'taken_back';
    public const NOT_REVERSIBLE   = 'not_reversible';
    /** خطوةٌ في سلسلةٍ متتابعة سُجّلت، والطلبُ ما زال ينتظر من بعدها */
    public const STEP             = 'step_approved';

    /**
     * **حسمُ طلبِ موافقة** — الاعتمادُ يُنفّذ العمليةَ المؤجّلة (تعديلٌ بالحمولة
     * المخزّنة أو حذف)، والرفضُ يوقفها — وفي الحالَين يُشعَر الطالب.
     *
     * جسمٌ منقولٌ حرفاً بحرف من `ApprovalDecisionController::approve/reject`
     * (والحرّاسُ من `pending`): معاملةٌ بقفلِ صفٍّ، فحصُ صلاحيةِ الوحدة ثم نطاقِها،
     * حارسُ «حُسم سلفاً»، حارسُ تقادمِ `meta.ver` (للتعديل والحذف)، إعادةُ الحمولة
     * الملتقطة بمحرّك `fill` نفسِه، ثم ختمُ القرار وإشعارُ الطالب.
     *
     * **يعتمد على `auth()->user()` كونه `$approver`:** كلا السطحَين يُرسي الهويّة
     * (الويبُ بالجلسة، الجوالُ بـ`MobileSessionAuth`) قبل النداء — و`fill`/`hub_scope`
     * يقرآن الهويّةَ من `auth()` كما كان الجسمُ الأصليّ يفعل تماماً.
     *
     * @param  Approval|string $approval  الطلبُ أو معرّفُه
     * @param  string          $decision  'approve' | 'reject'
     * @param  array           $input     مدخلاتُ القرار: `note` سببُ الرفض، و`seen` نسخةُ الطلب التي
     *                                    عُرضت على الحاسم، و`seen_digest` بصمةُ ما عُرض (`ApprovalContent`)
     *                                    — كلتاهما اختيارية، وما أُرسل منهما وخالف الحاضرَ رُدّ بتعارض.
     *                                    و`seen_step` رقمُ الخطوة التي عُرضت: يلزم المالكَ وحدَه حين يأخذ
     *                                    خطوةَ غيره في سلسلةٍ متتابعة، فلا يأخذ خطوةً لم يرَ لمن هي.
     */
    public static function decide($approval, string $decision, User $approver, array $input = []): ApprovalResult
    {
        $id = (string) ($approval instanceof Approval ? $approval->id : $approval);
        try {
            $res = self::judge($approval, $id, $decision, $approver, $input);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException|IdentityNeeded $e) {
            throw $e;                                    // لا طلبَ ليُكتب في سيرته شيء، أو سُئل صاحبُه من هو ولم يُحسم بعد
        } catch (\Throwable $e) {
            ApprovalEvents::refused($id, $approver, 'failed', ['seen' => $input['seen_digest'] ?? null, 'note' => $decision]);
            throw $e;
        }
        if ($res->status >= 400) ApprovalEvents::refused($id, $approver, $res->reason ?: $res->code, ['seen' => $input['seen_digest'] ?? null, 'note' => $decision]);

        return $res;
    }

    /** الردُّ بسببه: الجملةُ واحدةٌ في الجواب وفي سيرة الطلب */
    private static function no(string $code, int $status, string $reason): ApprovalResult
    {
        return ApprovalResult::fail($code, $status, ApprovalWords::of($reason), $reason);
    }

    private static function judge($approval, string $id, string $decision, User $approver, array $input): ApprovalResult
    {
        // حارسُ المعتمِدين — قبل فتحِ المعاملة (نظيرُ رأسِ approve/reject الأصليّ). يُقبَل
        // إمّا برايةِ الاعتمادِ الجامعة، أو بمفتاحِ الاعتمادِ الدقيقِ لمجالِ الطلب نفسِه
        // (payroll.approve / purchases.approve …) — فحسمُ مجالٍ لا يستلزمُ سلطةَ الكلّ.
        $ref = $approval instanceof Approval ? $approval : Approval::query()->find($id, ['id', 'mod', 'record_id']);
        $apMod = (string) $ref?->mod;
        // **الرايةُ على الهويّةِ التي يُنسَب إليها القرار.** كانت `hub_approver()` بلا
        // وسيطٍ فتقرأ **صاحبَ الجلسة**، بينما الحسمُ يُختَم بـ`$approver` الممرَّر.
        // ومع تطابقِهما في الويبِ والجوال لا يظهر الفرق — ويظهر أوّلَ ما يُنادى
        // المحرّكُ من أمرٍ أو مهمّةٍ مجدولةٍ بهويّةٍ صريحة: تُفحَص رايةُ واحدٍ
        // ويُنسَب القرارُ لآخر (المراجعةُ الشاملة · الطبقة ٢).
        if (! TwoPeople::isPerson($approver)) return self::no(self::FORBIDDEN, 403, 'not_active');
        if (! hub_approver($approver) && ! ($apMod !== '' && CompanyAuthority::may($approver, $apMod, 'approve', $ref?->record_id))) {
            return self::no(self::FORBIDDEN, 403, 'not_approver');
        }

        return DB::transaction(function () use ($id, $ref, $decision, $approver, $input) {
            // السجلُّ الهدف يُقفل قبل الطلب — بالترتيب الذي يقفل به التقديم، فلا ينتظر أحدُهما الآخر —
            // وقبل قراءة نسخته، فلا يُعدَّل بين فحصها والتنفيذ
            $m = $decision === 'reject' ? null : self::lockTarget($ref);
            // قفلُ الصفّ داخل المعاملة — معتمِدان متزامنان لا يجتازان «معلّق» معاً
            $ap = Approval::lockForUpdate()->findOrFail($id);

            // ── حرّاسُ pending() الأصليّة (بالترتيب نفسِه) ──
            // (١) صلاحيةُ الوحدة: الاعتمادُ **تنفيذٌ لا تأشير** — يلزمه ما يلزم فاعلَه
            if ($ap->mod && hub_mod((string) $ap->mod)) {
                $op = in_array((string) $ap->op, ['a', 'e', 'd'], true) ? (string) $ap->op : 'e';
                if (! CompanyAuthority::may($approver, (string) $ap->mod, $op, $ap->record_id)) return self::no(self::FORBIDDEN, 403, 'no_module_right');
            }

            // (٢) نطاقُ الحاسم على السجل الهدف — لا يُحسم طلبٌ على سجلٍ خارج الحدّ
            if ($ap->mod && $ap->record_id && ($md = hub_mod((string) $ap->mod))) {
                $inScope = hub_scope(
                    DB::table($md['table'])->where('id', $ap->record_id),
                    (string) $ap->mod, $approver)->exists();
                if (! $inScope) return self::no(self::FORBIDDEN, 403, 'target_out_of_scope');
            }

            /*
             * (٢·ب) **طلبُ عملٍ بلا `mod`** (شراءٌ · مصروفٌ · إجازة) — صار يُحسَم
             * (المراجعةُ الشاملة · الطبقة ٢ · L2-01).
             *
             * كان يُردُّ بـ«لا مسارَ حسمٍ له في المنتج بعد» — وهو صدقٌ **محبوسٌ خلف
             * زرٍّ لم يُرسَم**: بطاقةُ الصباحِ تقول للمدير «عمليات موقوفة لن تُنفَّذ
             * قبل اعتمادك» وتربط البند، فيفتحه ولا يجد ما يحسم به. وفي بياناتِ
             * المحاكاة كان **كلُّ** ما ينتظر قراراً من هذا الصنف.
             *
             * **ولا سجلَّ خلفَه يُنطَّق به** كما تُنطَّق العمليّةُ المحميّة (٢)، فيلزمه
             * حارسان بديلان:
             *   · نطاقُ وحدتِه نفسِها عبر `hub_scope('approvals')` — يفشل مغلقاً
             *     كما قرّرت دفعةُ العزل (v2.542)، فلا يُحسم طلبُ شركةٍ أخرى.
             *   · **ومن يُنتظَر قرارُه فعلاً**: `approver_id` أو `chain` — وهو
             *     **التعريفُ نفسُه** الذي تَعُدُّ به `ExecutionStats` «بانتظار حسمه».
             *     فما تُعلنه الشاشةُ وما يسمح به الحارسُ شيءٌ واحد، لا شيئان.
             */
            if (! $ap->mod) {
                $inScope = hub_scope(
                    DB::table('approvals')->whereNull('deleted_at')->where('id', $ap->id),
                    'approvals', $approver)->exists();
                if (! $inScope) return self::no(self::FORBIDDEN, 403, 'out_of_scope');
                if (TwoPeople::blocks($approver, $ap)) return self::no(self::FORBIDDEN, 403, 'own_request');
                if (! ApprovalChain::ordered($ap) && ! hub_approval_waits_on($approver, $ap)) return self::no(self::FORBIDDEN, 403, 'not_waiting');
            }

            // (٣) لا حسمٌ مزدوج — الفيصلُ `decided_at` قبل عمود الحالة (لا يُنقض بقلبِ نصّ)
            if (! $ap->isPending()) return self::no(self::ALREADY_DECIDED, 422, $ap->closed_as ? 'closed' : 'already_decided');

            // (٣·ب) فات موعدُه (لمن ضبط للطلبات موعداً): يُغلق الآن ولا ينتظر الجولةَ اليوميّة
            if (ApprovalLife::expired($ap)) {
                ApprovalLife::expire($ap);

                return self::no(self::EXPIRED, 422, 'expired');
            }

            // (٤) من طلب لا يحسم — اعتماداً ولا رفضاً؛ والمالكُ يحسم ويُسجَّل استثناءً
            if (TwoPeople::blocks($approver, $ap)) return self::no(self::FORBIDDEN, 403, 'own_request');
            if ($decision === 'approve' && $why = TwoPeople::oneOf($approver, $ap)) return self::no(self::FORBIDDEN, 403, $why);

            // (٤·ب) السلسلةُ المتتابعة: الدورُ لصاحبه، ومن وافق في خطوةٍ لا يوافق في أخرى
            $step = ApprovalChain::ordered($ap) ? ApprovalChain::step($ap) : 0;
            if ($step && $why = ApprovalChain::refusal($ap, $approver, $decision, $input['seen_step'] ?? null)) {
                return match ($why) {
                    'step_taken' => self::no(self::ALREADY_DECIDED, 422, $why),
                    'turn_unseen' => self::no(self::VERSION_CONFLICT, 409, $why),
                    default => self::no(self::FORBIDDEN, 403, $why),
                };
            }

            // (٥) يُحسم ما رآه الحاسم: طلبٌ عُدّل (مبلغُه أو حمولتُه) بعد فتحه لا يُعتمد بنسخته القديمة
            $seen = $input['seen'] ?? null;
            if (is_numeric($seen) && (int) $seen !== (int) ($ap->version ?? 0)) return self::no(self::VERSION_CONFLICT, 409, 'seen_version');
            // (٥·ب) وبصمةُ ما عُرض تطابق ما هو قائم. ومن لا يرسلها (تطبيقٌ أقدم) كما كان —
            // إلا أن يخالف المحتوى بصمةَ تقديمه: كُتب من غير بابه فلا يُحسم بلا قراءة
            $shown = $input['seen_digest'] ?? null;
            if (filled($shown)) {
                if (! is_string($shown) || ! ApprovalContent::matches($ap, $shown)) return self::no(self::VERSION_CONFLICT, 409, 'digest_mismatch');
            } elseif ($ap->payload_digest !== null && ! hash_equals((string) $ap->payload_digest, ApprovalContent::digest($ap))) {
                return self::no(self::VERSION_CONFLICT, 409, 'digest_missing');
            }

            // ── الرفض ──
            if ($decision === 'reject') {
                $note = trim(hub_str($input['note'] ?? ''));
                self::seal($ap, 'مرفوض', $approver, $note !== '' && hub_has_col('approvals', 'decision_note')
                    ? ['decision_note' => mb_substr($note, 0, 2000)] : [], $input, step: $step);
                TwoPeople::recordOwner($approver, 'approvals', $ap, 'مرفوض');
                $told = self::tellRequester($ap, $approver,
                    'رُفض طلبك: ' . $ap->title . ($note !== '' ? " — السبب: {$note}" : ''));

                return ApprovalResult::ok(self::REJECTED, $ap, false, 'رُفضت العملية' . ($told ? ' وأُبلغ الطالب' : ''));
            }

            // ── الاعتماد ──
            // بعد كلِّ فحصٍ فوقه وقبل أوّل كتابة: من لا يحسم هذا الطلبَ قيل له ذلك ولم يُسأل من هو
            // وما يُحسم من صفحة سجلِّه (المحضر) اعتمادٌ رسميٌّ: يسأل دائماً
            ApprovingWrite::ask(always: Modules\RecordDesk::pageOf($ap) !== null);
            // خطوةٌ بعدها غيرُها: تُسجَّل وينتقل الدور، ولا قرارَ ولا تنفيذَ قبل الأخيرة
            if ($step) {
                ApprovalChain::take($ap, $approver);
                if (ApprovalChain::turn($ap) !== null) return ApprovalChain::passOn($ap, $approver, $input);
            }

            /*
             * **اعتمادُ طلبِ العمل: قرارٌ لا تنفيذ.** لا سجلَّ يُعدَّل ولا حمولةَ
             * تُعاد — القيمةُ في أنّ القرارَ **وقع** وخُتم وبَلغ صاحبَه، فيرتفع
             * الحجزُ عن الصرفِ أو الشراءِ أو الإجازة. والتنفيذُ الماليُّ يبقى حيث
             * هو: في وحدتِه بمستنده.
             */
            if (! $ap->mod) {
                self::seal($ap, 'معتمد', $approver, [], $input, step: $step);
                TwoPeople::recordOwner($approver, 'approvals', $ap, 'معتمد');
                $told = self::tellRequester($ap, $approver, 'اعتُمد طلبك: ' . $ap->title);

                return ApprovalResult::ok(self::APPROVED, $ap, false, 'اعتُمد الطلب' . ($told ? ' وأُبلغ الطالب' : ''));
            }

            $def = hub_mod($ap->mod);
            if (! ($def && $ap->record_id)) return self::no(self::NOT_EXECUTABLE, 422, 'not_executable');
            abort_unless($m !== null, 404);

            // حمولةٌ قديمة لا تُعاد فوق تعديلٍ أحدث: النسخةُ الملتقطةُ وقت الطلب هي الفيصل
            $ver = data_get($ap->meta, 'ver');
            if (in_array($ap->op, ['e', 'd'], true) && $ver !== null && (int) $ver !== (int) ($m->version ?? 0)) {
                return self::no(self::VERSION_CONFLICT, 409, 'target_changed');
            }
            // ما لا يملك المعتمِدُ كتابتَه لا يُكتب باعتماده — ويُقال للطرفين، لا «نُفّذ» مطلقة
            $held = ApprovalChanges::held($ap, $approver, $m);

            // سببُ التغيير في التدقيق = مرجعُ الموافقة + سببُ الطالب (على الطلب العامّ الذي يقرؤه التدقيق)
            request()->merge(['_reason' => trim('تنفيذ موافقة معتمدة' . ($ap->reason ? ' — ' . $ap->reason : ''))]);

            if ($ap->op === 'd') {
                $did = $m->getAttribute('deleted_at') === null;
                if ($did) $m->delete();
            } else {
                // إعادةُ الحمولة الملتقطة بمحرّك fill نفسِه — لا نسخَ لمنطق التعبئة
                $payload = HeldSecrets::open((string) $ap->mod, (array) $ap->payload);
                if ($payload === null) {
                    return ApprovalResult::fail(self::NOT_EXECUTABLE, 422,
                        'في هذا الطلب سرٌّ شُفِّر بمفتاح تطبيقٍ ليس على هذا الخادم. اذكر المفتاح السابق في APP_PREVIOUS_KEYS ثم اعتمده، '
                        . 'أو ارفضه ليُقدَّم من جديد. لم يُنفَّذ شيء.');
                }
                $was = $m->getRawOriginal();
                $did = app(ModuleController::class)->applyApprovedPayload($def, (string) $ap->mod, $m, $payload);
            }

            // الأثرُ باسم من نفّذ، وما تغيّر كتبه الطالبُ أيضاً: تُحفظ أعمدتُه (`Law\Hands`)
            $more = isset($was) ? ['meta' => ['wrote' => array_values(array_filter(array_keys($m->getRawOriginal()), fn (string $c) => $m->getRawOriginal($c) !== ($was[$c] ?? null)))] + (array) $ap->meta] : [];
            self::seal($ap, 'معتمد', $approver, $more, $input, step: $step);
            TwoPeople::recordOwner($approver, 'approvals', $ap, 'معتمد');
            $but = $held ? ' — ولم يُكتب ما لا يملك المعتمِدُ كتابتَه (' . Counted::of($held, 'field') . ')' : '';
            self::tellRequester($ap, $approver, match (true) {
                $did => 'اعتُمد ونُفّذ طلبك: ' . $ap->title . $but,
                $held > 0 => 'اعتُمد طلبك ولم يتغيّر شيء: ' . $ap->title . $but,
                default => 'اعتُمد طلبك ولم يتغيّر شيء — السجل يطابق المطلوب أصلاً: ' . $ap->title,
            });

            return ApprovalResult::ok(self::APPROVED, $ap, $did, match (true) {
                $did => 'اعتُمدت العملية ونُفّذت' . $but,
                $held > 0 => 'اعتُمدت العملية ولم يتغيّر شيء' . $but,
                default => 'اعتُمدت العملية — ولم يتغيّر شيء في السجل لأنه يطابق المطلوب أصلاً',
            });
        });
    }

    /** السجلُّ الهدف مقفولاً حتى تنتهي المعاملة — وإن كان في السلة */
    private static function lockTarget(?Approval $ap): ?Model
    {
        $def = $ap?->mod && $ap->record_id ? hub_mod((string) $ap->mod) : null;
        $class = $def ? '\\App\\Models\\' . $def['model'] : null;

        return $class && class_exists($class) ? $class::withTrashed()->lockForUpdate()->find($ap->record_id) : null;
    }

    /** ختمُ القرار: من ومتى وعلى أيِّ محتوى — وسطرُه في السيرة في المعاملة نفسِها */
    private static function seal(Approval $ap, string $status, ?User $by, array $more, array $input = [], ?string $surface = null, int $step = 0, ?string $how = null): void
    {
        $was = (string) $ap->status;
        if (hub_has_col('approvals', 'decided_digest')) $more['decided_digest'] = ApprovalContent::digest($ap);
        $ap->forceFill(['status' => $status, 'decided_by' => $by?->id, 'decided_at' => now()] + $more)->save();
        $x = $step && $by ? ApprovalChain::said($ap, $by, $step) : [];
        ApprovalEvents::log($ap, $status === 'معتمد' ? ApprovalEvents::APPROVED : ApprovalEvents::REJECTED, $by,
            ['from' => $was, 'seen' => $input['seen_digest'] ?? null, 'note' => implode(' — ', array_filter([$how, $x['note'] ?? null, $more['decision_note'] ?? null]))]
            + $x + ($surface ? ['surface' => $surface] : []));
        if ($step && $by) ApprovalChain::recordInstead($ap, $by, $status, $step);
    }

    /**
     * **توقيعُ وثيقة الطلب قرارٌ فيه** — بحرّاس الحسم نفسِها: معلّقٌ لم ينتهِ، ومحتواه ما وُقّع عليه، ومن وقّع
     * يحقّ له حسمُه وليس صاحبَه (`SignedDecision`).
     *
     * @param  ?ContractSigner $by  من رفض التوقيع — وعند الاكتمال كلُّ الموقّعين
     * @return ?ApprovalResult null: الوثيقةُ لا تحسم طلباً (عمليةٌ محمية تُحسم من شاشتها، أو حُسم من قبل)
     */
    public static function bySignature(SignRequest $req, string $decision, ?string $note = null, ?ContractSigner $by = null): ?ApprovalResult
    {
        $signers = SignedDecision::signers($req, $by);

        $res = DB::transaction(function () use ($req, $decision, $note, $signers) {
            $ap = Approval::lockForUpdate()->find($req->link_id);
            if (! $ap || $ap->mod || ! $ap->isPending()) return null;
            if (ApprovalLife::expired($ap)) {
                ApprovalLife::expire($ap);

                return self::no(self::EXPIRED, 422, 'expired');
            }
            if ($signers->isNotEmpty() && $signers->every(fn (?User $u) => $u !== null && TwoPeople::blocks($u, $ap))) return self::no(self::FORBIDDEN, 403, 'signer_is_author');
            $turns = ApprovalChain::ordered($ap);      // وفي المتتابع يُسأل عند كلِّ خطوةٍ عن صاحبها
            [$signer, $why] = $turns ? [null, null] : SignedDecision::by($req, $ap, $signers, $decision);
            if ($why) return self::no(self::FORBIDDEN, 403, $why);
            $was = $req->opts['approval_digest'] ?? null;
            if (is_string($was) && ! hash_equals($was, ApprovalContent::digest($ap))) return self::no(self::VERSION_CONFLICT, 409, 'signed_other');
            if ($turns) return self::signedInTurn($ap, $signers->filter()->keyBy('id'), $decision, $note);

            self::seal($ap, $decision === 'reject' ? 'مرفوض' : 'معتمد', $signer,
                filled($note) && hub_has_col('approvals', 'decision_note') ? ['decision_note' => mb_substr((string) $note, 0, 2000)] : [], [], 'esign',
                how: $signer ? null : 'وقّع من لا حسابَ له، من رابطٍ أنشأه ' . User::withTrashed()->whereKey($req->created_by)->value('name'));
            self::tellSigned($ap, $signer, $decision, $note);

            return ApprovalResult::ok($decision === 'reject' ? self::REJECTED : self::APPROVED, $ap, false, '');
        });
        if ($res && $res->status >= 400) ApprovalEvents::refused((string) $req->link_id, $signers->filter()->values()->get(0), $res->reason, ['surface' => 'esign', 'note' => $decision]);

        return $res;
    }

    /**
     * في السلسلة المتتابعة: توقيعُ المرء موافقتُه في دوره وحدَه. وثيقةٌ وقّعها أصحابُ خطوتين متتاليتين تأخذهما،
     * ومن وقّع قبل دوره لا يُحتسب له شيء.
     *
     * @param \Illuminate\Support\Collection<int|string, User> $signers
     */
    private static function signedInTurn(Approval $ap, \Illuminate\Support\Collection $signers, string $decision, ?string $note): ApprovalResult
    {
        $res = null;
        while (($turn = ApprovalChain::turn($ap)) !== null && ($u = $signers->get($turn)) !== null && SignedDecision::counts($u, $ap, $decision)) {
            $step = ApprovalChain::step($ap);
            if ($decision !== 'reject') ApprovalChain::take($ap, $u);
            if ($decision === 'reject' || ApprovalChain::turn($ap) === null) {
                self::seal($ap, $decision === 'reject' ? 'مرفوض' : 'معتمد', $u,
                    filled($note) && hub_has_col('approvals', 'decision_note') ? ['decision_note' => mb_substr((string) $note, 0, 2000)] : [], [], 'esign', $step);
                self::tellSigned($ap, $u, $decision, $note);

                return ApprovalResult::ok($decision === 'reject' ? self::REJECTED : self::APPROVED, $ap, false, '');
            }
            $res = ApprovalChain::passOn($ap, $u, surface: 'esign', call: false);
        }
        if ($res) ApprovalChain::call($ap);

        if ($res) return $res;
        $holder = $signers->get((string) ApprovalChain::turn($ap));

        return self::no(self::FORBIDDEN, 403, match (true) {
            $holder === null => 'signed_out_of_turn',
            SignedDecision::may($holder, $ap) => 'signer_one_person',
            default => 'signer_no_right',
        });
    }

    /**
     * **تصفيفُ طلبِ موافقة** — السكّةُ الوحيدة (F3): بدل التنفيذ يُصفَّف طلبٌ بحمولة
     * التعديل ويُشعَر المعتمدون. جسمٌ منقولٌ من `ModuleController::queueApproval`
     * (منزوعَ إعادةِ التوجيه) — يعيد الطلبَ المُنشأ ليبني عليه كلُّ سطحٍ عرضَه: الويبُ
     * إعادةَ توجيهٍ، والجوالُ `APPROVAL_REQUIRED` بوجهةِ `{approvals, id}`.
     *
     * الملفاتُ المرفوعة لا تُؤجَّل (تُستثنى)، وما لا يملك الطالبُ كتابتَه لا يدخل الطابور
     * أصلاً (تنقيةٌ عند الالتقاط بـ`hub_field_mode`) — فلا يُوقَّع على ما لا يُرى.
     *
     * @param string $op  'e' (تعديل) | 'd' (حذف)
     */
    public static function submit(array $def, string $module, string $op, Model $m, Request $r, ?array $onlyKeys = null): Approval
    {
        // وحدةٌ خاصّة: لا يُنسخ ما فيها إلى طلبٍ يقرؤه من لا يقرؤها. وحالُها يطلبها مكتبُها بمفتاحها وحدَه
        if ($onlyKeys === null && Modules\ModuleGate::isPrivate($module)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['approval' => 'التعديلُ والحذفُ في «' . $def['label'] . '» محميّان بموافقة، وما فيها خاصٌّ لا يُكتب في طلبٍ يقرؤه غيرُ أهلها. يفعلهما من يحمل رايةَ الاعتماد.']);
        }
        $payload = null;
        if ($op === 'e') {
            $u = auth()->user();
            $keys = collect($def['fields'])
                ->reject(fn ($f) => in_array($f['type'], ['file', 'img'], true))
                ->reject(fn ($f) => hub_field_mode($u, $module, (string) ($f['key'] ?? '')) !== '')
                ->pluck('key')->push('custom')->all();
            // **حصرٌ صريحٌ بمفاتيحَ مقصودة** (إجراءُ حالةٍ محميّ · Mobile · الطور D):
            // انتقالُ الحالة يُصفَّف بتغييرِ الحالة **وحدَه** — فلا تركب حقولٌ كاتبةٌ
            // أخرى أرسلها العميلُ على قرارِ الحالة خفيةً عن المعتمِد (يعتمد ما يراه لا
            // ما دُسّ معه). null = الحمولةُ الكاملة (تعديلٌ محميّ عبر PUT/PATCH).
            if ($onlyKeys !== null) $keys = array_values(array_intersect($keys, $onlyKeys));
            $payload = collect($r->only($keys))->filter(fn ($v) => $v !== null)->all();
            // ما يرفضه حارسُ السجلّ عند الحفظ لا يُصفّ: يُعتمد فلا يُنفَّذ، ويبقى معلّقاً أبداً
            if ($m instanceof \App\Models\Budget) \App\Support\Metrics\Planning\BudgetPlan::guard(app(ModuleController::class)->payloadPreview($def, $m, $payload));
            $payload = HeldSecrets::seal($module, $payload);
        }

        $name = \Illuminate\Support\Str::limit((string) ($m->{hub_display_col($module)} ?? $m->id), 60);
        // نطاقٌ لكلّ معتمِد — لا يُسنَد ولا يُشعَر باسمِ سجلٍّ خارج حدّه (المالكُ دوماً في المجموعة)
        $approvers = hub_approvers_for($module, $m->id) ?: hub_approvers();

        $ap = DB::transaction(function () use ($m, $def, $module, $op, $r, $name, $approvers, $payload) {
            // السجلُّ يُقفل أوّلاً: تقديمان متزامنان من الشخص نفسه لا يتركان طلبين معلّقين
            $m->newQueryWithoutScopes()->whereKey($m->getKey())->lockForUpdate()->value($m->getKeyName());
            $ap = Approval::create([
                'title'        => ($op === 'd' ? 'حذف ' : 'تعديل ') . $def['label'] . ': ' . $name,
                'type'         => 'عملية محمية',
                'reason'       => $r->input('_reason'),
                'due'          => now()->addDays(3)->toDateString(),
                'project_id'   => $m->project_id ?? null,
                // من يعتمد في شركةٍ بعينها لا يبلغ طلباً بلا شركة. وحيث لا أحدَ كذلك يبقى الطلبُ كما كان
                'company_id'   => CompanyAuthority::approvers($module, (string) $m->id) === [] ? null : RecordCompany::of($module, $m),
                // لا يُسنَد الطلبُ إلى صاحبه ما دام سواه معتمِد — لن يستطيع حسمَه
                'approver_id'  => collect($approvers)->first(fn ($id) => $id !== auth()->id()) ?? $approvers[0] ?? null,
                'mod'          => $module,
                'record_id'    => $m->id,
                'op'           => $op,
                'payload'      => $payload,
                'requested_by' => auth()->id(),
                'status'       => 'معلّق',
                // نسخةُ السجل وقت الطلب — بها يُكشف عند الحسم أنّ أحداً عدّله في الطابور
                'meta'         => ['ver' => (int) ($m->version ?? 0)],
            ]);
            // وما سبقه لصاحبه على السجل نفسه والعملية نفسها يُغلق به، لا يتراكم معه
            if ($old = ApprovalLife::supersede($ap, auth()->user())) {
                $ap->replaced = ['id' => (string) $old->id, 'dropped' => ApprovalChanges::dropped($old, $ap, $m)];
            }

            return $ap;
        });

        foreach ($approvers as $uid) {
            if ($uid === auth()->id()) continue;
            hub_notify($uid, 'approval',
                'طلب موافقة من ' . auth()->user()->name . ': ' . $ap->title, 'approvals', $ap->id);
        }

        return $ap;
    }

    /** ما يُقال لصاحب الطلب حين يُصفّ — وفيه ما حلّ محلَّه إن وُجد. جملةٌ واحدةٌ للويب والجوال */
    public static function replacedLine(Approval $ap): string
    {
        if ($ap->replaced === null) return '';
        $lost = $ap->replaced['dropped'];

        return ' وحلّ محلَّ طلبٍ سابقٍ لك على السجل نفسه' . ($lost
            ? '. وما كان في السابق وليس في هذا لن يُنفَّذ: ' . implode('، ', array_slice($lost, 0, 6)) . (count($lost) > 6 ? ' وغيرُها' : '') . '.' : '.');
    }

    /** إشعارُ صاحب الطلب بقرار الحسم — ولا يُشعَر الحاسمُ نفسَه. false: لم يُبلَّغ أحد، فلا يُقال إنّه أُبلغ */
    private static function tellRequester(Approval $ap, ?User $approver, string $text): bool
    {
        $to = $ap->requester();
        if ($to === null || $to === (string) $approver?->id) return false;
        hub_notify($to, 'approval', $text . ($approver ? ' — بقرار من ' . $approver->name : ' — بتوقيع وثيقته'), 'approvals', $ap->id);

        return true;
    }

    /** والقرارُ بتوقيع الوثيقة يبلغ صاحبَ الطلب كما يبلغه القرارُ من الشاشة */
    private static function tellSigned(Approval $ap, ?User $signer, string $decision, ?string $note): void
    {
        self::tellRequester($ap, $signer, ($decision === 'reject' ? 'رُفض طلبك: ' : 'اعتُمد طلبك: ') . $ap->title . (filled($note) ? " — السبب: {$note}" : ''));
    }
}
