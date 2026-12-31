<?php

namespace App\Support\Insights\Strategy\Worth;

use App\Models\KeyResult;
use App\Models\KpiDef;
use App\Models\User;
use App\Support\Insights\KpiMath;
use App\Support\Insights\KrSource;
use App\Support\Insights\Strategy\PlanPrint;
use App\Support\Insights\Strategy\PlanStanding;
use App\Support\Insights\Strategy\PlanView;
use App\Support\Insights\Strategy\ResultReading;
use App\Support\Metrics\DateRange;
use Carbon\CarbonImmutable;

/**
 * ما يُقاس به تحسين: رقمٌ ماليٌّ من محرّكه، أو مؤشرٌ من `kpi_defs`، أو نتيجةٌ رئيسيةٌ مصدرُها سجلات. لا رقمَ يُكتب بيد.
 *
 * الماليُّ يُجمع على أيام فتُقابَل أيامٌ بعددها، وما عداه يُقرأ في يومه. واختيارُ المقياس إفشاءٌ له كما في `KrSource`:
 * لا يختاره إلا من يقرؤه على الشركة كلِّها، ولا يرى ما قيس به إلا من يقرؤه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Value/Measures.php
 */
final class Gauge
{
    public const KINDS = ['figure' => 'أرقامٌ مالية', 'kpi' => 'المؤشرات', 'result' => 'النتائج الرئيسية'];

    /** @param array<string, mixed>|null $s مصدرُ القيمة كما يقرؤه `ResultReading`، وnull للأرقام المالية */
    private function __construct(public readonly string $kind, public readonly string $ref, public readonly string $companyId, public readonly string $name, public readonly ?string $unit,
        public readonly string $better, private readonly ?array $s = null, private readonly ?KeyResult $kr = null)
    {
    }

    public function key(): string
    {
        return "{$this->kind}:{$this->ref}";
    }

    public static function find(string $key, string $companyId): ?self
    {
        return self::many([$key], $companyId)[$key] ?? null;
    }

    /** @param iterable<string> $keys @return array<string, self> ما بقي منها قائماً، بمفتاحه */
    public static function many(iterable $keys, string $companyId): array
    {
        $by = array_fill_keys(array_keys(self::KINDS), []);
        foreach ($keys as $key) {
            [$kind, $ref] = explode(':', $key, 2) + [1 => ''];
            if (isset($by[$kind]) && $ref !== '') $by[$kind][] = $ref;
        }
        $all = [];
        foreach ($by['figure'] as $ref) if (isset(PlanStanding::METRICS[$ref])) $all[] = self::figure($ref, $companyId);
        $q = KpiDef::query();
        $q->whereIn('id', $by['kpi'])->orderBy('id');
        if ($by['kpi']) foreach ($q->get() as $k) $all[] = self::kpi($k, $companyId);
        if ($by['result']) $all = [...$all, ...self::results(KeyResult::query()->whereIn('id', $by['result'])->orderBy('id')->get(), $companyId)];

        return self::keyed($all);
    }

    /** ما يختار منه هذا الكاتب، بصنفه @return array<string, array<string, self>> */
    public static function offers(User $u, string $companyId): array
    {
        $all = array_map(fn (string $m) => self::figure($m, $companyId), array_keys(PlanStanding::METRICS));
        $q = KpiDef::query();
        $q->where('active', true)->orderBy('sort')->orderBy('id');
        foreach ($q->get() as $k) $all[] = self::kpi($k, $companyId);
        $q = hub_read('krs', $u);
        if ($q !== null) {
            $q->where(fn ($w) => $w->whereNull('source')->orWhere('source', '!=', 'manual'))->where(fn ($w) => $w->whereNull('status')->orWhereNotIn('status', ['ملغاة']));
            $all = [...$all, ...self::results(KeyResult::query()->whereIn('id', $q->orderBy('id')->pluck('id'))->orderBy('title')->orderBy('id')->get(), $companyId)];
        }
        $all = self::keyed($all);
        $out = array_fill_keys(array_keys(self::KINDS), []);
        foreach (array_filter(self::seen($u, $all)) as $key => $yes) $out[$all[$key]->kind][$key] = $all[$key];

        return array_filter($out);
    }

    /**
     * أيقرؤها هذا الحسابُ على الشركة كلِّها؟
     *
     * @param  array<string, self>  $all  لشركةٍ واحدة يقرأ هو فيها القسم (`SectionAccess::VALUE`): فلا معزولَ على مشاريع أو عملاء
     * @return array<string, bool>
     */
    public static function seen(User $u, array $all): array
    {
        $results = array_filter($all, fn (self $g) => $g->kind === 'result');
        $open = $results === [] || hub_field_mode($u, 'krs', 'title') === 'hide' || hub_field_mode($u, 'krs', 'currentValue') === 'hide' ? []
            : (hub_read('krs', $u)?->whereIn('id', array_values(array_map(fn (self $g) => $g->ref, $results)))->pluck('id')->flip()->all() ?? []);

        return array_map(fn (self $g) => match (true) {
            $g->s === null => PlanView::area($u, PlanStanding::METRICS[$g->ref][1], $g->companyId),
            $g->kind === 'result' && ! isset($open[$g->ref]) => false,
            $g->s['source'] === 'metric' => $g->kr !== null && KrSource::readable($g->kr, $u),
            $g->s['source'] === 'kpi' => KpiMath::bars((array) $g->s['formula'], $u) === [],
            default => KpiMath::bars(['a' => ResultReading::metric($g->s)], $u) === [],
        }, $all);
    }

    public function seenBy(User $u): bool
    {
        return self::seen($u, ['it' => $this])['it'];
    }

    /** يُجمع على أيام (مبيعاتُ شهر)، أم يُقرأ في يومه (عددُ التذاكر المفتوحة)؟ */
    public function sums(): bool
    {
        return $this->s === null;
    }

    /** ما يقيسه الآن: معادلةٌ تغيّرت بين قياسين لا يُقارَن أحدُهما بالآخر. وخانةٌ فارغةٌ كُتبت أو لم تُكتب سواء، كما في `KpiMath::same` */
    public function print(): string
    {
        $s = $this->s ?? ['figure' => $this->ref];
        if (is_array($f = $s['formula'] ?? null)) {
            $op = hub_str($f['combine'] ?? 'none', 'none');
            $side = fn (string $k) => array_filter(array_map(fn ($v) => trim(hub_str($v)), (array) ($f[$k] ?? [])), fn (string $v) => $v !== '') + ['agg' => 'count'];
            $s['formula'] = [$op, $side('a'), $op === 'none' ? null : $side('b')];
        }

        return hash('sha256', PlanPrint::json($s));
    }

    /**
     * خطُّ الأساس: آخرُ `$days` يوماً اكتمل استيرادُها لما يُجمع، وقيمةُ اليوم لما عداه
     *
     * @return array{value: ?string, unit: ?string, from: ?string, to: string, why: ?string, notes: list<string>}
     */
    public function before(int $days): array
    {
        if (! $this->sums()) return $this->now();
        $end = CarbonImmutable::yesterday();
        $r = $this->over($end->subDays($days - 1)->toDateString(), $end->toDateString());
        // المصدرُ متأخرٌ يوماً أو أياماً: عددُ الأيام نفسُه منتهياً عند آخر يومٍ وصل
        $to = CarbonImmutable::parse($r['to']);

        return $to->lt($end) ? $this->over($to->subDays($days - 1)->toDateString(), $to->toDateString()) : $r;
    }

    /** @return array{value: ?string, unit: ?string, from: ?string, to: string, why: ?string, notes: list<string>} */
    public function over(string $from, string $to): array
    {
        $r = PlanStanding::reading($this->ref, $this->companyId, DateRange::of($from, $to));

        return ['value' => $r['value'], 'unit' => $r['currency'], 'from' => $from, 'to' => $r['to'], 'why' => $r['value'] === null ? (string) ($r['why'] ?? 'المصدرُ لا يعطي رقماً لهذه الأيام') : null, 'notes' => $r['notes']];
    }

    /** @return array{value: ?string, unit: ?string, from: ?string, to: string, why: ?string, notes: list<string>} */
    public function now(): array
    {
        $s = (array) $this->s;
        [$value, $day, $why, $cur] = ResultReading::of([$s], $this->companyId)->value($s);

        return ['value' => $value, 'unit' => KpiMath::unit($this->unit, $cur), 'from' => null, 'to' => $day ?? today()->toDateString(), 'why' => $value === null ? ($why ?? 'مصدرُه لا يعطي رقماً اليوم') : null, 'notes' => []];
    }

    private static function figure(string $metric, string $companyId): self
    {
        return new self('figure', $metric, $companyId, PlanStanding::METRICS[$metric][0], null, 'up');
    }

    private static function kpi(KpiDef $k, string $companyId): self
    {
        $s = ['source' => 'kpi', 'company' => $companyId, 'src_module' => null, 'src_col' => null, 'src_status' => null, 'src_record' => null, 'src_metric' => null, 'kpi_id' => (string) $k->id, 'formula' => (array) $k->formula];

        return new self('kpi', (string) $k->id, $companyId, (string) $k->name, filled($k->unit) ? (string) $k->unit : null, $k->good === 'down' ? 'down' : 'up', $s);
    }

    /** ما تُكتب قيمتُه بيدٍ لا يصلح مقياساً، وما يقيس شركةً أخرى @param iterable<KeyResult> $krs @return list<self> */
    private static function results(iterable $krs, string $companyId): array
    {
        $krs = collect($krs);
        $sources = ResultReading::sources($krs);
        $out = [];
        foreach ($krs as $k) {
            $s = $sources[(string) $k->id];
            if ($s['source'] === 'manual' || $s['company'] !== $companyId) continue;
            $down = $k->start_value !== null && $k->target_value !== null && (float) $k->target_value < (float) $k->start_value;
            $out[] = new self('result', (string) $k->id, $companyId, (string) $k->title, filled($k->unit) ? (string) $k->unit : null, $down ? 'down' : 'up', $s, $k);
        }

        return $out;
    }

    /** @param list<self> $all @return array<string, self> */
    private static function keyed(array $all): array
    {
        $out = [];
        foreach ($all as $g) $out[$g->key()] = $g;

        return $out;
    }
}
