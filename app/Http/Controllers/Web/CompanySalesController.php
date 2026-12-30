<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesEvidence;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\SalesQuestion;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * مبيعاتُ الشركة: ما الذي تغيّر، وما الذي صنعه، ومن أين الرقم، وأيُّ مستنداتٍ خلفه.
 * الحسابُ كلُّه في `SalesMetrics`، وهنا الاختيارُ والعرض.
 */
class CompanySalesController extends Controller
{
    /** كلُّها تنتهي أمس: يومٌ ناقصٌ يُقارن بيومٍ كاملٍ هبوطٌ كاذب */
    public const PERIODS = ['month' => 'الشهر حتى أمس', 'last_month' => 'الشهر الماضي كاملاً', 'days30' => 'آخر ٣٠ يوماً',
        'quarter' => 'الربع حتى أمس', 'year' => 'السنة حتى أمس', 'custom' => 'فترة أحدّدها'];

    public function index(Request $r)
    {
        $companies = $this->companies();
        $company = self::word($r, 'company');
        abort_if($company !== '' && ! isset($companies[$company]), 404);
        if ($company === '') $company = isset($companies[session('hub.company')]) ? (string) session('hub.company') : (string) array_key_first($companies);

        $pick = fn (string $k, array $in, string $default) => in_array($v = $r->query($k), $in, true) ? $v : $default;
        $f = [
            'company' => $company,
            'metric' => $pick('metric', array_keys(MetricRegistry::all()), MetricRegistry::CONFIRMED),
            'period' => $pick('period', array_keys(self::PERIODS), 'month'),
            'compare' => $pick('compare', array_keys(DateRange::MODES), DateRange::PREVIOUS),
            'by' => $pick('by', array_keys(SalesQuestion::BY), 'product'),
        ];
        if (! in_array($f['by'], MetricRegistry::get($f['metric'])->dimensions, true)) $f['by'] = 'product';

        $bad = null;
        try {
            $range = $f['period'] === 'custom' ? DateRange::of(self::word($r, 'from'), self::word($r, 'to')) : self::preset($f['period']);
            if ($range->days() > 1100) throw new \InvalidArgumentException('الفترةُ أطولُ من ثلاث سنوات');
        } catch (\InvalidArgumentException $e) {
            $bad = $e->getMessage();
            $range = self::preset('month');
        }
        $a = $company === '' ? null : SalesMetrics::compare($r->user(), new SalesQuestion($f['metric'], $company, $range->from(), $range->to(), $f['compare'], $f['by'], 8));

        return view('companysales.index', ['companies' => $companies, 'f' => $f + ['from' => $range->from(), 'to' => $range->to()], 'bad' => $bad,
            'a' => $a?->toArray(), 'bars' => self::bars($a?->toArray()), 'money' => fn (?string $v, bool $sign = false) => $v === null ? '—' : Money::group($v, $sign),
            'cur' => $a?->currency === null ? '' : CurrencyCode::label($a->currency), 'def' => MetricRegistry::get($f['metric'])]);
    }

    public function evidence(Request $r)
    {
        $companies = $this->companies();
        $company = self::word($r, 'company');
        abort_unless(isset($companies[$company]) && MetricRegistry::has(self::word($r, 'metric')), 404);
        try {
            $range = DateRange::of(self::word($r, 'from'), self::word($r, 'to'));
            $e = SalesEvidence::page($r->user(), self::word($r, 'metric'), $company, $range,
                self::word($r, 'group') !== '' ? self::word($r, 'by') : null, self::word($r, 'group') !== '' ? self::word($r, 'group') : null, max(1, $r->integer('page', 1)));
        } catch (\InvalidArgumentException) {
            abort(404);
        }
        abort_if($e === null, 404);
        $e['rows']->withPath(route('companysales.evidence'))->appends($r->except('page'));

        return view('companysales.evidence', $e + ['company' => $companies[$company], 'range' => $range, 'def' => MetricRegistry::get(self::word($r, 'metric')),
            'back' => route('companysales.index', ['company' => $company, 'metric' => self::word($r, 'metric'), 'period' => 'custom', 'from' => $range->from(), 'to' => $range->to(), 'by' => self::word($r, 'by') ?: null])]);
    }

    /** قيمةُ الرابط نصّاً: مصفوفةٌ محشورةٌ (`company[]=`) فراغٌ لا عطل */
    private static function word(Request $r, string $key): string
    {
        return is_string($v = $r->query($key)) ? trim($v) : '';
    }

    /** @return array<string, string> معرّفُ الشركة ⇒ اسمُها، ممّا تُقرأ أرقامُه لهذا القارئ */
    private function companies(): array
    {
        $why = MirrorScope::denied(auth()->user());
        abort_if($why !== null, 403, (string) $why);

        return Company::query()->whereIn('id', MirrorScope::hubCompanies(auth()->user()))->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->map('strval')->all();
    }

    public static function preset(string $key): DateRange
    {
        $end = CarbonImmutable::now(config('app.timezone'))->startOfDay()->subDay();
        $start = match ($key) {
            'last_month' => $end->addDay()->startOfMonth()->subMonthNoOverflow(),
            'days30' => $end->subDays(29),
            'quarter' => $end->firstOfQuarter(),
            'year' => $end->startOfYear(),
            default => $end->startOfMonth(),
        };

        return DateRange::of($start, $key === 'last_month' ? $start->endOfMonth() : $end);
    }

    /**
     * أطوالُ الأعمدة نسباً مئويّةً نصّاً: مجموعةُ الفترتين بمقياسٍ، والمساهماتُ بمقياسٍ واحدٍ حول الصفر.
     *
     * @return array{current: string, previous: string, groups: list<string>}
     */
    private static function bars(?array $a): array
    {
        if ($a === null || $a['current'] === null) return ['current' => '0', 'previous' => '0', 'groups' => []];
        $size = fn (?string $v) => BigDecimal::of($v ?? '0')->abs();
        $pct = fn (BigDecimal $v, BigDecimal $max) => $max->isZero() ? '0' : (string) $v->multipliedBy(100)->dividedBy($max, 2, RoundingMode::HalfUp);
        $max = $size($a['current'])->isGreaterThan($size($a['previous'])) ? $size($a['current']) : $size($a['previous']);
        $deltas = array_map(fn ($g) => $size($g['delta']), $a['groups']);
        $top = array_reduce($deltas, fn ($m, $d) => $d->isGreaterThan($m) ? $d : $m, BigDecimal::zero());

        return ['current' => $pct($size($a['current']), $max), 'previous' => $pct($size($a['previous']), $max), 'groups' => array_map(fn ($d) => $pct($d, $top), $deltas)];
    }
}
