<?php

namespace App\Support\Insights\Sales;

use App\Models\Company;
use App\Models\User;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesFacts;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\SalesQuestion;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** اختياراتُ شاشة المبيعات وقراءتُها — واحدةٌ للويب والجوال، فالرابطُ نفسُه يعطي الرقمَ نفسَه هنا وهناك */
final class SalesScreen
{
    /** كلُّها تنتهي أمس: يومٌ ناقصٌ يُقارن بيومٍ كاملٍ هبوطٌ كاذب */
    public const PERIODS = ['month' => 'الشهر حتى أمس', 'last_month' => 'الشهر الماضي كاملاً', 'days30' => 'آخر ٣٠ يوماً',
        'quarter' => 'الربع حتى أمس', 'year' => 'السنة حتى أمس', 'custom' => 'فترة أحدّدها'];

    /** @return array<string, string> معرّفُ الشركة ⇒ اسمُها، ممّا تُقرأ أرقامُه لهذا القارئ */
    public static function companies(User $u): array
    {
        return Company::query()->whereIn('id', MirrorScope::hubCompanies($u))->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->map('strval')->all();
    }

    /**
     * @param  array<string, mixed>  $in  قيمُ الرابط كما وصلت
     * @param  array<string, string>  $companies
     * @param  bool  $customers  أيرى القارئُ أسماءَ العملاء (`MirrorScope::seesCustomers`)
     * @return array{f: array<string, string>, range: DateRange, bad: ?string}|null null = شركةٌ ليست له
     */
    public static function filters(array $in, array $companies, ?string $default = null, bool $customers = false): ?array
    {
        $company = self::word($in, 'company');
        if ($company !== '' && ! isset($companies[$company])) return null;
        if ($company === '') $company = $default !== null && isset($companies[$default]) ? $default : (string) array_key_first($companies);

        $pick = fn (string $k, array $of, string $or) => in_array($v = $in[$k] ?? null, $of, true) ? $v : $or;
        $f = [
            'company' => $company,
            'metric' => $pick('metric', array_keys(MetricRegistry::all()), MetricRegistry::CONFIRMED),
            'period' => $pick('period', array_keys(self::PERIODS), 'month'),
            'compare' => $pick('compare', array_keys(DateRange::MODES), DateRange::PREVIOUS),
            'by' => $pick('by', array_keys(SalesQuestion::BY), 'product'),
        ];
        if (! in_array($f['by'], MetricRegistry::get($f['metric'])->dimensionsFor($customers), true)) $f['by'] = 'product';

        $bad = null;
        try {
            // `span` نوعُ الفترة كما سألها من كتب الرابط، فتبقى المقارنةُ هي نفسَها
            $range = $f['period'] === 'custom' ? DateRange::of(self::word($in, 'from'), self::word($in, 'to'), self::word($in, 'span') ?: null) : self::preset($f['period']);
            if ($range->days() > 1100) throw new \InvalidArgumentException('الفترةُ أطولُ من ثلاث سنوات');
        } catch (\InvalidArgumentException $e) {
            $bad = $e->getMessage();
            $range = self::preset('month');
        }

        return ['f' => $f + ['from' => $range->from(), 'to' => $range->to(), 'span' => $range->kind], 'range' => $range, 'bad' => $bad];
    }

    /** @param array<string, string> $f */
    public static function answer(User $u, array $f): ?\App\Support\Metrics\SalesAnswer
    {
        return $f['company'] === '' ? null : SalesMetrics::compare($u, new SalesQuestion($f['metric'], $f['company'], $f['from'], $f['to'], $f['compare'], $f['by'], 8, $f['span'], $f['within'] ?? null));
    }

    /**
     * القناةُ التي فُتحت (`?within=`): كلُّ الأرقام تصير لها. واسمُها ممّا كُتب في أوامر هذه الشركة.
     *
     * @param  array<string, mixed>  $in
     * @param  array<string, string>  $f
     * @return array{key: string, name: string}|null
     */
    public static function within(User $u, array $in, array $f): ?array
    {
        $key = self::word($in, 'within');
        if (preg_match(SalesQuestion::CHANNEL, $key) !== 1 || ! in_array('channel', ($def = MetricRegistry::get($f['metric']))->dimensions, true)) return null;
        $sources = MirrorScope::sources($u, [$f['company']]);
        // مفتاحٌ بقي في الرابط من شركةٍ أخرى ليس قناةً لهذه: لا يُصفَّر به رقمُها
        [$kind, $connection, $id] = explode(':', $key) + ['', '', ''];
        if ($sources->isEmpty() || ($kind !== '' && ! DB::table('odoo_sales_orders')->whereIn('odoo_company_id', $sources->pluck('id')->all())->where('connection_id', $connection)
            ->where($kind === 'w' ? 'website_odoo_id' : 'team_odoo_id', (int) $id)->exists())) return null;

        return ['key' => $key, 'name' => (new SalesFacts($def, $sources, 'KWD', new CurrencyConverter(new HubExchangeRates())))->labels('channel', [$key])[$key]];
    }

    /** قيمةُ الرابط نصّاً: مصفوفةٌ محشورةٌ (`company[]=`) فراغٌ لا عطل @param array<string, mixed> $in */
    public static function word(array $in, string $key): string
    {
        return is_string($v = $in[$key] ?? null) ? trim($v) : '';
    }

    /** @param ?CarbonImmutable $today اليومُ الذي تُحسب منه الفترة: اليومُ، أو يومُ استحقاق تقريرٍ مجدول */
    public static function preset(string $key, ?CarbonImmutable $today = null): DateRange
    {
        $end = ($today ?? CarbonImmutable::now(config('app.timezone')))->startOfDay()->subDay();
        $start = match ($key) {
            'last_month' => $end->addDay()->startOfMonth()->subMonthNoOverflow(),
            'days30' => $end->subDays(29),
            'quarter' => $end->firstOfQuarter(),
            'year' => $end->startOfYear(),
            default => $end->startOfMonth(),
        };

        return DateRange::of($start, $key === 'last_month' ? $start->endOfMonth() : $end, ['days30' => 'days', 'quarter' => 'quarter', 'year' => 'year'][$key] ?? 'month');
    }

    /** قواعدُ نموذج المتابعة @return array<string, mixed> */
    public static function followUpRules(): array
    {
        return ['company' => ['required', 'string'], 'metric' => ['required', 'string'], 'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d'],
            'compare' => ['required', 'string'], 'span' => ['nullable', 'string'], 'title' => ['nullable', 'string', 'max:200'], 'assignee_id' => ['nullable', 'uuid'], 'due' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today']];
    }

    /** سؤالُ النموذج، أو null إن كان الرابطُ محرَّفاً @param array<string, mixed> $d */
    public static function question(array $d): ?SalesQuestion
    {
        try {
            return new SalesQuestion($d['metric'], $d['company'], $d['from'], $d['to'], $d['compare'], 'product', 8, ($d['span'] ?? '') ?: null);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
