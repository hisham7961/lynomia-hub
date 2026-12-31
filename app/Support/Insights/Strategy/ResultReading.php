<?php

namespace App\Support\Insights\Strategy;

use App\Models\KeyResult;
use App\Models\KpiDef;
use App\Models\MetricPoint;
use App\Support\Insights\KpiMath;
use App\Support\Insights\KrSource;
use Illuminate\Database\Eloquent\Collection as Records;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * قيمُ النتائج الرئيسية من مصادرها ويومُ كلٍّ منها، كما تقرؤها `hub_kr_read`، ومن مصدرٍ وُصف يومَ أُرسلت الخطة.
 * المصدرُ الواحد يُقرأ مرةً مهما تكرّر.
 */
final class ResultReading
{
    private const FIELDS = ['src_module', 'src_col', 'src_status', 'src_record', 'src_metric', 'kpi_id'];

    /** @var array<string, array{0: ?string, 1: ?string, 2: ?string, 3: ?string}> */
    private array $read = [];

    /** @param array<string, array{0: string, 1: string}> $points آخرُ نقطةٍ لكلِّ مقياس: قيمتُها ويومُها */
    private function __construct(private readonly string $company, private readonly array $points)
    {
    }

    /** @param list<array<string, mixed>> $sources @param string $company شركةُ الخطة */
    public static function of(array $sources, string $company): self
    {
        $by = [];
        foreach ($sources as $s) if ($s['source'] === 'metric' && $s['src_module'] && $s['src_record'] && $s['src_metric']) $by[$s['src_module']][] = $s;
        $points = [];
        foreach ($by as $module => $all) {
            $last = DB::table('metric_points')->where('module', $module)->whereIn('record_id', array_unique(array_column($all, 'src_record')))->whereIn('metric', array_unique(array_column($all, 'src_metric')))
                ->groupBy('record_id', 'metric')->select('record_id', 'metric')->selectRaw('max(at) as last_at');
            $rows = MetricPoint::query()->from('metric_points as m')->joinSub($last, 'x', fn ($j) => $j->on('x.record_id', '=', 'm.record_id')->on('x.metric', '=', 'm.metric')->on('x.last_at', '=', 'm.at'))
                ->where('m.module', $module)->orderBy('m.id')->toBase()->get(['m.record_id', 'm.metric', 'm.value', 'm.at']);
            foreach ($rows as $r) $points["{$module}|{$r->record_id}|{$r->metric}"] = [(string) PlanStanding::plain($r->value), substr((string) $r->at, 0, 10)];
        }

        return new self($company, $points);
    }

    /**
     * من أين تأتي قيمةُ كلِّ نتيجة، وأيَّ شركةٍ تقيس، ومعادلةُ المؤشر إن كانت منه
     *
     * @param  Collection<int, KeyResult>  $krs
     * @return array<string, array<string, mixed>> بمعرّف النتيجة
     */
    public static function sources(Collection $krs): array
    {
        $ids = $krs->pluck('kpi_id')->filter()->unique();
        $kpis = $ids->isEmpty() ? $ids : KpiDef::whereIn('id', $ids)->get(['id', 'formula'])->keyBy('id');
        (new Records($krs->all()))->loadMissing('objective:id,company_id');

        return $krs->mapWithKeys(function (KeyResult $k) use ($kpis) {
            $s = ['source' => hub_kr_source($k), 'company' => KrSource::companyOf($k)];
            foreach (self::FIELDS as $f) $s[$f] = filled($k->$f) ? (string) $k->$f : null;
            $formula = $s['source'] === 'kpi' ? $kpis[$k->kpi_id]->formula ?? null : null;

            return [(string) $k->id => $s + ['formula' => is_string($formula) ? json_decode($formula, true) : $formula]];
        })->all();
    }

    /** @param array<string, mixed> $s @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string} القيمةُ ويومُها، أو لِمَ لا قيمة، وعملتُها إن كانت مالاً */
    public function value(array $s): array
    {
        if ($s['source'] === 'metric') return [...$this->points["{$s['src_module']}|{$s['src_record']}|{$s['src_metric']}"] ?? [null, null], null, null];

        return $this->read[PlanPrint::json($s)] ??= $this->live($s);
    }

    /**
     * على الشركة كلِّها بلا قارئ، كما يقيسها المجدولُ في سجل الأهداف (`hub_kr_read`): رقمٌ واحدٌ للنتيجة في الموضعين.
     * ولا يُعرض إلا على من يقرأ مصدرَه (`PlanView`).
     *
     * @param  array<string, mixed>  $s
     * @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string}
     */
    private function live(array $s): array
    {
        if (($s['company'] ?? $this->company) !== $this->company) return [null, null, 'تقيس شركةً غيرَ شركة الخطة', null];
        try {
            $r = $s['source'] === 'kpi' ? KpiMath::value((array) $s['formula'], null, $this->company)
                : ($s['src_module'] === null || ! in_array($s['source'], ['count', 'sum', 'avg'], true) ? [] : KpiMath::metric(self::metric($s), null, $this->company));
        } catch (\Throwable) {
            $r = [];   // كما في `hub_kr_read`: مصدرٌ معطوبٌ لا رقمَ له
        }

        return isset($r['value']) ? [PlanStanding::plain($r['value']), today()->toDateString(), null, filled($r['cur'] ?? null) ? $r['cur'] : null] : [null, null, $r['why'] ?? null, null];
    }

    /** @param array<string, mixed> $s @return array<string, mixed> مقياسُها بشكلِ مقياس المؤشر */
    public static function metric(array $s): array
    {
        return ['agg' => $s['source'], 'module' => $s['src_module'], 'col' => $s['src_col'], 'st' => $s['src_status']];
    }
}
