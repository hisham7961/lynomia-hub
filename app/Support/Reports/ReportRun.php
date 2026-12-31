<?php

namespace App\Support\Reports;

use App\Models\User;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\Unavailable;
use App\Support\Money\CurrencyCode;
use App\Support\Reports\Readers\BooksReader;
use App\Support\Reports\Readers\CommerceReader;
use App\Support\Reports\Readers\MarginReader;
use App\Support\Reports\Readers\SalesReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **تقريرٌ شُغّل لقارئٍ بعينه** — جوابٌ بشكلٍ واحدٍ للشاشة والملفّ والمجدول والجوال و«اسأل Hub».
 *
 * لا يحسب: يسأل محرّكَ الشاشة نفسَه (`Statements` · `Aging` · `SalesMetrics` · `StockBook`…) فيطابقها إلى الفلس.
 * والمبالغُ نصوصٌ عشريّة، والمجهولُ `null` بسببه.
 */
final class ReportRun
{
    /** شكلُ الجواب كاملاً. `complete` = أيّامُ السؤال كلُّها وصلت من المصدر */
    public const BLANK = ['state' => 'ok', 'reason' => null, 'definition' => null, 'currency' => null, 'period' => null, 'as_of' => null, 'comparison' => null, 'comparison_reason' => null,
        'headline' => null, 'measures' => [], 'columns' => [], 'complete' => false, 'complete_through' => null, 'gaps' => [], 'notes' => [], 'charts' => [], 'source_url' => null];

    /** أسبابٌ مردُّها حقُّ القارئ لا نقصُ المصدر */
    public const DENIED = [Unavailable::NOT_PERMITTED, Unavailable::CASH_HIDDEN, Unavailable::TAX_HIDDEN, Unavailable::CUSTOMERS_HIDDEN];

    /** @var array<string, mixed>|null */
    private ?array $answer = null;

    private ?ReportReader $reader = null;

    private function __construct(private readonly User $u, public readonly ReportDefinition $def, public readonly ReportFilters $filters)
    {
    }

    /** @param array<string, mixed> $in @return self|null null = لا يفتحه، أو شركةٌ ليست له */
    public static function open(User $u, string $key, array $in, ?string $default = null, ?CarbonImmutable $today = null): ?self
    {
        $d = ReportCatalogue::find($u, $key);
        $f = $d === null ? null : ReportFilters::of($u, $d, $in, $default, $today);
        if ($d === null || $f === null) return null;

        return new self($u, $d, $f);
    }

    /** يُبنى حين يُسأل عن رقم: فحصُ الحقِّ وحدَه (عند كلِّ صفحةٍ من ملفّ) لا يقرأ الدفتر */
    private function reader(): ReportReader
    {
        [$u, $d, $f] = [$this->u, $this->def, $this->filters];

        return $this->reader ??= match ($d->area) {
            'books' => new BooksReader($u, $d, $f),
            'stock' => new CommerceReader($u, $d, $f),
            default => $d->key === 'order_margin' ? new MarginReader($u, $f) : (isset(ReportFilters::METRICS[$d->key]) ? new SalesReader($u, $d, $f) : new CommerceReader($u, $d, $f)),
        };
    }

    /** @return array<string, mixed> */
    public function answer(): array
    {
        if ($this->answer !== null) return $this->answer;
        $a = $this->reader()->answer() + self::BLANK;

        return $this->answer = ['report' => $this->def->key, 'title' => $this->def->title, 'question' => $this->def->question, 'source' => $this->def->source,
            'company' => ['id' => $this->filters->company, 'name' => $this->filters->name()], 'currency_label' => $a['currency'] === null ? null : CurrencyCode::label($a['currency'])] + $a;
    }

    public function ok(): bool
    {
        return $this->answer()['state'] === 'ok';
    }

    public function denied(): bool
    {
        return in_array($this->answer()['state'], self::DENIED, true);
    }

    /** @return array{0: list<array{level: string, cells: array<string, ?string>, url: ?string}>, 1: int} */
    public function rows(int $page = 1, int $per = 50): array
    {
        return $this->ok() ? [$this->reader()->rows($page, $per), $this->reader()->count()] : [[], 0];
    }

    public function count(): int
    {
        return $this->ok() ? $this->reader()->count() : 0;
    }

    /**
     * الجوابُ وصفوفُه كلُّها في لحظةٍ واحدةٍ من القاعدة، ثم تُقلَّب الصفحاتُ من الذاكرة. والبصمةُ (الرقمُ الأوّلُ وعددُ الصفوف
     * وكلُّ صفّ) تقول لمن يقرأ ثانيةً أهي هي.
     *
     * @return string|null null = لا رقم
     */
    public function hold(int $limit): ?string
    {
        return DB::transaction(function () use ($limit) {
            $read = $this->reader()->hold($limit);

            return $this->ok() ? sha1(implode('|', [$this->answer()['headline']['value'] ?? '', $this->reader()->count(), $read])) : null;
        });
    }

    public function awaits(): ?string
    {
        return $this->reader()->awaits();
    }

    /** الفترةُ المقابلة بكلمات: «الفترة السابقة، من … إلى …» */
    public function against(): ?string
    {
        $c = $this->answer()['comparison'];

        return $c === null ? null : (DateRange::MODES[$c['mode'] ?? ''] ?? 'المقابلة') . "، من {$c['from']} إلى {$c['to']}";
    }

    /** الفترةُ أو اليومُ المقروء بكلمات */
    public function when(): string
    {
        $a = $this->answer();

        return $a['as_of'] !== null ? 'في نهاية ' . $a['as_of'] : ($a['period'] === null ? '' : "من {$a['period']['from']} إلى {$a['period']['to']}");
    }

    /** صفٌّ بالشكل الواحد @param array<string, mixed> $cells @return array{level: string, cells: array<string, ?string>, url: ?string} */
    public static function row(array $cells, ?string $url = null, string $level = 'row'): array
    {
        return ['level' => $level, 'cells' => array_map(fn ($v) => $v === null ? null : (string) $v, $cells), 'url' => $url];
    }

    /** @return array{key: string, label: string, type: string} النوعُ: text · money · count · number · percent · day */
    public static function column(string $key, string $label, string $type = 'text'): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type];
    }

    /** @param array<string, mixed> $change ما في `Delta` من فرقٍ ونسبةٍ واتّجاه @return array<string, mixed> */
    public static function measure(string $label, ?string $value, string $type = 'money', ?string $previous = null, array $change = []): array
    {
        return ['label' => $label, 'value' => $value, 'type' => $type, 'previous' => $previous, 'delta' => $change['delta'] ?? null, 'pct' => $change['pct'] ?? null,
            'pct_reason' => is_array($r = $change['pct_reason'] ?? null) ? $r['text'] : $r, 'direction' => $change['direction'] ?? 'unknown'];
    }
}
