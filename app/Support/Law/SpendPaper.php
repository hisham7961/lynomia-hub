<?php

namespace App\Support\Law;

use App\Models\FinDocument;
use App\Models\User;
use App\Support\Finance\Currency;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * مستندُ صرفٍ قائمٌ في «المحاسبة والفواتير» كما يقرؤه هذا الحساب. مبلغُه يُقرأ منه كلَّ مرّةٍ ولا يُنسخ، ولا يُكتب فيه شيء.
 */
final class SpendPaper
{
    /** ما يُعرض للاختيار من مستندات الشركة، والأحدثُ أولاً */
    public const OFFERED = 100;

    /** ما يُقرأ من المستند. ومن حُجب عنه واحدٌ منها لا يعرف مبلغَه */
    private const READS = ['no', 'kind', 'companyId', 'total', 'paid', 'currency', 'state'];

    public static function reads(?User $u): bool
    {
        return hub_can($u, 'fin', 'v') && array_filter(self::READS, fn (string $f) => hub_field_mode($u, 'fin', $f) === 'hide') === [];
    }

    /** بمعرّفاتها، والمحذوفُ معها ليُقال إنه حُذف @param list<string> $ids @return array<string, FinDocument> */
    public static function readable(?User $u, array $ids): array
    {
        if ($ids === [] || ! self::reads($u)) return [];

        return hub_scope(FinDocument::withTrashed()->whereIn('id', $ids), 'fin', $u)->orderBy('id')->get()->keyBy('id')->all();
    }

    /** لماذا لا يصلح مستندَ صرفٍ لهذه الشركة؟ */
    public static function unfit(FinDocument $d, string $company): ?string
    {
        return match (true) {
            $d->trashed() => 'المستندُ محذوف،',
            in_array((string) $d->state, (array) config('hub.fin.dead'), true) => 'المستندُ «' . $d->state . '»،',
            ! in_array((string) $d->kind, (array) config('hub.fin.expense'), true) => 'المستندُ ليس مستندَ صرف،',
            (string) $d->company_id !== $company => 'المستندُ لشركةٍ أخرى،',
            default => null,
        };
    }

    /** ما دُفع منه وما بقي. و«دفعة صادرة» وما كُتب «مدفوعة» دُفعا وإن لم يُملأ «المدفوع» @return array{0: BigDecimal, 1: BigDecimal} */
    public static function parts(FinDocument $d): array
    {
        $total = BigDecimal::of((string) ($d->total ?? '0'));
        $paid = BigDecimal::of((string) ($d->paid ?? ($d->kind === 'دفعة صادرة' || $d->state === 'مدفوعة' ? $total : '0')));

        return [$paid, BigDecimal::max($total->minus($paid), BigDecimal::zero())];
    }

    /**
     * ما يصلح للربط من مستندات الشركة، بلا ما رُبط من قبل.
     *
     * @param  mixed  $taken  استعلامُ المعرّفات المربوطة
     * @return array<string, string>
     */
    public static function offered(User $u, string $company, $taken): array
    {
        $q = self::reads($u) ? hub_read('fin', $u) : null;
        if (! $q) return [];
        $partner = hub_field_mode($u, 'fin', 'partner') !== 'hide';

        return $q->where('company_id', $company)->whereIn('kind', (array) config('hub.fin.expense'))
            ->where(fn ($w) => $w->whereNull('state')->orWhereNotIn('state', (array) config('hub.fin.dead')))->whereNotIn('id', $taken)
            ->orderByDesc('date')->orderByDesc('created_at')->orderBy('id')->limit(self::OFFERED)->get(['id', 'doc_no', 'partner', 'total', 'currency'])
            ->mapWithKeys(fn ($d) => [(string) $d->id => implode('، ', array_filter([(string) $d->doc_no, $partner ? (string) $d->partner : '', self::say((string) ($d->total ?? '0'), Currency::canon($d->currency))]))])->all();
    }

    /** المبلغُ بعملته كما يُقرأ */
    public static function say(string $amount, string $currency): string
    {
        return Money::group((string) BigDecimal::of($amount)->toScale(Currency::decimals($currency), RoundingMode::HALF_UP)) . ' ' . $currency;
    }
}
