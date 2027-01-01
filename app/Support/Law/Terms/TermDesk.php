<?php

namespace App\Support\Law\Terms;

use App\Models\Attachment;
use App\Models\Contract;
use App\Models\ContractInvoice;
use App\Models\ContractTerm;
use App\Models\FinDocument;
use App\Models\User;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use App\Support\Law\SpendPaper;
use App\Support\Money\CurrencyCode;
use App\Support\Platform\TwoPeople;
use App\Support\Security\StepUp;
use Brick\Math\BigDecimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Terms/{Terms,Drafts,Aside}.php
 *
 * **ما يُكتب من بنود العقد.** بندٌ بلا مقطعٍ من ملفّ العقد لا يُحفظ. ويتحقّق منه شخصٌ لم يكتبه، ثم لا يُعاد كتابتُه: يُستبدل ببندٍ
 * آخر يُتحقَّق منه، أو يُنهى بسببه. وربطُ الفاتورة يقول إنّها من هذا العقد، ولا يكتب فيها شيئاً.
 */
final class TermDesk
{
    public const AUDIT = 'بند عقد';

    public const KINDS = ['price' => 'السعر', 'instalment' => 'دفعة', 'credit' => 'مهلة السداد', 'deadline' => 'موعد'];

    public const TAX = ['in' => 'المبلغ شاملٌ الضريبة', 'out' => 'المبلغ قبل الضريبة'];

    public const STATES = ['waiting' => 'ينتظر التحقّق', 'verified' => 'تُحقِّق منه', 'dropped' => 'رُدّ', 'replaced' => 'استُبدل', 'ended' => 'انتهى'];

    public const CURRENCIES = ['KWD', 'SAR', 'AED', 'BHD', 'QAR', 'OMR', 'USD', 'EUR', 'GBP'];

    public const DOES = ['write', 'verify', 'drop', 'end', 'link', 'unlink'];

    /** للويب والجوال @return array<string, mixed> */
    public static function rules(): array
    {
        $s = fn (int $n) => ['nullable', 'string', 'max:' . $n];

        return ['do' => ['required', 'string', 'in:' . implode(',', self::DOES)], 'term' => $s(36), 'kind' => $s(12), 'label' => $s(200), 'amount' => $s(30), 'currency' => $s(3), 'tax' => $s(3), 'due_on' => $s(10), 'days' => $s(6),
            'quote' => $s(4000), 'file' => $s(36), 'page' => $s(6), 'by_hand' => $s(1), 'replaces' => $s(36), 'reason' => $s(300), 'document' => $s(36), 'link' => $s(36)];
    }

    /** @param array<string, mixed> $in @return string ما تمّ */
    public static function act(User $u, Contract $c, string $do, array $in): string
    {
        abort_unless(TermScope::mayWrite($u, (string) $c->company_id), 403, 'بنودُ العقد يكتبها من يعدّل العقدَ ومبلغَه');
        $s = fn (string $k) => trim(hub_str($in[$k] ?? null));

        return DB::transaction(function () use ($u, $c, $do, $s) {
            Contract::query()->whereKey($c->id)->lockForUpdate()->value('id');   // كاتبٌ واحدٌ للعقد في الوقت الواحد
            $c = TermScope::contract($u, (string) $c->id) ?? abort(404);
            abort_unless(TermScope::mayWrite($u, (string) $c->company_id), 403, 'بنودُ العقد يكتبها من يعدّل العقدَ ومبلغَه');   // وقد نُقل إلى شركةٍ أخرى

            return match ($do) {
                'write' => self::write($u, $c, $s),
                'verify' => self::verify($u, $c, $s('term')),
                'drop' => self::close($u, $c, $s('term'), 'waiting', 'dropped', $s('reason')),
                'end' => self::close($u, $c, $s('term'), 'verified', 'ended', $s('reason')),
                'link' => self::link($u, $c, $s('document'), $s('term')),
                'unlink' => self::unlink($u, $c, $s('link')),
                default => abort(404),
            };
        }, 3);
    }

    /** لماذا لا يتحقّق منه هذا الحساب؟ null = يتحقّق */
    public static function whyNotVerify(User $u, ContractTerm $t, string $company): ?string
    {
        if (! TermScope::mayWrite($u, $company)) return 'يتحقّق من البند من يعدّل العقدَ ومبلغَه';

        return TwoPeople::whyNot($u, self::hands($t)) === null ? null : (TwoPeople::blocks($u, self::hands($t)) ? 'لا يتحقّق أحدٌ من بندٍ كتبه. يتحقّق منه زميلٌ غيرُه' : TwoPeople::whyNot($u, self::hands($t)));
    }

    // ── داخلي ──

    /** @param callable(string): string $s */
    private static function write(User $u, Contract $c, callable $s): string
    {
        $kind = $s('kind');
        self::refuse(! isset(self::KINDS[$kind]), 'kind', 'اختر نوعَ البند.');
        $old = $s('replaces') === '' ? null : self::find($u, $c, $s('replaces'), 'verified')['term'];
        self::refuse($old !== null && $old->kind !== $kind, 'kind', 'البندُ الذي يُستبدل من نوعٍ آخر.');
        self::refuse($old !== null && ContractTerm::query()->where('replaces_id', $old->id)->where('state', 'waiting')->exists(), 'replaces', 'لهذا البند بديلٌ ينتظر التحقّق.');
        self::refuse(mb_strlen($s('label')) < 3, 'label', 'سمِّ البندَ، مثل «الدفعة الثانية».');

        $row = ['amount' => null, 'currency' => null, 'tax' => null, 'due_on' => null, 'days' => null];
        if (in_array($kind, ['price', 'instalment'], true)) {
            self::refuse(! in_array($s('currency'), self::CURRENCIES, true), 'currency', 'اختر العملة.');
            [$amount, $wrong] = SpendPaper::typed($s('amount'), $s('currency'));
            self::refuse($wrong !== null, 'amount', (string) $wrong);
            self::refuse($s('tax') !== '' && ! isset(self::TAX[$s('tax')]), 'tax', 'اختر من القائمة.');
            $row = ['amount' => $amount, 'currency' => $s('currency'), 'tax' => $s('tax') ?: null] + $row;
        }
        if (in_array($kind, ['instalment', 'deadline'], true)) {
            $due = $s('due_on');
            self::refuse($due === '' && $kind === 'deadline', 'due_on', 'اكتب الموعد.');
            self::refuse($due !== '' && ! \App\Support\Law\Facts\FactShape::isDay($due), 'due_on', 'اكتب الموعدَ تاريخاً صحيحاً.');
            $row['due_on'] = $due ?: null;
        }
        if ($kind === 'credit') {
            $days = \App\Support\Platform\Digits::latin($s('days'));
            self::refuse(preg_match('/^\d{1,3}$/D', $days) !== 1, 'days', 'اكتب المهلةَ بالأيام، من صفر إلى 999.');
            $row['days'] = (int) $days;
        }

        $quote = Passage::tidy($s('quote'));
        self::refuse(mb_strlen($quote) < Passage::LEAST, 'quote', 'انسخ نصَّ البند من ملفّ العقد. بندٌ بلا مقطعٍ لا يُحفظ.');
        self::refuse(mb_strlen($quote) > Passage::MOST, 'quote', 'المقطعُ أطولُ من ' . Passage::MOST . ' حرف. انسخ ما يقول البندَ وحدَه.');
        $a = TermScope::papers($u, $c)[$s('file')] ?? null;
        self::refuse($a === null, 'file', 'اختر الملفَّ الذي فيه المقطع.');
        $page = \App\Support\Platform\Digits::latin($s('page'));
        self::refuse($page !== '' && (preg_match('/^\d{1,4}$/D', $page) !== 1 || (int) $page < 1), 'page', 'اكتب رقمَ الصفحة.');
        $in = Passage::isIn($a, $quote);
        if ($in !== true) {
            // ملفٌّ من صورٍ لا يُطابَق آلياً: يُكتب مكانُه، ويقول كاتبُه إنّه نقله، ويرى ذلك من يتحقّق
            $why = $in === false ? 'لم نجد هذا المقطعَ في نصّ الملفّ. انسخه كما هو' : 'لا يُقرأ نصُّ هذا الملفّ كلُّه آلياً';
            self::refuse($page === '' || $s('by_hand') !== '1', $page === '' ? 'page' : 'by_hand', $why . '. وإن نقلتَه بيدك فاكتب رقمَ صفحته وعلّم على ذلك.');
        }

        self::refuse(self::isWritten($u, $c, $row + ['kind' => $kind, 'label' => $s('label'), 'quote_sum' => hash('sha256', $quote), 'attachment_id' => (string) $a->id, 'file_sum' => (string) $a->checksum]), 'quote', 'كُتب هذا البندُ من قبل.');
        $t = ContractTerm::create($row + ['contract_id' => $c->id, 'kind' => $kind, 'label' => $s('label'), 'quote' => $quote, 'quote_sum' => hash('sha256', $quote), 'attachment_id' => $a->id, 'file_sum' => $a->checksum,
            'page' => $page === '' ? null : (int) $page, 'is_matched' => $in === true, 'state' => 'waiting', 'replaces_id' => $old?->id, 'written_by' => $u->id]);
        self::log($c, $a, $t, $old === null ? 'كُتب' : 'كُتب بديلٌ له');

        return 'حُفظ البند، وينتظر زميلاً يتحقّق منه';
    }

    private static function verify(User $u, Contract $c, string $id): string
    {
        ['term' => $t, 'file' => $a] = self::find($u, $c, $id, 'waiting');
        self::refuse(($why = self::whyNotVerify($u, $t, (string) $c->company_id)) !== null, 'term', $why . '.');
        self::refuse($a->trashed() || (string) $a->checksum !== (string) $t->file_sum, 'term', 'الملفُّ الذي أُخذ منه المقطعُ حُذف أو تبدّل. رُدّ البندَ واكتبه من الملفّ القائم.');
        $seen = TermScope::terms($u, [(string) $c->id])[(string) $c->id] ?? [];
        $old = $t->replaces_id === null ? null : ContractTerm::query()->where('contract_id', $c->id)->where('state', 'verified')->find($t->replaces_id);
        // لا يُنهي بنداً لا يراه
        self::refuse($old !== null && array_filter($seen, fn (array $x) => $x['term']->id === $old->id) === [], 'term', 'لا يُتحقَّق من هذا البند من حسابك. يتحقّق منه زميلٌ آخر.');
        self::refuse($t->replaces_id !== null && $old === null, 'term', 'البندُ الذي يستبدله لم يعد قائماً. رُدّه واكتب بنداً جديداً.');
        // سعران قائمان بعملةٍ واحدة، أو مهلتان: لا يُعرف بأيِّهما يُقابَل. ويُسأل عمّا يراه هذا الحسابُ وحدَه، فلا يدلّ الردُّ على بندٍ من ورقةٍ سرية
        foreach ($seen as ['term' => $x]) {
            self::refuse($x->state === 'verified' && $x->id !== $old?->id && $x->kind === $t->kind && in_array($t->kind, ['price', 'credit'], true) && $x->currency === $t->currency, 'term', 'للعقد «' . self::KINDS[$t->kind] . '» قائمٌ من قبل. استبدله أو أنهِه أوّلاً.');
        }
        StepUp::demand('action:terms:verify');
        $t->update(['state' => 'verified', 'decided_by' => $u->id, 'decided_at' => now()]);
        if ($old !== null) {
            $old->update(['state' => 'replaced', 'closed_by' => $u->id, 'closed_at' => now()]);
            ContractInvoice::live()->where('contract_id', $c->id)->where('term_id', $old->id)->update(['term_id' => $t->id, 'updated_at' => now()]);
        }
        self::log($c, $a, $t, 'تُحقِّق منه');
        if (TwoPeople::isOwn($u, self::hands($t))) hub_audit(TwoPeople::AUDIT_OWNER_SELF, null, null, 'بندُ عقد', ['company_id' => $c->company_id, 'reason' => 'كاتبُ البند هو من تحقّق منه، وهذا للمالك وحدَه', 'after' => ['term' => (string) $t->id]]);

        return 'تُحقِّق من البند، ويُقابَل الآن بالفواتير';
    }

    private static function close(User $u, Contract $c, string $id, string $from, string $to, string $reason): string
    {
        ['term' => $t, 'file' => $a] = self::find($u, $c, $id, $from);
        self::refuse(mb_strlen($reason) < 5, 'reason', 'اكتب السبب.');
        if ($to === 'ended') StepUp::demand('action:terms:end');
        $t->update(['state' => $to, 'closed_by' => $u->id, 'closed_at' => now(), 'closed_reason' => hub_fit($reason, 300)]);
        // الفاتورةُ تبقى من العقد، ولا تبقى من بندٍ لم يعد قائماً
        ContractInvoice::live()->where('contract_id', $c->id)->where('term_id', $t->id)->update(['term_id' => null, 'updated_at' => now()]);
        self::log($c, $a, $t, $to === 'ended' ? 'أُنهي' : 'رُدّ');

        return $to === 'ended' ? 'أُنهي البند' : 'رُدّ البند';
    }

    private static function link(User $u, Contract $c, string $id, string $term): string
    {
        abort_unless(TermInvoices::mayLink($u), 403, 'يربط الفاتورةَ من يقرأ الفواتير');
        $t = $term === '' ? null : self::find($u, $c, $term, 'verified')['term'];
        self::refuse($t !== null && $t->kind !== 'instalment', 'term', 'تُربط الفاتورةُ بدفعة، أو بالعقد كلِّه.');
        FinDocument::query()->whereKey($id)->lockForUpdate()->value('id');   // لا يأخذها عقدان معاً
        $d = $id === '' ? null : hub_scope(FinDocument::query(), 'fin', $u)->find($id);
        self::refuse($d === null, 'document', 'اختر الفاتورةَ من القائمة.');
        self::refuse(($why = TermInvoices::unfit($d, $c)) !== null, 'document', "لا تُربط: {$d->doc_no} {$why}.");
        $id = (string) $d->id;   // لا كما أُرسل: الحروفُ الكبيرةُ تُطابقه في MySQL ولا تساويه
        // قراءةٌ تقفل: لقطةُ المعاملة أقدمُ من قفل الفاتورة، فلا ترى من سبق
        $taken = 'هذه الفاتورةُ مربوطةٌ بعقدٍ من قبل.';
        foreach (ContractInvoice::query()->tap(fn ($q) => $q->where('live_key', $id)->orderBy('id')->lockForUpdate())->get() as $l) {
            self::refuse(! TermInvoices::isAdrift($l, $d), 'document', $taken);
            $l->update(['live_key' => null, 'removed_by' => $u->id, 'removed_at' => now()]);
        }
        try {
            ContractInvoice::create(['contract_id' => $c->id, 'term_id' => $t?->id, 'fin_document_id' => $id, 'live_key' => $id, 'linked_by' => $u->id]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['document' => $taken]);
        }
        // رقمُ الفاتورة لا يُكتب في أثر العقد: يقرؤه من لا يقرأ الفواتير
        hub_audit(self::AUDIT, 'contracts', (string) $c->id, 'رُبطت فاتورةٌ بالعقد', ['company_id' => $c->company_id, 'after' => ['document' => $id]]);

        return 'رُبطت الفاتورة';
    }

    private static function unlink(User $u, Contract $c, string $id): string
    {
        abort_unless(TermInvoices::mayLink($u), 403, 'يربط الفاتورةَ من يقرأ الفواتير');
        $l = ContractInvoice::live()->where('contract_id', $c->id)->find($id);
        // وفاتورةٌ لا يراها جوابُها جوابُ ما فُكّ
        self::refuse($l === null || ! hub_scope(FinDocument::withTrashed()->whereKey($l->fin_document_id), 'fin', $u)->exists(), 'link', 'فُكّ هذا الربطُ من قبل.');
        $l->update(['live_key' => null, 'removed_by' => $u->id, 'removed_at' => now()]);
        hub_audit(self::AUDIT, 'contracts', (string) $c->id, 'فُكّ ربطُ فاتورةٍ بالعقد', ['company_id' => $c->company_id, 'after' => ['document' => (string) $l->fin_document_id]]);

        return 'فُكّ الربط';
    }

    /** البندُ إن كان يراه وعلى حاله. وما لا يراه جوابُه جوابُ ما لا وجودَ له @return array{term: ContractTerm, file: Attachment} */
    private static function find(User $u, Contract $c, string $id, string $state): array
    {
        foreach (TermScope::terms($u, [(string) $c->id])[(string) $c->id] ?? [] as $x) if ((string) $x['term']->id === $id && $x['term']->state === $state) return $x;
        throw ValidationException::withMessages(['term' => 'لا بندَ بهذا الرابط على هذه الحال. ربما بُتّ فيه بعد أن فتحتَ الصفحة.']);
    }

    private static function hands(ContractTerm $t): object
    {
        return (object) ['created_by' => $t->written_by];
    }

    /**
     * أكُتب هذا البندُ نفسُه من قبل؟ ودفعتان بلا موعدٍ من مقطعٍ واحدٍ يفرّق بينهما الاسم.
     *
     * @param  array<string, mixed>  $new
     */
    private static function isWritten(User $u, Contract $c, array $new): bool
    {
        foreach (TermScope::terms($u, [(string) $c->id])[(string) $c->id] ?? [] as ['term' => $x]) {
            if (! in_array($x->state, ['waiting', 'verified'], true)) continue;
            $same = array_filter(['kind', 'quote_sum', 'attachment_id', 'file_sum', 'currency', 'tax', 'days'], fn (string $k) => (string) $x->$k !== (string) $new[$k]) === []
                && $x->due_on?->toDateString() === $new['due_on'] && ($x->amount === null ? $new['amount'] === null : $new['amount'] !== null && BigDecimal::of((string) $x->amount)->isEqualTo((string) $new['amount']));
            if ($same && ($new['due_on'] !== null || $new['kind'] !== 'instalment' || $x->label === $new['label'])) return true;
        }

        return false;
    }

    /**
     * بلا اسم البند ولا مبلغه ولا سببه، ولا يُكتب على العقد: أثرُه يقرؤه من لا يفتح الملفَّ، وقد تصير الورقةُ سريةً من بعد.
     * وما وقع للبند في صفحته، لمن يراه.
     */
    private static function log(Contract $c, Attachment $a, ContractTerm $t, string $what): void
    {
        $extra = ['company_id' => $c->company_id, 'after' => ['term' => (string) $t->id, 'kind' => $t->kind, 'state' => $t->state]];
        if (DocumentPolicy::privileged($a)) {
            [$module, $record, $name, $extra] = Privilege::trail($a, $extra);
            hub_audit(self::AUDIT, $module, $record, $name, $extra);

            return;
        }
        hub_audit(self::AUDIT, null, null, 'بندُ عقدٍ ' . $what, $extra);
    }

    /** @phpstan-assert false $when */
    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
