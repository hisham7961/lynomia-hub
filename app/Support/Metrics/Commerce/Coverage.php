<?php

namespace App\Support\Metrics\Commerce;

use App\Models\Mirror\OdooCompany;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\SourceFreshness;
use App\Support\Metrics\Unavailable;
use App\Support\Sources\MirrorFreshness;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * **إلى أيِّ يومٍ نعرف؟** يُسأل مرّةً قبل كلِّ رقمٍ في هذا المجلّد. القياسُ ينتهي عند آخر يومٍ اكتمل استيرادُه لا عند
 * اليوم: عميلٌ صامتٌ منذ توقّف الاستيراد لم يتوقّف عن الشراء. وما لم يكتمل أوّلُ استيراده مجهولٌ لا صفر. وما رُفضت
 * مطابقتُه بأودو يُعرض بسببه ولا يُحكم به.
 */
final readonly class Coverage
{
    /** ما لا تراه هذه الأرقام، بنصٍّ واحدٍ في كلِّ شاشةٍ وواجهة */
    public const RETURNS = 'المرتجعُ لا يُطرح: ما رُدّ بعد البيع يبقى محسوباً بكميّته ومبلغه، لأن الأرقامَ من أوامر البيع لا من فواتيرها.';

    /** @param list<string> $notes */
    private function __construct(
        public string $state,
        public ?string $reason,
        public ?string $asOf,        // آخرُ يومٍ مكتمل، ولا يتجاوز أمس
        public ?string $since,       // أوّلُ يومٍ له مستند
        public ?CarbonImmutable $through,
        public int $held,
        public array $notes,
        private bool $matched = true,
    ) {
    }

    /** @param Collection<int, OdooCompany> $sources @param list<string> $groups @param list<string> $once ما يكفي أن يكتمل أوّلُ استيراده */
    public static function of(Collection $sources, array $groups = ['orders'], string $none = Unavailable::NO_SOURCE, array $once = []): self
    {
        if ($sources->isEmpty()) return self::unknown($none);
        $tz = (string) config('app.timezone');
        $through = $since = null;
        $held = 0;
        $unmatched = null;
        foreach ([...$groups, ...$once] as $g) {
            $f = app(SourceFreshness::class)->for($sources, $g);
            // نموذجٌ لا وجودَ له في المصدر ليس استيراداً متأخّراً ولا صفراً
            if (($f['absent'] ?? []) !== []) return self::unknown(Unavailable::NOT_INSTALLED, 'الناقص: ' . implode('، ', $f['absent']));
            if (($f['complete_through'] ?? null) === null || ($f['first_completed_at'] ?? null) === null) return self::unknown(Unavailable::NEVER_SYNCED, in_array($g, $once, true) ? 'الناقص: أسماءُ العملاء وفروعُهم، فلا يُعرف أيُّهم فرعٌ لأيِّهم' : null);
            if (in_array($g, $once, true)) continue;
            $unmatched ??= $f['unmatched'] ?? null;
            $at = CarbonImmutable::parse($f['complete_through'], 'UTC')->setTimezone($tz);
            $through = $through === null || $at->lessThan($through) ? $at : $through;
            if (($f['since_day'] ?? null) !== null) $since = max($since ?? '', substr((string) $f['since_day'], 0, 10));
            $held += (int) ($f['held'] ?? 0);
        }
        $yesterday = CarbonImmutable::now($tz)->subDay()->toDateString();
        $last = $through->lessThan($through->endOfDay()->subMinutes(5)) ? $through->subDay()->toDateString() : $through->toDateString();
        $asOf = min($last, $yesterday);
        $notes = $held > 0 ? ["صفوفٌ وصلت من المصدر ولم تُحفظ بعد ({$held})، فالرقمُ قد ينقصها."] : [];
        if ($asOf < $yesterday) $notes[] = "المستوردُ كاملاً حتى {$asOf}، فالقياسُ حتى ذلك اليوم لا حتى أمس.";

        return new self('ok', null, $asOf, $since, $through, $held, [...$notes, ...MirrorFreshness::unmatchedNote($unmatched)], $unmatched === null);
    }

    private static function unknown(string $code, ?string $what = null): self
    {
        return new self($code, Unavailable::text($code, $what), null, null, null, 0, []);
    }

    public function isOk(): bool
    {
        return $this->state === 'ok';
    }

    /** أيُحكم به اليوم؟ الراصدُ لا يرفع ولا يُغلق على مصدرٍ متوقّفٍ أو رُفضت مطابقتُه */
    public function isWhole(): bool
    {
        return $this->isOk() && $this->matched && $this->asOf === CarbonImmutable::now((string) config('app.timezone'))->subDay()->toDateString();
    }

    /** آخرُ `$days` يوماً مكتملاً، مقصوصةً عند أوّل يومٍ مستورد. null = لا مستندَ قطّ */
    public function window(int $days): ?DateRange
    {
        if ($this->asOf === null || $this->since === null || $this->since > $this->asOf) return null;
        $from = CarbonImmutable::parse($this->asOf, 'UTC')->subDays($days - 1)->toDateString();

        return DateRange::of(max($from, $this->since), $this->asOf, 'days');
    }

    /** @return array{as_of: ?string, complete_through: ?string, notes: list<string>} */
    public function toArray(): array
    {
        return ['as_of' => $this->asOf, 'complete_through' => $this->through?->toIso8601String(), 'notes' => $this->notes];
    }
}
