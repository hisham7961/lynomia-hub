<?php

namespace App\Support\Insights;

use App\Models\Company;
use App\Models\User;
use App\Support\Finance\Currency;
use App\Support\Insights\Strategy\PlanStanding;
use App\Support\Insights\Strategy\PlanView;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;

/**
 * مقياسٌ في معادلة المؤشّر قيمتُه رقمٌ من محرّكه (مبيعاتُ شركةٍ أو دفاترُها) لا جمعُ سجلات: فالمؤشّرُ والنتيجةُ الرئيسيةُ
 * المربوطةُ به يساويان التقريرَ نفسَه. شكلُه `['agg' => 'figure', 'module' => 'fin', 'col' => 'sales.invoiced', 'company' => …, 'span' => …]`.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Analytics/Kpi/TargetMetrics.php
 */
final class FigureKpi
{
    public const AGG = 'figure';

    public const SPANS = ['month' => 'هذا الشهر', 'last_month' => 'الشهر الماضي', 'quarter' => 'هذا الربع', 'year' => 'هذه السنة المالية'];

    public const HIDDEN = 'رقم شركة أو قسم ليس في صلاحيتك';

    public const ELSEWHERE = 'المؤشر يقيس شركة غير شركة هذه النتيجة';

    public static function is(mixed $m): bool
    {
        return is_array($m) && hub_str($m['agg'] ?? '') === self::AGG;
    }

    /** أفي المعادلة طرفٌ يقرأ رقماً ماليّاً؟ @param array<string, mixed> $formula */
    public static function within(array $formula): bool
    {
        return array_filter($formula, self::is(...)) !== [];
    }

    /** لماذا لا يقرؤه هذا الحساب؟ والقدرةُ المطفأة ليست منعاً: يقولها المحرّكُ سبباً لغياب الرقم */
    public static function bar(array $m, User $u): ?string
    {
        $area = PlanStanding::METRICS[hub_str($m['col'] ?? '')][1] ?? null;
        $no = $area === 'books' ? MirrorScope::deniedArea('books', $u) : MirrorScope::denied($u);
        $mine = hub_company_ids($u);

        return $no !== null || ($mine !== null && ! in_array(hub_str($m['company'] ?? ''), $mine, true)) ? self::HIDDEN : null;
    }

    /** @param string|null $company شركةُ النتيجة التي تُقاس به @return array{value: ?float, why: ?string, cur: ?string} */
    public static function metric(array $m, ?string $company = null): array
    {
        $no = fn (?string $why) => ['value' => null, 'why' => $why, 'cur' => null];
        $of = hub_str($m['company'] ?? '');
        if ($company !== null && $company !== $of) return $no(self::ELSEWHERE);

        $r = PlanStanding::reading(hub_str($m['col'] ?? ''), $of, self::range(hub_str($m['span'] ?? '')));

        return $r['value'] === null ? $no($r['why'] ?? 'المصدر لا يعطي رقماً لهذه الفترة') : ['value' => (float) $r['value'], 'why' => null, 'cur' => Currency::canon($r['currency'])];
    }

    /** يُختم عند أمس: يومٌ لم يكتمل استيرادُه يُنقص الرقمَ كلَّ صباح، إلا أوّلَ يومٍ في الفترة */
    public static function range(string $span): DateRange
    {
        $day = CarbonImmutable::today();
        if ($span === 'last_month') return DateRange::of($day->startOfMonth()->subDay()->startOfMonth(), $day->startOfMonth()->subDay(), 'month');
        $from = match ($span) {
            'quarter' => $day->startOfQuarter()->toDateString(),
            'year' => Books::yearStart($day->toDateString()),
            default => $day->startOfMonth()->toDateString(),
        };

        return DateRange::of($from, max($from, $day->subDay()->toDateString()));
    }

    /** اسمُ الشركة لمن تدخل في شركاته وحدَه */
    public static function words(mixed $m): ?string
    {
        if (! self::is($m)) return null;
        $of = hub_str($m['company'] ?? '');
        $mine = ($u = auth()->user()) === null ? null : hub_company_ids($u);
        $name = $mine !== null && ! in_array($of, $mine, true) ? 'شركة أخرى' : (Company::withTrashed()->whereKey($of)->value('name_ar') ?? 'شركة محذوفة');

        return (PlanStanding::METRICS[hub_str($m['col'] ?? '')][0] ?? 'رقم لم يعد مسجّلاً') . ' لشركة «' . $name . '»، ' . (self::SPANS[hub_str($m['span'] ?? '')] ?? self::SPANS['month']);
    }

    /** الشاشةُ التي فيها الرقمُ نفسُه بفترته، لمن يقرؤه */
    public static function url(array $m, ?User $u): ?string
    {
        $key = hub_str($m['col'] ?? '');
        if ($u === null || self::bar($m, $u) !== null || ! isset(PlanStanding::METRICS[$key]) || ! PlanView::area($u, PlanStanding::METRICS[$key][1], hub_str($m['company'] ?? ''))) return null;
        $r = self::range(hub_str($m['span'] ?? ''));
        $at = ['company' => hub_str($m['company'] ?? ''), 'period' => 'custom', 'from' => $r->from(), 'to' => $r->to()];

        return MetricRegistry::has($key) ? route('companysales.index', ['metric' => $key] + $at) : route('companybooks.index', ['view' => 'profit'] + $at);
    }

    /** ما يختار منه هذا الحساب: لكلِّ رقمٍ شركاتُه @return array<string, array{label: string, companies: array<string, string>}> */
    public static function offers(User $u): array
    {
        $in = ['sales' => MirrorScope::hubCompanies($u), 'books' => MirrorScope::areaCompanies('books', $u)];
        $names = Company::query()->whereIn('id', array_merge(...array_values($in)))->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->all();

        return array_filter(array_map(fn (array $d) => ['label' => $d[0], 'companies' => array_intersect_key($names, array_flip($in[$d[1]]))], PlanStanding::METRICS), fn ($o) => $o['companies'] !== []);
    }

    /** @throws \Symfony\Component\HttpKernel\Exception\HttpException بـ422 حين لا يُختار ما كُتب */
    public static function side(User $u, string $metric, string $company, string $span): array
    {
        abort_unless(isset(PlanStanding::METRICS[$metric], self::SPANS[$span]) && PlanView::area($u, PlanStanding::METRICS[$metric][1], $company), 422, 'اختر الرقم وشركته من القائمة');

        return ['agg' => self::AGG, 'module' => 'fin', 'col' => $metric, 'st' => '', 'company' => $company, 'span' => $span];
    }
}
