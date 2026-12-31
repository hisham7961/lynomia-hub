<?php

namespace App\Support\Reports;

use App\Models\User;
use App\Support\Insights\Books\BooksScreen;
use App\Support\Insights\Commerce\StockScreen;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesQuestion;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;

/** اختياراتُ تقريرٍ كما تقرؤها شاشتُه نفسُها، فالرابطُ والمحفوظُ والمجدولُ والجوالُ يسألون سؤالاً واحداً */
final readonly class ReportFilters
{
    public const METRICS = ['sales_confirmed' => MetricRegistry::CONFIRMED, 'sales_invoiced' => MetricRegistry::INVOICED];

    /**
     * @param  array<string, string>  $companies
     * @param  array<string, string>  $f
     */
    private function __construct(public array $companies, public string $company, public array $f, public ?DateRange $range, public ?string $bad)
    {
    }

    /**
     * @param  array<string, mixed>  $in  قيمُ الرابط كما وصلت
     * @param  ?CarbonImmutable  $today  تُثبَّت الفترةُ النسبيّةُ على ما تعنيه في هذا اليوم
     * @param  array<string, string>|null  $companies  شركاتُه في هذا التقرير إن سُئل عنها قبلُ (`ReportCatalogue::readable`)
     * @return self|null null = شركةٌ ليست له
     */
    public static function of(User $u, ReportDefinition $d, array $in, ?string $default = null, ?CarbonImmutable $today = null, ?array $companies = null): ?self
    {
        $companies ??= ReportCatalogue::companies($u, $d);
        $asked = SalesScreen::word($in, 'company');
        if ($companies === [] || ($asked !== '' && ! isset($companies[$asked]))) return null;
        if (! $d->takes('period')) {
            $f = ['company' => $asked !== '' ? $asked : ($default !== null && isset($companies[$default]) ? $default : (string) array_key_first($companies))];
            if ($d->takes('state')) $f['state'] = isset(StockScreen::filters()[$s = SalesScreen::word($in, 'state')]) ? $s : 'all';

            return new self($companies, $f['company'], $f, null, null);
        }
        if ($today !== null && ($key = SalesScreen::word($in, 'period')) !== 'custom') {
            $r = self::preset($d, isset(SalesScreen::PERIODS[$key]) ? $key : 'month', $today);
            $in = ['period' => 'custom', 'from' => $r->from(), 'to' => $r->to(), 'span' => $r->kind] + $in;
        }
        $p = $d->area === 'books' ? BooksScreen::filters($in, $companies, $default)
            : SalesScreen::filters(['metric' => self::METRICS[$d->key] ?? MetricRegistry::CONFIRMED] + $in, $companies, $default, MirrorScope::seesCustomers($u));
        if ($p === null) return null;
        $f = $p['f'];
        if (! $d->takes('compare')) unset($f['compare']);
        if (! $d->takes('by')) unset($f['by']);
        unset($f['metric']);

        return new self($companies, $f['company'], $f, $p['range'], $p['bad']);
    }

    private static function preset(ReportDefinition $d, string $key, CarbonImmutable $today): DateRange
    {
        return $d->area === 'books' ? BooksScreen::preset($key, $today) : SalesScreen::preset($key, $today);
    }

    /** ما يحمله الرابطُ كي تبقى الاختياراتُ كما هي: النسبيُّ يبقى نسبيّاً @return array<string, string> */
    public function link(): array
    {
        return ($this->f['period'] ?? '') === 'custom' ? $this->f : array_diff_key($this->f, ['from' => 1, 'to' => 1, 'span' => 1]);
    }

    public function name(): string
    {
        return trim($this->companies[$this->company]);
    }

    public function compare(): string
    {
        return $this->f['compare'] ?? DateRange::PREVIOUS;
    }

    /** الاختياراتُ بكلماتٍ: «الشركة، الشهر الماضي كاملاً» */
    public function words(): string
    {
        $p = $this->f['period'] ?? null;

        return implode('، ', array_filter([$this->name(), $p === null ? null : ($p === 'custom' ? "من {$this->f['from']} إلى {$this->f['to']}" : SalesScreen::PERIODS[$p]),
            isset($this->f['by']) ? 'بحسب ' . SalesQuestion::BY[$this->f['by']] : null, isset($this->f['state']) ? StockScreen::filters()[$this->f['state']] : null]));
    }
}
