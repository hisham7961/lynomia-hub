<?php

namespace App\Support\Law\Terms;

use App\Models\Contract;
use App\Models\ContractInvoice;
use App\Models\FinDocument;
use App\Models\User;
use App\Support\Money\CurrencyCode;
use Brick\Math\BigDecimal;

/**
 * فواتيرُ العقد كما يقرؤها هذا الحساب: مبلغُها منها الآن، ولا يُكتب فيها شيء. والفاتورةُ لا تُنسب إلى عقدٍ بالتخمين: يربطها إنسان.
 */
final class TermInvoices
{
    public const OFFERED = 100;

    private const OTHERS = 'لعميلٍ آخر';

    private const NOT_OF = 'ليست من ';

    private const READS = ['no', 'kind', 'companyId', 'date', 'due', 'amount', 'tax', 'total', 'paid', 'currency', 'state'];

    public static function reads(User $u): bool
    {
        return hub_can($u, 'fin', 'v') && array_filter(self::READS, fn (string $f) => hub_field_mode($u, 'fin', $f) === 'hide') === [];
    }

    /** @return array{word: string, kinds: list<string>} أيُّ مستنداتٍ تُقابَل بهذا العقد: ما نبيعه أم ما نشتريه */
    public static function side(Contract $c): array
    {
        $sells = $c->type === 'عقد عميل' || ($c->type !== 'عقد مورد' && filled($c->client_id));

        return $sells ? ['word' => 'فواتير المبيعات', 'kinds' => ['فاتورة مبيعات']] : ['word' => 'فواتير المشتريات والمصروفات', 'kinds' => ['فاتورة مشتريات', 'مصروف']];
    }

    /** اسمُ قائمة الفواتير لهذا الحساب: «مبيعات» تقول نوعَ العقد */
    public static function word(User $u, Contract $c): string
    {
        return array_filter(['type', 'clientId'], fn (string $f) => hub_field_mode($u, 'contracts', $f) === 'hide') === [] ? self::side($c)['word'] : 'المستندات المالية';
    }

    /** لماذا لا تُحسب على هذا العقد؟ */
    public static function unfit(FinDocument $d, Contract $c): ?string
    {
        return match (true) {
            $d->trashed() => 'محذوفة',
            in_array((string) $d->state, (array) config('hub.fin.dead'), true) => '«' . $d->state . '»',
            ! in_array((string) $d->kind, self::side($c)['kinds'], true) => self::NOT_OF . self::side($c)['word'],
            (string) $d->company_id !== (string) $c->company_id => 'لشركةٍ أخرى',
            filled($c->client_id) && filled($d->client_id) && (string) $d->client_id !== (string) $c->client_id => self::OTHERS,
            default => null,
        };
    }

    /**
     * ما رُبط بكلِّ عقد. و`doc` فارغٌ حين لا يراه هذا الحساب.
     *
     * @param  list<Contract>  $all
     * @return array<string, list<array{link: ContractInvoice, doc: ?FinDocument, void: ?string}>>
     */
    public static function linked(User $u, array $all): array
    {
        $its = array_combine(array_map(fn (Contract $c) => (string) $c->id, $all), $all);
        $links = $its === [] ? collect() : ContractInvoice::live()->whereIn('contract_id', array_keys($its))->orderBy('created_at')->orderBy('id')->get();
        $docs = $links->isEmpty() || ! self::reads($u) ? [] : hub_scope(FinDocument::withTrashed()->whereIn('id', $links->pluck('fin_document_id')->all()), 'fin', $u)->orderBy('id')->get()->keyBy('id')->all();
        $out = array_fill_keys(array_keys($its), []);
        foreach ($links as $l) {
            $d = $docs[(string) $l->fin_document_id] ?? null;
            $void = $d === null ? null : self::unfit($d, $its[(string) $l->contract_id]);
            // من حُجب عنه العميلُ أو نوعُ العقد لا يدلّه عليه السبب
            $out[(string) $l->contract_id][] = ['link' => $l, 'doc' => $d, 'void' => $void !== null && ! self::mayLink($u) && ($void === self::OTHERS || str_starts_with($void, self::NOT_OF)) ? 'ليست من هذا العقد' : $void];
        }

        return $out;
    }

    /** ربطٌ لم يعد عقدُه يقرؤها: حُذف العقدُ أو انتقل إلى شركةٍ أخرى. فلا يحبسها عن غيره */
    public static function isAdrift(ContractInvoice $l, FinDocument $d): bool
    {
        return ! Contract::query()->whereKey($l->contract_id)->where('company_id', $d->company_id)->exists();
    }

    /**
     * ما قد يكون من هذا العقد ولم يُربط: من شركته، ولعميله أو مشروعه. وبلا عميلٍ ولا مشروعٍ: مستنداتُ الشركة.
     *
     * @return list<FinDocument>
     */
    public static function offered(User $u, Contract $c): array
    {
        if (! self::mayLink($u)) return [];
        $q = hub_scope(FinDocument::query(), 'fin', $u)->where('company_id', $c->company_id)->whereIn('kind', self::side($c)['kinds'])
            ->where(fn ($w) => $w->whereNull('state')->orWhereNotIn('state', (array) config('hub.fin.dead')))
            ->whereNotIn('id', ContractInvoice::query()->whereNotNull('live_key')->whereIn('contract_id', Contract::query()->where('company_id', $c->company_id)->select('id'))->select('live_key'));
        if (filled($c->client_id) || filled($c->project_id)) $q->where(fn ($w) => $w->when(filled($c->client_id), fn ($x) => $x->orWhere('client_id', $c->client_id))->when(filled($c->project_id), fn ($x) => $x->orWhere('project_id', $c->project_id)));
        if (filled($c->client_id)) $q->where(fn ($w) => $w->whereNull('client_id')->orWhere('client_id', $c->client_id));

        return array_values($q->orderByDesc('date')->orderByDesc('created_at')->orderBy('id')->limit(self::OFFERED)->get()->all());
    }

    /** يربط من يقرأ الفواتيرَ ويعرف لمن هي وما نوعُ العقد: ما يُعرض للربط وما يُرفض يقولهما */
    public static function mayLink(User $u): bool
    {
        return self::reads($u) && array_filter(['clientId', 'projectId'], fn (string $f) => hub_field_mode($u, 'fin', $f) === 'hide' || hub_field_mode($u, 'contracts', $f) === 'hide') === [] && hub_field_mode($u, 'contracts', 'type') !== 'hide';
    }

    /** ما يُقابَل بالبند، أو سببُ أنّه لا يُقابَل @param ?string $tax in · out · null لا يقوله العقد @return array{0: ?BigDecimal, 1: ?string} */
    public static function worth(FinDocument $d, ?string $tax, string $currency): array
    {
        $n = $d->doc_no;
        $iso = CurrencyCode::iso($d->currency);
        if ($iso === null) return [null, "عملةُ {$n} غيرُ معروفة"];
        if ($iso !== $currency) return [null, "{$n} بعملةٍ أخرى ({$iso})، ولا تُجمع عملتان"];
        $total = BigDecimal::of((string) $d->total);
        if ($tax === 'in') return [$total, null];
        if ($tax === 'out') return $d->amount === null ? [null, "المبلغُ قبل الضريبة غيرُ مكتوبٍ في {$n}"] : [BigDecimal::of((string) $d->amount), null];
        // العقدُ لا يقول: لا يهمّ حين لا ضريبةَ في الفاتورة
        if ($d->tax !== null && BigDecimal::of((string) $d->tax)->isZero()) return [$total, null];
        if ($d->amount !== null && BigDecimal::of((string) $d->amount)->isEqualTo($total)) return [$total, null];

        return [null, $d->tax === null ? "ضريبةُ {$n} غيرُ مكتوبة، ولا يقول البندُ أتدخل في مبلغه" : "في {$n} ضريبة، ولا يقول البندُ أتدخل في مبلغه"];
    }

    /** ما بقي من إجماليّها، أو null: «المدفوع» غيرُ مكتوب */
    public static function owed(FinDocument $d): ?BigDecimal
    {
        if ($d->state === 'مدفوعة') return BigDecimal::zero();
        if ($d->paid === null) return null;

        return BigDecimal::max(BigDecimal::of((string) $d->total)->minus((string) $d->paid), BigDecimal::zero());
    }
}
