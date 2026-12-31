<?php

namespace App\Support\Finance;

use App\Models\Quote;
use App\Models\User;
use App\Support\Platform\Approvals\ApprovingWrite;
use App\Support\Platform\Modules\FieldMask;
use App\Support\Security\StepUp;

/**
 * **إرسالُ عرضِ السعر وقبولُه — القاعدةُ الواحدة للسطحَين** (CPQ · TECH_DEBT #29 ·
 * خطّة التطبيق 4.6). مُستخرَجةٌ من `QuoteController@act` (`send`/`accept`) كي يستدعيها
 * الويبُ والجوالُ حرفاً:
 *
 *  • **البوّابة** `quotes:e` (٤٠٣) + العرضُ ضمن `hub_scope` (٤٠٤)؛ وطابورُ الموافقات
 *    (`hub_needs_approval`) لا تلتفّ عليه أزرارُ المسار.
 *  • **الإرسال بعتبة اعتماد**: مبلغٌ/خصمٌ/هامشٌ يتجاوز العتبة ⇒ «مراجعة داخلية» وإشعارُ
 *    المعتمدين المنطَّقين على العرض — إلّا لحامل `approve`/`quotes:approve`/المالك.
 *    وإلّا يُختم `sent_at` وتُؤرشف النسخةُ المُصدَرة ويُقلب «مُرسل» (حقلُ الحالة غيرُ مقفول).
 *  • **القبول** بمحرّكه الواحد `QuoteAcceptance` (القفلُ + المعاملة + الأرشيف + التدقيق)،
 *    متكرّرٌ بلا أثر.
 */
final class QuoteActions
{
    public const SENT = 'sent';

    public const ESCALATED = 'escalated';

    /** بوّابةُ أفعال العرض: `quotes:e` ثمّ النطاق */
    public static function authorize(User $actor, string $id): Quote
    {
        abort_unless(hub_can($actor, 'quotes', 'e'), 403, 'إجراءات العرض تتطلب صلاحية تعديل');

        return hub_scope(Quote::query(), 'quotes', $actor)->findOrFail($id);
    }

    /** ما يُعرض له زرُّ الإرسال وزرُّ القبول، وما بعدهما قرارٌ مضى */
    public const SENDABLE = ['مسودة', 'مراجعة داخلية', 'معتمد', 'قيد التفاوض'];

    public const ACCEPTABLE = ['مُرسل', 'قيد التفاوض'];

    public const WHY = [
        'queued' => 'تعديلُ العروض عندك يمرّ بالموافقات: عدّله من نموذجه ليُرفع الطلب',
        'status_locked' => 'حالةُ العرض ليست لدورك: لا تُغيَّر من هنا',
        'accepted' => 'قُبل العرضُ من قبل',
        'wrong_state' => 'لا يصحّ هذا والعرضُ في حالته الآن',
        'under_review' => 'ينتظر من يعتمده: قيمتُه أو خصمُه أو هامشُه تجاوز الحدّ',
    ];

    /**
     * **أيظهر الزرّ، وما سببُه إن لم يظهر؟** (F-041) قراءةٌ بلا أثر، والفعلُ يفحص من جديد.
     * الحالةُ المحجوبة سببُها `status_locked` أيّاً كانت، فلا يُستدلّ بالجواب عليها. ومن حُجب عنه ما يُقاس
     * به الحدُّ (القيمةُ أو الخصمُ أو الكلفة) لا يُقال له إلامَ يؤول إرسالُه: ذلك يقول أين هو من الحدّ.
     *
     * @return array{send: ?string, accept: ?string, outcome: ?string, confirm: bool} السببُ لكلِّ زرّ أو null إن جاز، وما يؤول إليه الإرسال، وهل يُسأل عن هويّته
     */
    public static function eligibility(User $actor, Quote $q): array
    {
        $mode = hub_field_mode($actor, 'quotes', 'status');
        $why = hub_needs_approval($actor, 'quotes', 'e') ? 'queued' : ($mode === 'hide' ? 'status_locked' : null);
        if ($why !== null) return ['send' => $why, 'accept' => $why, 'outcome' => null, 'confirm' => false];

        $st = (string) $q->status;
        $past = in_array($st, QuoteAcceptance::ACCEPTED, true) ? 'accepted' : 'wrong_state';
        $over = self::isOverLimit($q);
        $raises = $over && ! self::approves($actor);
        $isBlind = self::isBlindToLimit($actor);
        $send = match (true) {
            ! in_array($st, self::SENDABLE, true) => $past,
            ($raises || $isBlind && ! self::approves($actor)) && $st === 'مراجعة داخلية' => 'under_review',
            default => $mode !== '' && ($isBlind || ! $raises) ? 'status_locked' : null,
        };

        return ['send' => $send, 'accept' => ! in_array($st, self::ACCEPTABLE, true) ? $past : ($mode !== '' ? 'status_locked' : null),
            'outcome' => $send !== null || $isBlind ? null : ($raises ? self::ESCALATED : self::SENT),
            'confirm' => $send === null && $over && ! $raises && ! $isBlind && StepUp::forApprovals()];
    }

    /** من يملك أن يرسل ما تجاوز الحدّ بلا إحالة */
    private static function approves(User $actor): bool
    {
        return hub_flag($actor, 'approve') || hub_can($actor, 'quotes', 'approve') || hub_is_owner($actor);
    }

    /** أحُجب عنه ما يُقاس به حدٌّ مضبوط؟ فالجوابُ عن الحدّ يقول له المحجوب */
    private static function isBlindToLimit(User $actor): bool
    {
        $uses = [];
        if ((float) setting('quotes.approve_amount', 0) > 0) $uses[] = 'total';
        if ((float) setting('quotes.approve_discount', 0) > 0) array_push($uses, 'total', 'discount');
        if ((float) setting('quotes.margin_floor', 0) > 0) array_push($uses, 'total', 'cost');

        return FieldMask::hidden('quotes', $uses, $actor);
    }

    private static function isOverLimit(Quote $q): bool
    {
        $amountAt = (float) setting('quotes.approve_amount', 0);
        $discAt = (float) setting('quotes.approve_discount', 0);
        $discPct = ((float) $q->total + (float) $q->discount) > 0
            ? (float) $q->discount / ((float) $q->total + (float) $q->discount) * 100 : 0;
        // **حاجزُ الهامش** (CPQ): هامشٌ دون الحدّ المضبوط يستوجب اعتماداً كالمبلغ والخصم (٠ = مطفأ)
        $floorAt = (float) setting('quotes.margin_floor', 0);
        $margin = $q->margin();

        return ($amountAt > 0 && (float) $q->total >= $amountAt)
            || ($discAt > 0 && $discPct >= $discAt)
            || ($floorAt > 0 && $margin !== null && $margin < $floorAt);
    }

    /** **إرسالٌ للعميل بعتبةِ اعتماد** — يعيد `sent` أو `escalated` (أُحيل للمراجعة الداخليّة) */
    public static function send(User $actor, Quote $q): string
    {
        $needs = self::isOverLimit($q);

        if ($needs && ! self::approves($actor)) {
            // **نطاقٌ لكلّ مستلم**: لا يُسرَّب عنوانُ العرض ومبلغُه لمعتمِدٍ معزولٍ عن شركته/عميله
            foreach (array_unique(hub_approvers_for('quotes', $q->id)) as $oid) {
                if ($oid && $oid !== $actor->getKey()) {
                    $noSum = FieldMask::hiddenFrom($oid, 'quotes', ['total', 'currency']);
                    hub_notify($oid, 'approval', 'عرضٌ ينتظر اعتمادَ الإرسال: ' . ($q->title ?: $q->doc_no)
                        . ' — ' . ($noSum ? 'قيمتُه محجوبة عن دورك' : Currency::text($q->total, $q->currency)), 'quotes', $q->id);
                }
            }
            $q->status = 'مراجعة داخلية';
            $q->save();

            return self::ESCALATED;
        }
        // تجاوز العتبةَ ومن يرسله يعتمد العروض: فإرسالُه هو الاعتماد
        if ($needs) {
            self::guardStatusField($actor);
            ApprovingWrite::ask();
        }

        if (! $q->sent_at) $q->sent_at = now();

        // **أرشفةُ العرض المُصدَر** (CPQ هـ): لقطةٌ ثابتةٌ لحظةَ الإرسال — سلامةٌ تاريخيّة
        QuoteAcceptance::archive($q, 'إرسال', $actor->getKey());

        self::setStatus($actor, $q, 'مُرسل');

        return self::SENT;
    }

    /**
     * **القبول** بمحرّكه الواحد — يعيد true إن قُبل بهذا النداء، وfalse إن كان مقبولاً
     * من قبل (بلا أثر). حقلُ الحالة المقفولُ لدوره ٤٠٣ (قفلُ الحقل يسري على أزرار المسار).
     */
    public static function accept(User $actor, Quote $q, string $via = QuoteAcceptance::VIA_WEB): bool
    {
        self::guardStatusField($actor);

        return QuoteAcceptance::byUser($q, $actor, $via);
    }

    /** قلبُ الحالة من أزرار المسار (غير القبول) + إطلاقُ حدثها الدلاليّ */
    public static function setStatus(User $actor, Quote $q, string $status): void
    {
        self::guardStatusField($actor);

        $q->status = $status;
        $q->save();

        \App\Support\Platform\FlowRunner::fire('status', 'quotes', $q, $status);
    }

    /** حقلُ الحالة «قراءة فقط» لدوره ⇒ لا يُقلب من أزرار المسار */
    public static function guardStatusField(User $actor): void
    {
        abort_if(hub_field_mode($actor, 'quotes', 'status') !== '', 403,
            'حقل الحالة مقفولٌ لدورك (قراءة فقط) — لا يُغيَّر من أزرار المسار');
    }
}
