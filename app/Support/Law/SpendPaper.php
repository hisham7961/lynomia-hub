<?php

namespace App\Support\Law;

use App\Models\FinDocument;
use App\Models\LegalCaseCost;
use App\Models\LegalDividendPayment;
use App\Models\User;
use App\Support\Finance\Currency;
use App\Support\Money\Money;
use App\Support\Platform\Digits;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * مستندُ صرفٍ قائمٌ في «المحاسبة والفواتير» كما يقرؤه هذا الحساب. مبلغُه يُقرأ منه كلَّ مرّةٍ ولا يُنسخ، ولا يُكتب فيه شيء. وهو لشيءٍ
 * واحد: كلفةٍ لقضية، أو دفعةٍ من أرباح.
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

    /**
     * ما يقوله المستندُ الآن، لا يومَ رُبط. و`why`: لماذا لا يُحسب.
     *
     * @param  ?string  $currency  عملةٌ لا يُقبل غيرُها
     * @return array{state: string, why: ?string, doc: ?array{id: string, label: string, url: ?string}, day: ?string, currency: ?string, paid: ?string, owed: ?string}
     */
    public static function read(?FinDocument $d, string $company, ?string $currency = null): array
    {
        $none = ['day' => null, 'currency' => null, 'paid' => null, 'owed' => null];
        if ($d === null) return ['state' => 'unseen', 'why' => 'مستندٌ لا يظهر لحسابك، فلا يدخل مبلغُه في المجموع.', 'doc' => null] + $none;
        $doc = ['id' => (string) $d->id, 'label' => (string) $d->doc_no, 'url' => $d->trashed() ? null : route('m.show', ['fin', $d->id])];
        $day = $d->date?->toDateString();
        $why = self::unfit($d, $company, $currency);
        if ($why !== null) return ['state' => 'void', 'why' => $why . ' فلا يُحسب.', 'doc' => $doc, 'day' => $day] + $none;
        [$paid, $owed] = self::parts($d);

        return ['state' => $owed->isZero() ? 'paid' : ($paid->isZero() ? 'owed' : 'part'), 'why' => null, 'doc' => $doc, 'day' => $day, 'currency' => Currency::canon($d->currency), 'paid' => (string) $paid, 'owed' => (string) $owed];
    }

    /** لماذا لا يصلح مستندَ صرفٍ لهذه الشركة؟ */
    public static function unfit(FinDocument $d, string $company, ?string $currency = null): ?string
    {
        return match (true) {
            $d->trashed() => 'المستندُ محذوف،',
            in_array((string) $d->state, (array) config('hub.fin.dead'), true) => 'المستندُ «' . $d->state . '»،',
            ! in_array((string) $d->kind, (array) config('hub.fin.expense'), true) => 'المستندُ ليس مستندَ صرف،',
            (string) $d->company_id !== $company => 'المستندُ لشركةٍ أخرى،',
            $currency !== null && Currency::canon($d->currency) !== $currency => 'المستندُ بعملةٍ أخرى،',
            default => null,
        };
    }

    /** أرُبط من قبل؟ يُسأل بعد قفل صفِّه، فلا يأخذه اثنان معاً */
    public static function taken(string $id): ?string
    {
        return match (true) {
            LegalCaseCost::where('live_key', $id)->exists() => 'هذا المستندُ مكتوبٌ كلفةً لقضيةٍ من قبل.',
            LegalDividendPayment::where('live_key', $id)->exists() => 'هذا المستندُ مكتوبٌ دفعةً من أرباحٍ من قبل.',
            default => null,
        };
    }

    /** ما دُفع منه وما بقي. و«دفعة صادرة» وما كُتب «مدفوعة» دُفعا وإن لم يُملأ «المدفوع» أو كُتب صفراً @return array{0: BigDecimal, 1: BigDecimal} */
    private static function parts(FinDocument $d): array
    {
        $total = BigDecimal::of((string) ($d->total ?? '0'));
        $paid = BigDecimal::of((string) ($d->paid ?? '0'));
        if ($paid->isZero() && ($d->kind === 'دفعة صادرة' || $d->state === 'مدفوعة')) $paid = $total;

        return [$paid, BigDecimal::max($total->minus($paid), BigDecimal::zero())];
    }

    /**
     * ما يصلح للربط من مستندات الشركة، بلا ما رُبط من قبل.
     *
     * @param  ?string  $currency  عملةٌ لا يُقبل غيرُها
     * @param  ?string  $since  وما كان قبل هذا اليوم لا يُعرض
     * @return array<string, string>
     */
    public static function offered(User $u, string $company, ?string $currency = null, ?string $since = null): array
    {
        $q = self::reads($u) ? hub_read('fin', $u) : null;
        if (! $q) return [];
        $partner = hub_field_mode($u, 'fin', 'partner') !== 'hide';
        $q->where('company_id', $company)->whereIn('kind', (array) config('hub.fin.expense'))
            ->where(fn ($w) => $w->whereNull('state')->orWhereNotIn('state', (array) config('hub.fin.dead')))
            ->whereNotIn('id', LegalCaseCost::whereNotNull('live_key')->select('live_key'))->whereNotIn('id', LegalDividendPayment::whereNotNull('live_key')->select('live_key'));
        if ($since !== null) $q->where(fn ($w) => $w->whereNull('date')->orWhereDate('date', '>=', $since));
        // العملةُ الواحدةُ تُكتب بأكثر من رسم («KWD» و«د.ك»)، فتُسأل القاعدةُ عن رسومها قبل السقف
        if ($currency !== null) $q->whereIn(DB::raw("COALESCE(currency, '')"), (clone $q)->distinct()->pluck('currency')->map('strval')->filter(fn (string $c) => Currency::canon($c) === $currency)->values()->all());

        return $q->orderByDesc('date')->orderByDesc('created_at')->orderBy('id')->limit(self::OFFERED)->get(['id', 'doc_no', 'partner', 'total', 'currency'])
            ->mapWithKeys(fn ($d) => [(string) $d->id => implode('، ', array_filter([(string) $d->doc_no, $partner ? (string) $d->partner : '', self::say((string) ($d->total ?? '0'), Currency::canon($d->currency))]))])->all();
    }

    /** مبلغٌ كتبه شخص، أو ما يُقال له @return array{0: string, 1: ?string} */
    public static function typed(string $amount, string $currency): array
    {
        $amount = str_replace('٫', '.', Digits::latin($amount));

        return [$amount, match (true) {
            preg_match('/^\d{1,14}(\.\d{1,3})?$/D', $amount) !== 1 || BigDecimal::of($amount)->isZero() => 'اكتب المبلغَ رقماً أكبر من صفر بلا فواصل آلاف، مثل 2500.000.',
            BigDecimal::of($amount)->strippedOfTrailingZeros()->getScale() > Currency::decimals($currency) => 'المبلغُ أدقُّ ممّا تقبله هذه العملة.',
            default => null,
        }];
    }

    /** المبلغُ بعملته كما يُقرأ */
    public static function say(string $amount, string $currency): string
    {
        return Money::group((string) BigDecimal::of($amount)->toScale(Currency::decimals($currency), RoundingMode::HALF_UP)) . ' ' . $currency;
    }
}
