<?php

namespace App\Http\Controllers\Api;

use App\Models\BankAccount;
use App\Models\FinDocument;
use App\Models\Purchase;
use App\Models\Quote;
use App\Support\Assets\PurchaseFlow;
use App\Support\Finance\FinPayment;
use App\Support\Finance\QuoteAcceptance;
use App\Support\Finance\QuoteActions;
use App\Support\Platform\Api;
use App\Support\Platform\Approvals\ApprovingWrite;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * **أفعالٌ ماليّةٌ مختارةٌ على الجوال** (خطّة التطبيق · 4.6) — **عبر المحرّكات الموحّدة
 * وحدها**، وكلٌّ بحرّاسِ فعلِ الويب نفسِه:
 *  • `fin/{id}/pay` ⇐ `FinPayment` (بابُ `fin/{id}/act do=pay`): `fin:e` + النطاق، قفلُ
 *    الحالة داخل المعاملة، حرّاسُ البنك الثلاثة، سجلُّ الحركة، التدقيق، والقيدُ الآليّ عبر
 *    `JournalPosting`. **وخلف تصعيد الجوال** (`action:fin:pay`) — تحريكُ مالٍ من جهازٍ محمول.
 *  • `quotes/{id}/send|accept` ⇐ `QuoteActions` + `QuoteAcceptance` (بابُ `quote/{id}/act`):
 *    `quotes:e` + النطاق + طابورُ الموافقات + قفلُ حقل الحالة + عتبةُ الاعتماد.
 *  • `purchases/{id}/receive` ⇐ `PurchaseFlow` (بابُ `purchase/{id}/act do=receive`):
 *    `purchases:e` + النطاق + الطابور + آلةُ الحالة + الاستلامُ المقفول.
 *
 * كلُّها بـ`Idempotency-Key` (مالكُ الجوال)، ومساراتُها حرفيّةٌ قبل الـcatch-all
 * `{module}/{id}/…`، وأسماؤها `mobile.{fin|quotes|purchases}.*` خارجَ `mobile.resource.*`
 * وخارجَ قائمة `MobilePortalGuard` — فحسابُ العميل ٤٠٤ ولو كانت `fin` ضمن وحداته.
 * الأرقامُ الماليّةُ تُعاد نصوصاً عشريّة (لا `double`)، والمحجوبُ عن الدور `null`.
 */
class MobileFinanceActionsController extends MobileWorkflowController
{
    /** غرضُ تصعيد الجوال لتسجيل الدفعة — مربوطٌ بالفعل لا مِنحةٌ عامة (§41) */
    public const STEPUP_PAY = 'action:fin:pay';

    /** `POST fin/{id}/pay` — `{amount, bankId?, payDate?, payRef?, payNote?}` + تصعيد + Idempotency */
    public function pay(Request $r, string $id): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        $doc = FinPayment::authorize($r->user(), $id);
        $d = $r->validate(FinPayment::payRules(), FinPayment::payMessages(), FinPayment::payAttributes());

        if ($resp = $this->requireStepUp($r, self::STEPUP_PAY)) return $resp;

        return $this->idempotent($r, function () use ($r, $doc, $d) {
            $amount = FinPayment::pay($r->user(), $doc, $d);
            $payments = (array) (((array) $doc->meta)['payments'] ?? []);
            $last = end($payments) ?: [];

            return $this->ok([
                'amount' => $this->money($amount),
                'document' => $this->finShape($doc),
                'payment' => [
                    'amount' => $this->money((float) ($last['amount'] ?? $amount)),
                    'at' => $last['at'] ?? null,
                    'ref' => ($last['ref'] ?? '') !== '' ? (string) $last['ref'] : null,
                    // حسابُ المستند المحجوبُ لا يعود في ردِّ دفعةٍ لم يختر لها صاحبُها حساباً
                    'bank_id' => ($last['bank'] ?? '') !== '' && (! empty($d['bankId']) || hub_field_mode($r->user(), 'fin', 'bankId') !== 'hide') ? (string) $last['bank'] : null,
                    'seq' => count($payments),
                ],
            ]);
        });
    }

    /**
     * `GET fin/{id}/pay-options` — **ما يعرضه نموذجُ «سجّل دفعة» الويبيّ** (`partials/fin_actions`)
     * بلا أثرٍ ولا تصعيد: بوّابةُ الفعل نفسُها (`FinPayment::authorize`: `fin:e` ⇒ ٤٠٣، النطاق ⇒ ٤٠٤)،
     * و`can_pay` بشرطَي النموذج (لا ملغى/مسودة `hub.fin.dead` ⇒ `dead_state`، والمتبقّي > 0 ⇒ `settled`)،
     * والبنوكُ لمن يرى `banks:v` بنطاقه مرتّبةً بالاسم (سقفُ ٥٠ كالويب). حرّاسُ البنك الثلاثة تبقى
     * عند الفعل. و`no_bank_id` ما يُرسَل لـ«بلا حساب»، و`document_bank_unlisted` أنّ تركَ الاختيار يعني
     * حساباً على المستند لا يظهر في القائمة. و`bank_hidden` أنّ حقلَ الحساب محجوبٌ عن الدور: معه
     * `document_bank_unlisted` دائماً أعليه حسابٌ أم لا، و`no_bank_id: null` فلا «بلا حساب» له. المتبقّي نصٌّ
     * عشريّ، وnull إن حُجب الإجماليُّ أو المدفوعُ عن الدور.
     */
    public function payOptions(Request $r, string $id): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        $u = $r->user();
        $doc = FinPayment::authorize($u, $id);
        \App\Support\Access\RecordReads::saw('fin', (string) $doc->id, 'mobile', ['total', 'paid', 'currency', 'bankId']);

        $total = (float) ($doc->total ?? 0);
        $paid = (float) ($doc->paid ?? 0);
        $remain = max(0, $total - $paid);
        $dead = in_array((string) $doc->state, (array) config('hub.fin.dead'), true);
        $masked = hub_field_mode($u, 'fin', 'total') === 'hide' || hub_field_mode($u, 'fin', 'paid') === 'hide';

        $showBankCur = hub_field_mode($u, 'banks', 'currency') !== 'hide';
        $banks = hub_can($u, 'banks', 'v')
            ? hub_scope(BankAccount::query()->whereNull('deleted_at'), 'banks', $u)
                ->orderBy('name')->orderBy('id')->limit(50)->get(['id', 'name', 'currency'])
                ->map(fn ($b) => [
                    'id' => (string) $b->id,
                    'name' => (string) $b->name,
                    'currency' => $showBankCur && filled($b->currency) ? (string) $b->currency : null,
                ])->values()->all()
            : [];
        ['own' => $default, 'unlisted' => $unlisted, 'hidden' => $bankHidden] = FinPayment::documentBank($u, $doc, array_column($banks, 'id'));

        return $this->ok([
            'id' => (string) $doc->id,
            'can_pay' => ! $dead && $remain > 0,
            'reason' => $dead ? 'dead_state' : ($remain <= 0 ? 'settled' : null),
            'remaining' => $masked ? null : $this->money($remain),
            'currency' => $this->field('fin', 'currency', $doc->currency ?: setting('app.currency', 'د.ك')),
            'banks' => $banks,
            'default_bank_id' => $default,
            'document_bank_unlisted' => $unlisted,
            'bank_hidden' => $bankHidden,
            'no_bank_id' => $bankHidden ? null : FinPayment::NO_BANK,
            'step_up_purpose' => self::STEPUP_PAY,
        ]);
    }

    /** `GET quotes/{id}/abilities` — أيرسله ويقبله هذا القارئ، والسببُ إن مُنع (F-041). بوّابتُها بوّابةُ الفعل، وبلا أثر */
    public function quoteAbilities(Request $r, string $id): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        $q = QuoteActions::authorize($r->user(), $id);
        \App\Support\Access\RecordReads::saw('quotes', (string) $q->id, 'mobile', ['status']);
        $e = QuoteActions::eligibility($r->user(), $q);

        return $this->ok([
            'id' => (string) $q->id,
            'send' => self::button($e['send'], QuoteActions::WHY) + ['outcome' => $e['outcome'], 'step_up_purpose' => $e['confirm'] ? ApprovingWrite::PURPOSE : null],
            'accept' => self::button($e['accept'], QuoteActions::WHY),
        ]);
    }

    /** `GET purchases/{id}/abilities` — أيستلمه هذا القارئ، والسببُ إن مُنع (F-041) */
    public function purchaseAbilities(Request $r, string $id): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        $p = PurchaseFlow::authorize($r->user(), $id);
        \App\Support\Access\RecordReads::saw('purchases', (string) $p->id, 'mobile', ['status']);

        return $this->ok(['id' => (string) $p->id, 'receive' => self::button(PurchaseFlow::whyNotReceive($r->user(), $p), PurchaseFlow::WHY)]);
    }

    /** @param array<string, string> $words @return array{allowed: bool, reason: ?string, says: ?string} */
    private static function button(?string $why, array $words): array
    {
        return ['allowed' => $why === null, 'reason' => $why, 'says' => $why === null ? null : $words[$why]];
    }

    /** `POST quotes/{id}/send` — إرسالٌ بعتبة اعتماد (`sent` أو `escalated` للمراجعة الداخليّة) */
    public function quoteSend(Request $r, string $id): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        $q = $this->quote($r, $id);
        if ($q instanceof Response) return $q;

        return $this->idempotent($r, function () use ($r, $q) {
            $outcome = QuoteActions::send($r->user(), $q);

            return $this->ok(['outcome' => $outcome, 'quote' => $this->quoteShape($q->fresh() ?? $q)]);
        });
    }

    /** `POST quotes/{id}/accept` — قبولٌ بمحرّكه الواحد (متكرّرٌ بلا أثر: `accepted=false`) */
    public function quoteAccept(Request $r, string $id): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        $q = $this->quote($r, $id);
        if ($q instanceof Response) return $q;

        return $this->idempotent($r, function () use ($r, $q) {
            $accepted = QuoteActions::accept($r->user(), $q, QuoteAcceptance::VIA_MOBILE);

            return $this->ok(['accepted' => $accepted, 'quote' => $this->quoteShape($q->fresh() ?? $q)]);
        });
    }

    /** `POST purchases/{id}/receive` — استلامُ أمر الشراء (حركاتُ مخزونٍ مؤكّدة · idempotent) */
    public function purchaseReceive(Request $r, string $id): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        $p = PurchaseFlow::authorize($r->user(), $id);
        if ($why = hub_block_if_queued('purchases')) return Api::error(Api::APPROVAL_REQUIRED, 409, $why);

        // آلةُ الحالة **داخل** التنفيذ العديم الأثر: إعادةُ المحاولة بالمفتاح نفسِه تعيد الردَّ
        // المحفوظ قبل أن يُسأل «من أيّ حالة؟» (فالأمرُ صار مستلَماً بالمحاولة الأولى)
        return $this->idempotent($r, function () use ($r, $p) {
            PurchaseFlow::guardTransition($p, 'receive');
            [$made, $skipped, $already] = PurchaseFlow::receive($r->user(), $p);
            $fresh = Purchase::whereKey($p->id)->firstOrFail();

            return $this->ok([
                'moves' => $made, 'skipped' => $skipped, 'already' => $already,
                'purchase' => [
                    'id' => (string) $fresh->id,
                    'doc_no' => $this->field('purchases', 'no', $fresh->doc_no),
                    'status' => $this->field('purchases', 'status', $fresh->status),
                    'received_at' => $this->field('purchases', 'receivedAt',
                        $fresh->received_at ? substr((string) $fresh->received_at, 0, 10) : null),
                ],
            ]);
        });
    }

    /* ────────── مساعِدات ────────── */

    /** بوّابةُ العرض: `quotes:e` + النطاق + طابورُ الموافقات (٤٠٩ APPROVAL_REQUIRED) */
    private function quote(Request $r, string $id): Quote|Response
    {
        $q = QuoteActions::authorize($r->user(), $id);
        if ($why = hub_block_if_queued('quotes')) return Api::error(Api::APPROVAL_REQUIRED, 409, $why);

        return $q;
    }

    private function finShape(FinDocument $doc): array
    {
        $total = (float) ($doc->total ?? 0);
        $paid = (float) ($doc->paid ?? 0);
        $hideTotal = hub_field_mode(auth()->user(), 'fin', 'total') === 'hide';
        $hidePaid = hub_field_mode(auth()->user(), 'fin', 'paid') === 'hide';

        return [
            'id' => (string) $doc->id,
            'doc_no' => $this->field('fin', 'no', $doc->doc_no),
            'kind' => $this->field('fin', 'kind', $doc->kind),
            'state' => $this->field('fin', 'state', $doc->state),
            'currency' => $this->field('fin', 'currency', $doc->currency),
            'total' => $hideTotal ? null : $this->money($total),
            'paid' => $hidePaid ? null : $this->money($paid),
            'remaining' => ($hideTotal || $hidePaid) ? null : $this->money(max(0, $total - $paid)),
        ];
    }

    private function quoteShape(Quote $q): array
    {
        return [
            'id' => (string) $q->id,
            'doc_no' => $this->field('quotes', 'no', $q->doc_no),
            'title' => $this->field('quotes', 'title', $q->title),
            'status' => $this->field('quotes', 'status', $q->status),
            // ختمُ الإرسال والقبول يقول الحالة
            'sent_at' => $this->field('quotes', 'status', self::iso($q->sent_at)),
            'accepted_at' => $this->field('quotes', 'status', self::iso($q->accepted_at)),
        ];
    }

    /** قيمةُ حقلٍ بحكم `hub_field_mode` — المحجوبُ null */
    private function field(string $module, string $key, $value)
    {
        return hub_field_mode(auth()->user(), $module, $key) === 'hide' ? null : $value;
    }

    /** مبلغٌ عشريٌّ آمنٌ نصّاً (ثلاثُ خاناتٍ — لا `double` على السلك) */
    private function money(float $v): string
    {
        return number_format($v, 3, '.', '');
    }
}
