<?php

namespace App\Support\Metrics\Books;

use App\Support\Metrics\Commerce\OrderMargins;
use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\Delta;
use App\Support\Metrics\Metric;
use App\Support\Metrics\Unavailable;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Sources\MirrorFreshness;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\RemovedSource;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * **دفاترُ شركةٍ واحدة كما استُوردت من أودو** — البابُ الواحد للشاشة والجوال والتصدير وأداة الذكاء والراصد.
 *
 * يُسأل بالترتيب: أللقارئ أن يقرأ (`MirrorScope`)، ثم أبعملةٍ واحدةٍ هي، ثم أمعلومةٌ أيّامُ السؤال. وما لم يجتز واحداً
 * منها «غيرُ متاح» بسببه. والأرقامُ لا تُجمع مع قيود Hub ولا مستنداته ولا مع أرقام المبيعات.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Reporting/Statements/{StatementBooks,LedgerCoverage}.php
 */
final class Books
{
    public const AREA = 'books';

    public const NAMES = [
        Tax\RecordedTax::SHEET => ['الضريبة المسجَّلة', 'مجموعُ سطور الضريبة المرحّلة في دفتر أودو بمجموعاتها، بتاريخ القيد وبعملة دفاتر الشركة، والمرتجعاتُ مطروحة. لا تُحسب نسبةٌ هنا، وليس هذا إقراراً ضريبيّاً. ولا يُصحَّح شيء: ما يختلف يُسمّى بفرقه.'],
        'profit' => ['الربح في الدفاتر', 'إيرادُ الدفاتر ناقصَ التكلفة والمصروفات، من القيود المرحّلة وحدها وبتاريخ القيد، بعملة دفاتر الشركة. وليس ما قُبض.'],
        'balance' => ['الميزانية العموميّة', 'أرصدةُ الحسابات من أوّل قيدٍ حتى نهاية اليوم. وأودو لا يُقفل السنةَ بقيد، فنتيجةُ الإيرادات والمصروفات تدخل حقوقَ الملكيّة بسطرين: ما قبل السنة الماليّة وما فيها.'],
        'trial' => ['ميزان المراجعة', 'لكلِّ حسابٍ رصيدُه أوّلَ الفترة وما تحرّك فيها ورصيدُه آخرَها. الرصيدُ مدينٌ ناقص دائن، فالدائنُ سالب.'],
        'cashflow' => ['حركة النقد', 'الأطرافُ الأخرى لكلِّ قيدٍ مسَّ حسابَ نقدٍ في الفترة. والتحويلُ بين حسابَي نقدٍ للشركة لا طرفَ له فلا يظهر.'],
        'receivable' => ['المستحقُّ لنا', 'المتبقّي من سطور حسابات ذمم العملاء بعد التسويات المؤرّخة حتى ذلك اليوم. والعمرُ من تاريخ الاستحقاق، وإلا فمن تاريخ القيد.'],
        'payable' => ['المستحقُّ علينا', 'المتبقّي من سطور حسابات ذمم المورّدين بعد التسويات المؤرّخة حتى ذلك اليوم. والعمرُ من تاريخ الاستحقاق، وإلا فمن تاريخ القيد.'],
        'receipts' => ['التحصيل', 'دفعاتٌ واردةٌ من العملاء، مرحّلةٌ أو مدفوعة، بيوم الدفع. لا تدخلها التحويلاتُ بين حسابات الشركة، ولا يُطرح منها ما رُدّ إلى العملاء.'],
        'cash' => ['النقد في الدفتر', 'أرصدةُ حسابات الصندوق والبنوك كما هي في الدفتر، لا كما يقول كشفُ البنك.'],
    ];

    /** @var array<string, array<string, mixed>> */
    private array $fresh = [];

    /** @var array<string, mixed> */
    private array $once = [];

    /** @param Collection<int, OdooCompany> $sources */
    private function __construct(
        public readonly string $companyId,
        public readonly Collection $sources,
        public readonly Ledger $ledger,
        public readonly string $currency,
        public readonly ?string $stop,
        public readonly ?string $detail,
        public readonly bool $names,
        public readonly bool $cash,
        public readonly bool $people,
        public readonly bool $taxes = true,
        public readonly bool $costs = true,
    ) {
    }

    /**
     * حقوقٌ فوق حقِّ القراءة، ومن نقصه واحدٌ يقرأ ما عداه:
     *
     *  - `names` أسماءُ الأطراف.
     *  - `cash` رصيدُ البنوك (`banks.balance`). الأرصدةُ كلُّها مجموعُها صفر، فمن رأى سائرَها جمعها فعرف النقد: فلا يرى
     *    الميزانيةَ ولا الميزانَ ولا حركةَ النقد، ويبقى له الربحُ والذممُ والتحصيل.
     *  - `costs` تكلفةُ ما يُباع، بشروط هامش أوامر البيع نفسِها.
     *  - `people` الرواتب (`hr.salary`). بلا هذا الحقّ لا اسمَ على سطرٍ إلا في حسابات الذمم: سطرُ الراتب باسم صاحبه.
     */
    public static function for(?User $u, string $companyId): self
    {
        $why = MirrorScope::deniedArea(self::AREA, $u);
        if ($why !== null) return new self($companyId, new Collection(), new Ledger(new Collection()), 'KWD', Unavailable::NOT_PERMITTED, $why, false, false, false, false, false);

        $sources = MirrorScope::areaSources(self::AREA, $u, [$companyId]);

        return self::over($companyId, $sources, MirrorScope::seesCustomers($u), self::seesCash($u), $u !== null && hub_field_mode($u, 'hr', 'salary') !== 'hide',
            RemovedSource::codeFor($u, $companyId, $sources, Unavailable::NO_BOOKS, self::AREA), self::seesTax($u), OrderMargins::denied($u) === null);
    }

    /** أيرى رصيدَ البنوك؟ الحقلُ نفسُه في وحدة «البنوك» */
    public static function seesCash(?User $u): bool
    {
        return $u !== null && hub_field_mode($u, 'banks', 'balance') !== 'hide';
    }

    /** أيرى مبلغَ الضريبة؟ الحقلُ نفسُه في المستندات الماليّة */
    public static function seesTax(?User $u): bool
    {
        return $u !== null && hub_field_mode($u, 'fin', 'tax') !== 'hide';
    }

    /** للعمل المجدول بلا مستخدم، وبلا أسماء. الناتجُ لا يُعرض إلا على من يجتاز `MirrorScope` لهذه الشركة. */
    public static function forCompany(string $companyId): self
    {
        $sources = MirrorScope::areaForCompany(self::AREA, $companyId);

        return self::over($companyId, $sources, false, true, false, RemovedSource::code($companyId, $sources, Unavailable::NO_BOOKS));
    }

    /** @param Collection<int, OdooCompany> $sources @param string $none ما يُقال حين لا دفاتر */
    private static function over(string $companyId, Collection $sources, bool $names, bool $cash, bool $people, string $none, bool $taxes = true, bool $costs = true): self
    {
        $ledger = new Ledger($sources);
        $make = fn (?string $currency, ?string $stop, ?string $detail = null) => new self($companyId, $sources, $ledger, $currency ?? 'KWD', $stop, $detail, $names, $cash, $people, $taxes, $costs);
        if ($sources->isEmpty()) return $make(null, $none);

        $codes = array_map(fn (string $c) => CurrencyCode::iso($c), $ledger->currencies() ?: $sources->pluck('currency_code')->map('strval')->unique()->values()->all());
        if (count($codes) > 1) return $make(null, Unavailable::MIXED_BOOKS, implode('، ', array_filter($codes)));

        return $make($codes[0] ?? null, ($codes[0] ?? null) === null ? Unavailable::CURRENCY_UNKNOWN : null);
    }

    /**
     * الفترةُ التي تُقرأ. ما لم يكتمل استيرادُه يُقصّ منها إلى آخر يومٍ كامل ويُعلَن، ويُقصّ مثلُه من المقابلة.
     * وفترةٌ تبدأ قبل أوّل قيدٍ تُقرأ منه وتُقال؛ أمّا المقابلةُ الناقصةُ فلا يُقارَن بها.
     */
    public function during(string $group, DateRange $range, ?string $mode = null): Window
    {
        $f = $this->freshness($group);
        $through = $f['complete_through'];
        $make = fn (?string $stop, ?string $detail = null, ?DateRange $r = null, ?DateRange $before = null, ?string $beforeStop = null, array $notes = [], bool $whole = true) => new Window($stop, $detail, $r ?? $range,
            $before ?? ($mode === null ? null : self::comparable($r ?? $range, $mode)), $beforeStop, $notes, $through?->toIso8601String(), $whole, $f['held']);
        if ($this->stop !== null) return $make($this->stop, $this->detail);
        if ($f['absent'] !== []) return $make(Unavailable::NOT_INSTALLED, implode('، ', $f['absent']));
        if ($through === null) return $make(Unavailable::NEVER_SYNCED);

        [$notes, $day, $since, $whole] = [self::held($f), $through->toDateString(), $f['since_day'], true];
        $r = $range;
        if ($r->to() > $day) {
            $last = $through->subDay()->toDateString();
            if ($last < $r->from()) return $make(Unavailable::SOURCE_BEHIND, 'آخرُ يومٍ مكتمل: ' . $last);
            $r = $r->until($last);
            $whole = false;
            $notes[] = "المستوردُ كاملاً حتى {$last}، فقُصّت الفترةُ عنده" . ($mode === null ? '.' : '، وقُصّت المقابلةُ مثلَها.');
        } elseif ($r->to() === $day && $through->lessThan($through->endOfDay()->subMinutes(5))) {
            $whole = false;
            $notes[] = "يومُ {$day} غيرُ مكتمل: المستوردُ منه حتى {$through->format('H:i')}.";
        }
        if ($since !== null && $since > $r->to()) return $make(Unavailable::BEFORE_COVERAGE, "أوّلُ يومٍ مستورد {$since}", $r);
        if ($since !== null && $since > $r->from()) $notes[] = "أوّلُ يومٍ مستورد {$since}، فالفترةُ تُقرأ منه.";

        $before = $mode === null ? null : self::comparable($r, $mode);
        $no = $before === null || $since === null || $since <= $before->from() ? null
            : "المقارنةُ تبدأ {$before->from()} وأوّلُ يومٍ مستورد {$since}";
        if ($before !== null && $no === null && ($length = $r->lengthNote($before)) !== null) $notes[] = $length;

        return $make(null, null, $r, $before, $no, $notes, $whole);
    }

    /** الرصيدُ في نهاية يوم. ويومٌ لم يصله الاستيرادُ يُقرأ عند آخر ما وصل ويُقال. */
    public function at(string $group, string $day): Window
    {
        $f = $this->freshness($group);
        $through = $f['complete_through'];
        $on = fn (string $d) => DateRange::of($d, $d, 'days');
        $make = fn (?string $stop, ?string $detail = null, ?string $d = null, array $notes = [], bool $whole = true) => new Window($stop, $detail, $on($d ?? $day), null, null, $notes, $through?->toIso8601String(), $whole, $f['held']);
        if ($this->stop !== null) return $make($this->stop, $this->detail);
        if ($f['absent'] !== []) return $make(Unavailable::NOT_INSTALLED, implode('، ', $f['absent']));
        if ($through === null) return $make(Unavailable::NEVER_SYNCED);

        $notes = self::held($f);
        $last = $through->toDateString();
        $at = min($day, $last);
        $whole = $day < $last || ($day === $last && ! $through->lessThan($through->endOfDay()->subMinutes(5)));
        if (! $whole) $notes[] = "المستوردُ حتى {$last} الساعة {$through->format('H:i')}، فهذه أرصدةُ ذلك الوقت.";
        if ($f['since_day'] !== null && $f['since_day'] > $at) return $make(Unavailable::BEFORE_COVERAGE, "أوّلُ يومٍ مستورد {$f['since_day']}", $at);

        return $make(null, null, $at, $notes, $whole);
    }

    /** نافذةُ رقمٍ يُستخرج منه رصيدُ البنوك: تُحجب عمّن حُجب عنه */
    public function withCash(Window $w): Window
    {
        return $this->cash || $w->stop !== null ? $w : new Window(Unavailable::CASH_HIDDEN, null, $w->range, $w->before, null, [], $w->through, $w->whole, $w->held);
    }

    /** استعلامٌ ثقيلٌ تحتاجه أجزاءٌ عدّةٌ من الشاشة يُجرى مرّةً في عمر هذا الكائن @template T @param callable(): T $read @return T */
    public function once(string $key, callable $read): mixed
    {
        return $this->once[$key] ??= $read();
    }

    /** أوّلُ يومٍ مستوردٍ في المجموعة */
    public function since(string $group): ?string
    {
        return $this->freshness($group)['since_day'];
    }

    /** أوّلُ يومٍ في السنة الماليّة التي يقع فيها هذا اليوم (الإعداد `books.year_start`) */
    public static function yearStart(string $day): string
    {
        $set = (string) setting('books.year_start', '01-01');
        if (preg_match('/^(\d{2})-(\d{2})$/', $set, $m) !== 1 || ! checkdate((int) $m[1], (int) $m[2], 2025)) $set = '01-01';
        $year = (int) substr($day, 0, 4);

        return (substr($day, 5) >= $set ? $year : $year - 1) . '-' . $set;
    }

    /** فترةٌ من أوّل السنة الماليّة تُقابَل بمثلها من السنة الماليّة السابقة ولو لم تبدأ السنةُ في يناير */
    public static function comparable(DateRange $r, string $mode): DateRange
    {
        return $r->comparable($mode === DateRange::PREVIOUS && $r->kind === 'days' && $r->from() === self::yearStart($r->to()) ? DateRange::LAST_YEAR : $mode);
    }

    public function text(BigDecimal $v): string
    {
        return Money::of($v, $this->currency)->toString();
    }

    /** للجمل: بفواصل الآلاف ومعه رمزُ العملة */
    public function said(BigDecimal $v): string
    {
        return Money::of($v, $this->currency)->forHumans() . ' ' . CurrencyCode::label($this->currency);
    }

    /** @return array{delta: ?string, pct: ?string, pct_reason: ?string, direction: string} */
    public function change(BigDecimal $now, ?BigDecimal $before): array
    {
        $d = Delta::between(Metric::ok(Money::of($now, $this->currency)), $before === null ? Metric::unavailable(Unavailable::BEFORE_COVERAGE) : Metric::ok(Money::of($before, $this->currency)));

        return ['delta' => $d->absolute?->toString(), 'pct' => $d->percent, 'direction' => $d->direction, 'pct_reason' => match ($d->percentReason) {
            null => null,
            Unavailable::NO_ACTIVITY => 'لا شيءَ في الفترتين',
            Unavailable::NEW_ACTIVITY => 'رقمُ فترة المقارنة صفر، فلا نسبة',
            default => Unavailable::text($d->percentReason),
        }];
    }

    /** ما يحمله كلُّ جوابٍ مهما كان: الحالُ وسببُه، والتعريفُ، والفترةُ المقروءة، والحداثة @return array<string, mixed> */
    public function frame(string $name, Window $w): array
    {
        [$label, $definition] = self::NAMES[$name];

        return ['state' => $w->stop ?? 'ok', 'reason' => $w->stop === null ? null : Unavailable::text($w->stop, $w->detail),
            'kind' => $name, 'label' => $label, 'definition' => $definition, 'company_id' => $this->companyId,
            'currency' => $this->stop === null ? $this->currency : null, 'decimals' => $this->stop === null ? CurrencyCode::decimals($this->currency) : null,
            'period' => $w->range->toArray(), 'complete_through' => $w->through, 'notes' => $w->notes];
    }

    /** @return array{state: string, complete_through: ?CarbonImmutable, since_day: ?string, held: int, absent: list<string>, unmatched: ?string} */
    private function freshness(string $group): array
    {
        if ($this->sources->isEmpty()) return ['state' => 'none', 'complete_through' => null, 'since_day' => null, 'held' => 0, 'absent' => [], 'unmatched' => null];

        return $this->fresh[$group] ??= MirrorFreshness::for($this->sources, $group);
    }

    /** @param array{held: int, unmatched: ?string} $f @return list<string> */
    private static function held(array $f): array
    {
        return [...($f['held'] > 0 ? ["صفوفٌ وصلت من المصدر ولم تُحفظ بعد ({$f['held']})، فالرقمُ قد ينقصها."] : []), ...MirrorFreshness::unmatchedNote($f['unmatched'])];
    }
}
