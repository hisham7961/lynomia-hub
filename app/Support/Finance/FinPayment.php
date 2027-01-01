<?php

namespace App\Support\Finance;

use App\Models\BankAccount;
use App\Models\FinDocument;
use App\Models\User;
use App\Support\Access\CompanyAuthority;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * **الدفعةُ على المستند الماليّ وعكسُها — المحرّكُ الواحد للسطحَين** (الجولة 1 · F15/F16 ·
 * TECH_DEBT #29 · خطّة التطبيق 4.6). مُستخرَجٌ حرفاً من `FinController` كي يستدعيه الويبُ
 * (`fin/{id}/act`) والجوالُ (`fin/{id}/pay`) معاً — لا بابَ ثانٍ ينحرف:
 *
 *  • **البوّابة** `fin:e` + المستندُ ضمن `hub_scope` (يحرسها المُنادي قبل النداء كالويب).
 *  • **قفلُ الحالة** داخل المعاملة وعلى الصفّ المقفول: لا دفعةَ على ملغى/مسودة
 *    (`hub.fin.dead`)، ولا على المسدَّد، ولا تتجاوز المتبقّي.
 *  • **حرّاسُ البنك الثلاثة** على البنك الفعليّ الذي يتحرّك رصيدُه: `banks:e` أو
 *    `banks:bankPost`، والنطاق، والعملة.
 *  • **سجلُّ الحركة** في `meta.payments` + حدثُ `status` + أثرُ تدقيقٍ + قيدُ يوميةٍ آليّ
 *    عبر `JournalPosting::postBalanced` (رابطُ المصدر `(fin, id, payment:ن)` يمنع الازدواج).
 */
final class FinPayment
{
    /** القيمةُ الصريحةُ لـ«بلا بنك» في الدفعةِ وعكسِها — الغيابُ يعني «لم يختر»، وهذه تعني «اختار ألّا بنك» */
    public const NO_BANK = 'none';

    /** في `meta`: بنكُ المدفوعِ الذي سبق سجلَّ الدفعات، يُحفَظ قبل أن تُبدّل دفعةٌ تاليةٌ بنكَ المستند */
    private const BEFORE_BANK = 'before_bank';

    /**
     * من حُجب عنه حسابُ المستند (`fin.bankId`) لا يعرف أعليه حسابٌ أم لا. فاختيارُه «بلا حساب» يُردّ على كلِّ
     * مستندٍ بجملةٍ واحدة، وإلا سُجّل نقداً ما على مستنده حسابٌ وهو لا يدري. وما يُردّ لأجل ذلك الحساب
     * (ترحيلٌ أو نطاقٌ أو عملة) لا يُقال له سببُه: السببُ نفسُه يقول إنّ على المستند حساباً.
     */
    private const VEILED_NONE = 'حسابُ المستند محجوبٌ عنك، فلا تُسجَّل دفعتُه «بلا حساب». اتركها كما هي، أو اختر حساباً، أو اطلبها ممّن يراه';

    private const VEILED_OWN = 'لم تُسجَّل الدفعة، وحسابُ المستند محجوبٌ عنك. اختر حساباً، أو اطلبها ممّن يراه';

    private const VEILED_BACK = 'لم تُعكَس الدفعة، وحسابُها محجوبٌ عنك. اطلب عكسَها ممّن يراه';

    /** قواعدُ الدفعة (المبلغُ بفواصلَ لا يُفسَّر بصمت) */
    public static function payRules(): array
    {
        return [
            'amount'  => 'required|numeric|min:0.001',
            'bankId'  => ['nullable', 'string', Rule::when(fn ($in) => ($in->bankId ?? null) !== self::NO_BANK, ['exists:bank_accounts,id'])],
            'payDate' => 'nullable|date',
            'payRef'  => 'nullable|string|max:200',
            'payNote' => 'nullable|string|max:500',
        ];
    }

    public static function payMessages(): array
    {
        return ['amount.numeric' => 'مبلغ الدفعة غير مقروء — اكتبه رقماً عشرياً صريحاً بلا فواصل آلاف (مثل 2.500 أو 2500.000)'];
    }

    public static function payAttributes(): array
    {
        return ['amount' => 'مبلغ الدفعة', 'bankId' => 'الحساب البنكي',
            'payDate' => 'تاريخ الدفعة', 'payRef' => 'مرجع الدفعة', 'payNote' => 'ملاحظة الدفعة'];
    }

    public static function reverseRules(): array
    {
        // `bankId` لا يُسأل عنه `exists`: الحُكمُ لسجلِّ دفعاتِ المستند (`reverseBank`)، وردٌّ
        // يفرّق «غير موجود» عن «موجودٌ ولا دفعةَ منه» يكشف بنوكَ غيرِك
        return ['amount' => 'required|numeric|min:0.001', 'reason' => 'required|string|max:500',
            'bankId' => 'nullable|string|max:64'];
    }

    public static function reverseMessages(): array
    {
        return [
            'amount.numeric'  => 'مبلغ العكس غير مقروء — اكتبه رقماً عشرياً صريحاً بلا فواصل آلاف',
            'reason.required' => 'سببُ العكس إلزاميّ — يُوثَّق في سجل التدقيق فلا يقع تراجعٌ ماليّ بلا أثر',
        ];
    }

    /** بوّابةُ الدفعة: `fin:e` ثمّ المستندُ ضمن النطاق (٤٠٤ خارجه) — نظيرُ `FinController@act` */
    public static function authorize(User $actor, string $id): FinDocument
    {
        abort_unless(hub_can($actor, 'fin', 'e'), 403, 'تسجيل الدفعات يتطلب صلاحية تعديل المالية');

        return hub_scope(FinDocument::query(), 'fin', $actor)->findOrFail($id);
    }

    /**
     * **حرّاسُ البنك الثلاثة** — الصلاحيةُ (banks:e **أو** المفتاحُ الدقيق `bankPost`)،
     * والنطاقُ، والعملة — على البنك الفعليّ الذي يتحرّك رصيده، داخل المعاملة. و`$bankId`
     * بنكُ الحركةِ حين يخالف بنكَ المستند (عكسُ دفعةٍ دُفعت من غيره)؛ وغيابُه بنكُ المستند. و`$veil`
     * ما يُقال بدل السبب لمن حُجب عنه الحسابُ ولم يختره.
     */
    public static function guardBankPosting(User $actor, FinDocument $fresh, ?string $bankId = null, bool $back = false, ?string $veil = null): void
    {
        $no = self::bankRefusal($actor, $fresh, $bankId ?? (string) $fresh->bank_id, $back);
        abort_if($no !== null, 422, $veil ?? (string) $no);
    }

    private static function bankRefusal(User $actor, FinDocument $fresh, string $bankId, bool $back): ?string
    {
        if (! CompanyAuthority::may($actor, 'banks', 'e', $bankId) && ! CompanyAuthority::may($actor, 'banks', 'bankPost', $bankId)) {
            return 'توجيه الدفعة لحساب بنكي يحرّك رصيده — ويتطلب صلاحية تعديل البنوك أو مفتاح «قيد قبضٍ/صرفٍ بنكيّ»';
        }
        if (! hub_scope(BankAccount::query(), 'banks', $actor)->whereKey($bankId)->exists()) return 'الحساب البنكي خارج نطاقك — اختر حساباً من شركاتك';
        if ($back) return null;      // العكسُ يردّ إلى البنك ما خرج من رصيده بعينه، ولو صُحّحت عملتُه بعد الدفعة
        $bcur = trim((string) BankAccount::whereKey($bankId)->value('currency'));
        $dcur = trim((string) ($fresh->currency ?? ''));

        // `KWD` و«د.ك» عملةٌ واحدةٌ باسمين — والردُّ لاختلافِ العملة لا لاختلافِ كتابتِها
        return $bcur !== '' && $dcur !== '' && ! Currency::same($bcur, $dcur)
            ? "عملة الحساب ({$bcur}) تخالف عملة المستند ({$dcur}) — لا تحويلَ أسعارٍ في النظام، اختر حساباً بعملة المستند" : null;
    }

    /** حقلُ «الحساب البنكي» محجوبٌ عن دوره */
    private static function veiled(User $actor): bool
    {
        return hub_field_mode($actor, 'fin', 'bankId') === 'hide';
    }

    /**
     * **حسابُ المستند في نموذج الدفعة** — للويب والجوال معاً: `own` هو إن كان بين المعروض فيُختار سلفاً،
     * و`unlisted` حين عليه حسابٌ لا يظهر للقارئ فيُسمّى له بلا اسمه (فتركُ الاختيار يعنيه). وحقلٌ محجوبٌ
     * عن الدور `hidden`، و`unlisted` معه دائماً أعليه حسابٌ أم لا: ثابتٌ لا يكشف شيئاً، ويُبقي النموذجَ على
     * «حساب المستند». و«بلا حساب» ليست له (`pay`).
     *
     * @param  array<int, string>  $listed  معرّفاتُ الحسابات المعروضة
     * @return array{own: ?string, unlisted: bool, hidden: bool}
     */
    public static function documentBank(User $actor, FinDocument $doc, array $listed): array
    {
        if (self::veiled($actor)) return ['own' => null, 'unlisted' => true, 'hidden' => true];
        $own = (string) $doc->bank_id;
        $shown = in_array($own, $listed, true);

        return ['own' => $shown ? $own : null, 'unlisted' => ! $shown && $own !== '', 'hidden' => false];
    }

    /**
     * **صافي ما دُفع من كلِّ بنكٍ على هذا المستند** — من `meta.payments` لا من `bank_id`، وهو سقفُ
     * ما يُعكَس من كلٍّ منها.
     *
     * `bank_id` المستندِ آخرُ بنكٍ اختير، والدفعاتُ قد تكون من بنوكٍ شتّى: دفعةُ أوّلِ الشهر
     * من الوطنيّ وثانيتُها من بيتك، والعكسُ على `bank_id` كان يخصم من بيتك ما لم يدخله.
     * وكلُّ صفٍّ في السجلِّ يحمل بنكَه (والعكوسُ سالبة)، فالصافي جمعٌ بالبنك.
     *
     * **والمدفوعُ قبل أن يوجد السجلّ** (`paid` أكبرُ من مجموعه) بنكُه ما كان على المستند حين
     * سُجّلت أوّلُ دفعةٍ بعده (`meta.before_bank`)، وقبلها بنكُ المستند كما كان يُعامَل.
     *
     * **وصافٍ سالب** عكسٌ سُجِّل قديماً على غير بنكه: فالسجلُّ لا يقول أين المالُ الآن، والسقفُ
     * المدفوعُ كلُّه، والاختيارُ للإنسان من البنوك التي لم يستوِ صافيها.
     *
     * @return array<string, float> معرّفُ البنك (أو `''` لما لم يمرّ ببنك) ⇒ ما يُعكَس منه
     */
    public static function bankNets(FinDocument $doc): array
    {
        $own = (string) ($doc->bank_id ?? '');
        $meta = (array) ($doc->meta ?? []);
        $nets = [];
        foreach ((array) ($meta['payments'] ?? []) as $p) {
            if (! is_array($p)) continue;
            $bank = array_key_exists('bank', $p) ? (string) $p['bank'] : $own;
            $nets[$bank] = ($nets[$bank] ?? 0.0) + (float) ($p['amount'] ?? 0);
        }

        if (($before = self::unlogged($doc)) > 0) {
            $from = array_key_exists(self::BEFORE_BANK, $meta) ? (string) $meta[self::BEFORE_BANK] : $own;
            $nets[$from] = ($nets[$from] ?? 0.0) + $before;
        }

        $nets = array_filter(array_map(fn ($v) => round($v, 3), $nets), fn ($v) => $v != 0);
        if (array_filter($nets, fn ($v) => $v < 0)) $nets = array_fill_keys(array_keys($nets), round((float) ($doc->paid ?? 0), 3));

        return array_filter($nets, fn ($v) => $v > 0);
    }

    /** ما في «المدفوع» ولا صفَّ له في السجلّ */
    private static function unlogged(FinDocument $doc): float
    {
        $rows = array_filter((array) (((array) ($doc->meta ?? []))['payments'] ?? []), 'is_array');

        return round((float) ($doc->paid ?? 0) - array_sum(array_map(fn ($p) => (float) ($p['amount'] ?? 0), $rows)), 3);
    }

    /**
     * ما لم يَعُد له حسابٌ قائم: حُذف بعد الدفعة. يُعكَس ما دُفع منه ولا يتحرّك رصيد — وإلّا بقي
     * المستندُ «مدفوعاً» بلا بابٍ إلى تصحيحه.
     *
     * @param  array<int|string, mixed>  $nets
     * @return array<int, string>
     */
    private static function gone(array $nets): array
    {
        $ids = array_values(array_filter(array_map('strval', array_keys($nets)), fn ($id) => $id !== ''));

        return $ids ? array_values(array_diff($ids, BankAccount::whereKey($ids)->pluck('id')->map(fn ($id) => (string) $id)->all())) : [];
    }

    /** مبلغٌ من المدفوع بين قوسين — أو لا شيءَ لمن حُجب عنه المدفوع */
    private static function sum(User $actor, float $v, ?string $cur, string $prefix = ''): string
    {
        return hub_field_mode($actor, 'fin', 'paid') === 'hide' ? '' : ' (' . $prefix . Currency::format($v, $cur) . ')';
    }

    /**
     * **ما يختار منه الإنسانُ حين دُفع المستندُ من أكثرَ من بنك** — للنموذج ولرسالةِ الردّ.
     *
     * بنكٌ خارج نطاقِ القارئ لا يُسمّى ولا يُعَدّ. ومن لا يرى البنوكَ (أو حُجب عنه حقلُ بنكِ
     * المستند) وله ترحيلٌ عليها يُميّزها برقمٍ لا باسم، ومن حُجب عنه المدفوعُ لا تُقال له المبالغ.
     * وما حُذف حسابُه يُقال «حساب محذوف»، وهو مثلُ «بلا حساب» لكلِّ من له العكس: لا رصيدَ يتحرّك.
     *
     * @return array<string, string> القيمةُ المُرسَلة في `bankId` ⇒ نصُّ الخيار
     */
    public static function reverseChoices(User $actor, FinDocument $doc): array
    {
        $nets = self::bankNets($doc);
        $gone = self::gone($nets);
        $ids = array_values(array_diff(array_filter(array_map('strval', array_keys($nets)), fn ($id) => $id !== ''), $gone));
        $mayPost = hub_can($actor, 'banks', 'v') || hub_can($actor, 'banks', 'e') || hub_can($actor, 'banks', 'bankPost');
        $names = $ids && $mayPost
            ? hub_scope(BankAccount::query(), 'banks', $actor)->whereKey($ids)
                ->orderBy('name')->orderBy('id')->pluck('name', 'id')->all()
            : [];
        $named = hub_can($actor, 'banks', 'v') && hub_field_mode($actor, 'fin', 'bankId') !== 'hide'
            && hub_field_mode($actor, 'banks', 'name') !== 'hide';

        $out = [];
        $n = 0;
        foreach ($names as $id => $name) {
            $n++;
            $out[(string) $id] = ($named ? (string) $name : 'حساب بنكي ' . $n) . self::sum($actor, $nets[$id], $doc->currency, 'حتى ');
        }
        sort($gone);
        foreach ($gone as $i => $id) {
            $out[$id] = 'حساب محذوف' . (count($gone) > 1 ? ' ' . ($i + 1) : '') . self::sum($actor, $nets[$id], $doc->currency, 'حتى ');
        }
        if (isset($nets[''])) $out[self::NO_BANK] = 'بلا حساب بنكي' . self::sum($actor, $nets[''], $doc->currency, 'حتى ');

        return $out;
    }

    /**
     * **البنكُ الذي يُعكَس منه** — `''` لما لم يمرّ ببنك. واحدٌ صافيه موجبٌ فهو هو؛ وأكثرُ من
     * واحدٍ فالإنسانُ يختار، ولا يُخمَّن عنه. ولا يُعكَس من بنكٍ أكثرُ من صافيه.
     */
    private static function reverseBank(User $actor, FinDocument $fresh, float $amount, ?string $asked): string
    {
        $nets = self::bankNets($fresh);
        $asked = trim((string) $asked);

        if ($asked !== '') {
            $bank = $asked === self::NO_BANK ? '' : $asked;
            // بنكٌ لا دفعةَ منه، وبنكٌ منه دفعةٌ خارج نطاقك: ردٌّ واحدٌ لا يفرّق بينهما
            abort_unless(isset($nets[$bank]) && ($bank === '' || count($nets) === 1
                || isset(self::reverseChoices($actor, $fresh)[$bank])), 422,
                'لا دفعاتِ قائمةً على هذا المستند من الحساب المختار — اختر الحسابَ الذي دُفعت منه');
        } elseif (count($nets) > 1) {
            $choices = self::reverseChoices($actor, $fresh);
            abort(422, 'دُفع هذا المستند من أكثر من حساب — اختر الحسابَ الذي تُعكَس دفعتُه'
                . ($choices ? ': ' . implode('، ', $choices) : ' — والحساباتُ خارج نطاقك، فاطلبه ممّن يملكها'));
        } else {
            $bank = (string) (array_key_first($nets) ?? '');
        }

        $net = $nets[$bank] ?? 0.0;
        abort_if($amount > $net, 422,
            'مبلغ العكس (' . Currency::format($amount, $fresh->currency) . ') أكبر من صافي ما دُفع من هذا الحساب' . self::sum($actor, $net, $fresh->currency)
            . ' — اعكس كلَّ حسابٍ بما دُفع منه');

        return $bank;
    }

    /** سجلُّ الحركة في `meta.payments` على المستند نفسِه (السكّةُ القائمة) */
    public static function appendPaymentRecord(User $actor, FinDocument $fresh, float $amount, array $extra = []): void
    {
        $meta = (array) ($fresh->meta ?? []);
        $meta['payments'][] = $extra + [
            'amount' => round($amount, 3),
            'bank'   => (string) ($fresh->bank_id ?? ''),
            'by'     => (string) $actor->getKey(),
            'ts'     => now()->toIso8601String(),
        ];
        $fresh->meta = $meta;
    }

    /**
     * **تسجيلُ دفعة** — يعيد المبلغَ المسجَّل فعلاً (مقصوصاً إلى المتبقّي)، و`$doc` يحمل
     * الحصيلةَ بعد المعاملة (الحالة/المدفوع). `$d` مُتحقَّقٌ بـ`payRules()`.
     *
     * والحسابُ ثلاثُ حالات: معرّفٌ يصير بنكَ المستند ويتحرّك، و`none` «بلا حساب» فلا يتحرّك رصيدٌ
     * ولو كان على المستند بنك، والغيابُ بنكُ المستند إن كان له. ومن حُجب عنه الحسابُ ليس له `none`.
     */
    public static function pay(User $actor, FinDocument $doc, array $d): float
    {
        abort_if(in_array((string) $doc->state, (array) config('hub.fin.dead'), true), 422,
            'لا دفعات على مستند ملغى أو مسودة — فعّله أولاً');

        $none = ($d['bankId'] ?? null) === self::NO_BANK;
        $veiled = self::veiled($actor);
        abort_if($none && $veiled, 422, self::VEILED_NONE);

        $prev = (string) $doc->state;
        $bankId = '';
        $amount = DB::transaction(function () use ($actor, $d, $doc, $none, $veiled, &$bankId) {
            $fresh = FinDocument::lockForUpdate()->findOrFail($doc->id);

            // الحارسُ يُعاد داخل القفل — بين الفحص والكتابة نافذةٌ يُلغى فيها المستند
            abort_if(in_array((string) $fresh->state, (array) config('hub.fin.dead'), true), 422,
                'لا دفعات على مستند ملغى أو مسودة — فعّله أولاً');

            $paid = (float) ($fresh->paid ?? 0);
            $total = (float) ($fresh->total ?? 0);
            $remain = max(0, $total - $paid);
            abort_if($remain <= 0, 422, 'المستند مسدّد بالكامل أصلاً');

            // لا دفعة تتجاوز المتبقي — الفائض خطأ إدخال لا إيراد
            $amount = min((float) $d['amount'], $remain);

            // مدفوعٌ سبق السجلَّ لا يعرف بنكَه إلا المستندُ الآن — فيُحفَظ قبل أن تُبدّله هذه الدفعة
            $meta = (array) ($fresh->meta ?? []);
            if (self::unlogged($fresh) > 0 && ! array_key_exists(self::BEFORE_BANK, $meta)) {
                $fresh->meta = [self::BEFORE_BANK => (string) ($fresh->bank_id ?? '')] + $meta;
            }

            if (! $none && ! empty($d['bankId'])) $fresh->bank_id = $d['bankId'];
            $bankId = $none ? '' : (string) $fresh->bank_id;

            if ($bankId !== '') {
                self::guardBankPosting($actor, $fresh, $bankId, veil: $veiled && empty($d['bankId']) ? self::VEILED_OWN : null);
            }

            $fresh->paid = $paid + $amount;
            $fresh->state = $fresh->paid >= $total ? 'مدفوعة' : 'مدفوعة جزئياً';
            self::appendPaymentRecord($actor, $fresh, $amount, [
                'bank' => $bankId,
                'at'   => (string) ($d['payDate'] ?? now()->toDateString()),
                'ref'  => (string) ($d['payRef'] ?? ''),
                'note' => (string) ($d['payNote'] ?? ''),
            ]);
            $fresh->save();

            // رصيد البنك يتحرك باتجاه المستند: قبضٌ للدخل وصرفٌ للمصروف
            if ($bankId !== '' && ($bank = BankAccount::lockForUpdate()->find($bankId))) {
                $sign = in_array((string) $fresh->kind, config('hub.fin.income'), true) ? 1 : -1;
                $bank->balance = (float) ($bank->balance ?? 0) + $sign * $amount;
                $bank->saveQuietly();   // حركة مشتقة من الدفعة الموثقة — لا ضجيج تدقيق مزدوج
            }

            $doc->setRawAttributes($fresh->getAttributes(), true);

            return $amount;
        });

        if ($doc->state !== $prev) {
            \App\Support\Platform\FlowRunner::fire('status', 'fin', $doc, $doc->state);
        }
        hub_audit('دفعة', 'fin', $doc->id,
            ($doc->doc_no ?: $doc->id) . ' — ' . Currency::format($amount, $doc->currency) . ' ' . ($doc->currency ?: '')
            . (! empty($d['payDate']) ? ' — بتاريخ ' . $d['payDate'] : '')
            . (! empty($d['payRef']) ? ' — مرجع: ' . $d['payRef'] : '')
            . ($none ? ' — بلا حساب' : ''));

        self::autoJournal($doc, $amount, on: $d['payDate'] ?? null, bankId: $bankId);

        return $amount;
    }

    /** **عكسُ دفعة** بسببٍ إلزاميّ — نفسُ المعاملة والقفل والحرّاس، وقيدٌ معاكس */
    public static function reverse(User $actor, FinDocument $doc, array $d): float
    {
        $prev = (string) $doc->state;
        $bankId = '';
        $gone = false;
        $amount = DB::transaction(function () use ($actor, $d, $doc, &$bankId, &$gone) {
            $fresh = FinDocument::lockForUpdate()->findOrFail($doc->id);

            $paid = round((float) ($fresh->paid ?? 0), 3);
            abort_if($paid <= 0, 422, 'لا مدفوعَ على هذا المستند ليُعكس');
            $amount = round((float) $d['amount'], 3);
            abort_if($amount > $paid, 422,
                'مبلغ العكس (' . Currency::format($amount, $fresh->currency) . ') أكبر من المدفوع' . self::sum($actor, $paid, $fresh->currency) . ' — لا يُعكس ما لم يُدفع');

            // البنكُ من سجلِّ الدفعات لا من `bank_id` — والحارسان على ما يتحرّك فعلاً، والمحذوفُ لا يتحرّك
            $bankId = self::reverseBank($actor, $fresh, $amount, isset($d['bankId']) ? (string) $d['bankId'] : null);
            $gone = self::gone([$bankId => 1]) !== [];
            if ($bankId !== '' && ! $gone) {
                self::guardBankPosting($actor, $fresh, $bankId, back: true, veil: self::veiled($actor) && empty($d['bankId']) ? self::VEILED_BACK : null);
            }

            $fresh->paid = round($paid - $amount, 3);
            if (in_array((string) $fresh->state, ['مدفوعة', 'مدفوعة جزئياً'], true)) {
                $total = round((float) ($fresh->total ?? 0), 3);
                $fresh->state = $fresh->paid <= 0 ? 'معتمدة'
                    : ($fresh->paid >= $total ? 'مدفوعة' : 'مدفوعة جزئياً');
            }
            self::appendPaymentRecord($actor, $fresh, -$amount, ['reason' => (string) $d['reason'], 'bank' => $bankId]);
            $fresh->save();

            if ($bankId !== '' && ($bank = BankAccount::lockForUpdate()->find($bankId))) {
                $sign = in_array((string) $fresh->kind, config('hub.fin.income'), true) ? -1 : 1;
                $bank->balance = (float) ($bank->balance ?? 0) + $sign * $amount;
                $bank->saveQuietly();
            }

            $doc->setRawAttributes($fresh->getAttributes(), true);

            return $amount;
        });

        if ($doc->state !== $prev) {
            \App\Support\Platform\FlowRunner::fire('status', 'fin', $doc, $doc->state);
        }
        hub_audit('عكس دفعة', 'fin', $doc->id,
            ($doc->doc_no ?: $doc->id) . ' — ' . Currency::format($amount, $doc->currency) . ' ' . ($doc->currency ?: '')
            . ' — السبب: ' . $d['reason'] . ($gone ? ' — من حساب محذوف، فلم يتحرّك رصيد' : ''));

        self::autoJournal($doc, $amount, reverse: true, bankId: $bankId);

        return $amount;
    }

    /**
     * قيد يومية آلي للدفعة عبر المحرّك الواحد `JournalPosting::postBalanced` — خلف
     * `finance.auto_journal`؛ رابطُ المصدر `(fin, id, payment:ن|reversal:ن)` يمنع الازدواج.
     * والقيدُ بتاريخ الدفعة `$on` لا بيوم إدخالها، ولا يسبق يومَه: المؤرَّخةُ لاحقاً قيدُها اليوم.
     * وطرفُ النقدِ (بنكٌ أم صندوق) من **بنكِ الحركة** `$bankId` (`''` = بلا بنك) لا من بنكِ المستند.
     */
    public static function autoJournal(FinDocument $doc, float $amount, bool $reverse = false, ?string $on = null, ?string $bankId = null): void
    {
        if (! JournalPosting::enabled()) return;

        try {
            $map = JournalPosting::accountsMap();
            $income = in_array((string) $doc->kind, config('hub.fin.income'), true);
            $moneyCode = (string) (($bankId ?? (string) $doc->bank_id) !== '' ? ($map['bank'] ?? '') : ($map['cash'] ?? ''));
            $otherCode = (string) ($income ? ($map['sales'] ?? '') : ($map['exp'] ?? ''));

            $money = JournalPosting::resolveAccount($moneyCode, $doc->company_id);
            $other = JournalPosting::resolveAccount($otherCode, $doc->company_id);
            if (! $money || ! $other) return;   // خريطة غير مكتملة — لا قيد أعرج

            $seq = count((array) (((array) $doc->meta)['payments'] ?? []));

            JournalPosting::postBalanced([
                'doc_no' => 'JE-' . ($doc->doc_no ?: substr($doc->id, 0, 8)) . '-' . now()->format('His'),
                'date' => min($on ? Carbon::parse($on)->toDateString() : now()->toDateString(), now()->toDateString()),
                'description' => ($reverse ? 'عكس ' : '') . ($income ? 'قبض' : 'صرف') . ' دفعة على ' . ($doc->doc_no ?: $doc->id),
                'reference' => (string) $doc->doc_no,
                'state' => 'مرحّل',
                'fin_id' => $doc->id,
                'project_id' => $doc->project_id,
                'company_id' => $doc->company_id,
                'meta' => ['posted_at' => now()->toIso8601String(), 'auto' => $reverse ? 'payment_reversal' : 'payment'],
            ], $reverse
                ? [
                    ['cc_id' => $doc->cc_id, 'acc_id' => $income ? $other : $money, 'debit' => $amount, 'credit' => 0,
                     'memo' => $income ? 'عكس الإيراد' : 'عكس سداد الدفعة'],
                    ['cc_id' => $doc->cc_id, 'acc_id' => $income ? $money : $other, 'debit' => 0, 'credit' => $amount,
                     'memo' => $income ? 'عكس قبض الدفعة' : 'عكس المصروف'],
                ]
                : [
                    ['cc_id' => $doc->cc_id, 'acc_id' => $income ? $money : $other, 'debit' => $amount, 'credit' => 0,
                     'memo' => $income ? 'قبض الدفعة' : 'المصروف'],
                    ['cc_id' => $doc->cc_id, 'acc_id' => $income ? $other : $money, 'debit' => 0, 'credit' => $amount,
                     'memo' => $income ? 'الإيراد' : 'سداد الدفعة'],
                ],
                ['module' => FinDocument::MODULE, 'id' => $doc->id, 'key' => ($reverse ? 'reversal:' : 'payment:') . $seq]);
        } catch (\Throwable $e) {
            report($e);   // القيد الآلي لا يُفشل تسجيل الدفعة نفسها
        }
    }
}
