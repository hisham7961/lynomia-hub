<?php

namespace App\Support\Insights\Strategy;

use App\Models\KeyResult;
use App\Models\Objective;
use App\Models\Project;
use App\Models\Strategy\Goal;
use App\Models\Strategy\Initiative;
use App\Models\Strategy\InitiativeProject;
use App\Models\Strategy\Measure;
use App\Models\Strategy\PlanVersion;
use App\Models\User;
use App\Support\Insights\Decisions\Score;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\SalesQuestion;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Planning/{PlanStanding,PlanProgress}.php
 *
 * أين نحن من الخطة اليوم: سطرٌ لكلِّ هدفٍ ومؤشّرٍ ومبادرة، بحاله وسببه ومصدره. تقرؤه الشاشةُ والمراجعةُ
 * والجوالُ والمساعد من هنا. لا رقمَ للخطة كلِّها: جمعُ هدفٍ ومبيعاتٍ ومشروعٍ في نسبةٍ لا معنى له.
 *
 * الناتجُ كاملٌ بلا حجب، فلا يُعرض إلا بعد `PlanView::lines`.
 */
final class PlanStanding
{
    public const STATES = ['late' => 'فات موعده', 'behind' => 'متأخر', 'stopped' => 'متوقف', 'unknown' => 'لا نعرف',
        'on_track' => 'على المسار', 'done' => 'تحقق', 'not_started' => 'لم يبدأ موعده', 'withheld' => 'لا يظهر لك'];

    /** ما يُسأل عنه: لماذا؟ */
    public const LATE = ['late', 'behind', 'stopped'];

    public const KINDS = ['goal' => 'هدف', 'measure' => 'مؤشر مالي', 'initiative' => 'مبادرة'];

    /** المؤشّراتُ الماليّةُ التي تُقرأ من محرّكاتها، وبابُ كلٍّ منها */
    public const METRICS = [MetricRegistry::CONFIRMED => ['المبيعات المؤكدة', 'sales'], MetricRegistry::INVOICED => ['صافي المبيعات المفوترة', 'sales'],
        'books.income' => ['الإيراد في الدفاتر', 'books'], 'books.net' => ['الربح في الدفاتر', 'books']];

    public const SPANS = ['plan' => 'مجموع مدة الخطة', 'month' => 'كل شهر'];

    /** هامشُ الوتيرة، كما في `hub_okr_pace` */
    private const SLACK = 5;

    /** أقلُّ ما يُقاس من أوزان النتائج ليُقال رقمٌ للهدف */
    private const LEAST = '60';

    /** @return list<array<string, mixed>> */
    public static function of(PlanVersion $v): array
    {
        $company = (string) $v->plan->company_id;
        $day = CarbonImmutable::today();
        $goals = $v->goals()->get();
        $objectives = Objective::whereIn('id', $goals->pluck('objective_id'))->get()->keyBy('id');
        $krs = KeyResult::whereIn('objective_id', $goals->pluck('objective_id'))->orderBy('created_at')->orderBy('id')->get()->groupBy('objective_id');
        $as = PlanReader::user($company);
        $links = InitiativeProject::query()->where('plan_id', $v->plan_id)->where('state', 'linked')->get()->keyBy('initiative_key');
        $projects = Project::whereIn('id', $links->pluck('project_id'))->get()->keyBy('id');

        return [
            ...$goals->map(fn (Goal $g) => self::goal($v, $g, $objectives[$g->objective_id] ?? null, $krs[$g->objective_id] ?? new Collection(), $as, $day))->values()->all(),
            ...$v->measures()->get()->map(fn (Measure $m) => self::measure($v, $m, $company, $day))->values()->all(),
            ...$v->initiatives()->get()->map(fn (Initiative $i) => self::initiative($i, $links[$i->key] ?? null, $projects, $day))->values()->all(),
        ];
    }

    /** ما مضى من المدة، من ٠ إلى ١٠٠ */
    public static function gone(\DateTimeInterface|string $from, \DateTimeInterface|string $to, \DateTimeInterface|string $day): int
    {
        [$a, $b, $d] = array_map(fn ($x) => CarbonImmutable::parse($x)->startOfDay(), [$from, $to, $day]);
        $all = $a->diffInDays($b, false);

        return $all <= 0 ? ($d->lt($b) ? 0 : 100) : (int) max(0, min(100, round($a->diffInDays($d, false) * 100 / $all)));
    }

    /** @return array<string, mixed> */
    private static function goal(PlanVersion $v, Goal $g, ?Objective $o, Collection $krs, User $as, CarbonImmutable $day): array
    {
        $pinned = $g->pinned;
        $line = self::line('goal', $g->key, (string) ($o->title ?? $pinned['title'] ?? ''), ['module' => 'okrs', 'record_id' => $g->objective_id, 'parts' => []]);
        if ($o === null) return ['why' => 'الهدفُ حُذف من سجل الأهداف'] + $line;

        $kept = array_column($pinned['krs'] ?? [], null, 'id');
        $notes = $parts = [];
        foreach ($krs as $kr) {
            if ($kr->status === 'ملغاة' && ! isset($kept[$kr->id])) continue;
            $parts[] = self::result($kr, $pinned === null ? null : ($kept[$kr->id] ?? []), $as);
            unset($kept[$kr->id]);
        }
        foreach ($kept as $gone) {
            $parts[] = ['id' => $gone['id'], 'name' => $gone['title'], 'counted' => true, 'weight' => $gone['weight'], 'why' => 'حُذفت بعد اعتماد الخطة'] + self::part();
        }
        if (array_filter($parts, fn ($p) => $p['eased'])) $notes[] = 'خُفّض هدفُ نتيجةٍ بعد اعتماد الخطة. الحسابُ هنا على ما اعتُمد.';
        if (array_filter($parts, fn ($p) => ! $p['counted'])) $notes[] = 'أُضيفت نتيجةٌ بعد اعتماد الخطة ولا تدخل في الحساب.';

        $due = $pinned['due'] ?? $o->due?->toDateString() ?? $v->ends_on->toDateString();
        if (($pinned['due'] ?? null) !== null && $o->due !== null && $o->due->toDateString() > $pinned['due']) $notes[] = 'أُجّل موعدُه بعد اعتماد الخطة إلى ' . $o->due->toDateString() . '.';
        $from = $o->date_start?->toDateString() ?? $v->starts_on->toDateString();
        $counted = array_filter($parts, fn ($p) => $p['counted'] && BigDecimal::of($p['weight'])->isPositive());
        $line = ['parts' => $parts, 'notes' => $notes, 'due' => $due, 'from' => $from, 'target' => '100', 'unit' => '%',
            'source' => self::sources($counted)] + $line;

        if ($o->status === 'ملغى') return ['state' => 'stopped', 'why' => 'أُلغي في سجل الأهداف'] + $line;
        if ($counted === []) return ['why' => $parts === [] ? 'بلا نتائج رئيسية تقيسه' : 'أوزانُ نتائجه كلُّها صفر'] + $line;

        $score = Score::weigh(array_column($counted, 'weight', 'id'), self::LEAST, array_map(fn ($p) => $p === null ? null : (string) $p, array_column($counted, 'pct', 'id')));
        $known = count(array_filter($counted, fn ($p) => $p['pct'] !== null));
        $pct = $score->value === null ? null : (int) (string) BigDecimal::of($score->value)->toScale(0, RoundingMode::HALF_UP);
        $why = $known < count($counted) ? "قيس {$known} من " . count($counted) . ' من نتائجه' : null;

        return self::judged($line, $pct, $from, $due, $day, $why);
    }

    /** نتيجةٌ رئيسية: قيمتُها الآن على هدفها يومَ الاعتماد. `$was` فارغٌ لما أُضيف بعده، وnull للمسودة @return array<string, mixed> */
    private static function result(KeyResult $kr, ?array $was, User $as): array
    {
        $manual = hub_kr_source($kr) === 'manual';
        $read = $manual ? null : hub_kr_read($kr, $as);
        $value = $manual ? $kr->current_value : ($read === null ? null : self::plain($read));
        $on = $was ?: ['start' => $kr->start_value, 'target' => $kr->target_value, 'weight' => $kr->weight];
        $pinned = $kr->replicate();
        $pinned->forceFill(['start_value' => $on['start'], 'target_value' => $on['target'], 'current_value' => $value]);
        $pct = $kr->status === 'ملغاة' ? null : $pinned->pct();

        return ['id' => (string) $kr->id, 'name' => (string) $kr->title, 'value' => self::plain($value), 'start' => self::plain($on['start']), 'target' => self::plain($on['target']),
            'unit' => $kr->unit, 'weight' => $on['weight'] === null ? '1' : (string) self::plain($on['weight']), 'pct' => $pct, 'counted' => $was !== [],
            'eased' => (bool) $was && self::easier($was, $kr), 'by_hand' => $manual,
            'as_of' => $manual ? ($value === null ? null : $kr->updated_at?->toDateString()) : now()->toDateString(),
            'why' => match (true) {
                $kr->status === 'ملغاة' => 'أُلغيت بعد اعتماد الخطة',
                $on['target'] === null => 'بلا هدفٍ مكتوب',
                $value === null => $manual ? 'لم تُكتب قيمتُها' : 'مصدرُها لا يعطي رقماً',
                $pct === null => 'بلا قيمة بداية، فلا يُعرف أتتقدم أم تتراجع',
                default => null,
            }] + self::part();
    }

    /** أصار الهدفُ أسهل؟ أقلُّ حين نريد الزيادة، أو أكثرُ حين نريد النقص */
    private static function easier(array $was, KeyResult $kr): bool
    {
        if ($was['target'] === null || $kr->target_value === null) return $was['target'] !== null;
        [$old, $new] = [BigDecimal::of($was['target']), BigDecimal::of($kr->target_value)];

        return $old->isGreaterThanOrEqualTo($was['start'] ?? '0') ? $new->isLessThan($old) : $new->isGreaterThan($old);
    }

    /** @return array<string, mixed> */
    private static function measure(PlanVersion $v, Measure $m, string $company, CarbonImmutable $day): array
    {
        [$label, $area] = self::METRICS[$m->metric] ?? ['مؤشرٌ لم يعد مسجّلاً', 'sales'];
        $month = $m->span === 'month';
        $line = self::line('measure', $m->key, $label, ['area' => $area, 'target' => self::plain($m->target), 'unit' => $m->currency, 'due' => $v->ends_on->toDateString(), 'from' => $v->starts_on->toDateString(), 'source' => 'measured',
            'notes' => $month ? ['آخرُ شهرٍ مكتمل على هدف الشهر.'] : ['المنتظرُ حتى اليوم موزَّعٌ بالتساوي على أيام الخطة.']]);
        $yesterday = $day->subDay();
        $range = $month ? SalesScreen::preset('last_month') : null;
        if ($range === null && $v->starts_on->lte($yesterday)) $range = DateRange::of($v->starts_on, $v->ends_on->min($yesterday));
        if ($range === null || $range->from() < $v->starts_on->startOfMonth()->toDateString()) {
            return ['state' => 'not_started', 'why' => $month ? 'لم يكتمل شهرٌ من مدة الخطة بعد' : null] + $line;
        }

        [$value, $currency, $to, $why] = self::reading($m->metric, $company, $range);
        if ($value !== null && $currency !== $m->currency) [$value, $why] = [null, 'عملةُ المصدر غيرُ عملة الهدف'];
        $line = ['value' => $value, 'as_of' => $value === null ? null : $to, 'period' => ['from' => $range->from(), 'to' => $to ?? $range->to()]] + $line;
        if ($value === null) return ['why' => $why] + $line;

        $pct = self::percent($value, (string) $m->target);
        if ($month) return ['pct' => $pct, 'state' => $pct >= 100 ? 'on_track' : 'behind'] + $line;

        return self::judged($line, $pct, $v->starts_on->toDateString(), $v->ends_on->toDateString(), CarbonImmutable::parse($to)->addDay());
    }

    /** @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string} القيمةُ وعملتُها وآخرُ يومها، أو سببُ غيابها */
    private static function reading(string $metric, string $company, DateRange $range): array
    {
        if (MetricRegistry::has($metric)) {
            $a = SalesMetrics::compareForCompany($company, new SalesQuestion($metric, $company, $range->from(), $range->to()));

            return [$a->current, $a->currency, ($a->period ?? $range)->to(), $a->current === null ? $a->reason : null];
        }
        if (! isset(self::METRICS[$metric])) return [null, null, null, 'المؤشرُ لم يعد مسجّلاً'];
        $a = Statements::profit(Books::forCompany($company), $range);

        return [$a['figures'][substr($metric, 6)] ?? null, $a['currency'], $a['period']['to'] ?? $range->to(), $a['reason'] ?? 'الدفترُ لا يعطي رقماً لهذه الفترة'];
    }

    /** @return array<string, mixed> */
    private static function initiative(Initiative $i, ?InitiativeProject $link, Collection $projects, CarbonImmutable $day): array
    {
        $line = self::line('initiative', $i->key, $i->name, ['from' => $i->starts_on?->toDateString(), 'due' => $i->due_on?->toDateString(), 'person_id' => $i->person_id, 'goals' => (array) $i->goals]);
        $started = $i->starts_on === null || $i->starts_on->lte($day);
        $over = $i->due_on !== null && $i->due_on->lt($day);
        if ($link === null) {
            return ['state' => $over ? 'late' : ($started ? 'unknown' : 'not_started'), 'why' => 'بلا مشروعٍ يقيس تقدمها'] + $line;
        }
        $p = $projects[$link->project_id] ?? null;
        $line = ['module' => 'projects', 'record_id' => $link->project_id, 'source' => 'by_hand', 'unit' => '%', 'target' => '100'] + $line;
        if ($p === null) return ['why' => 'المشروعُ المرتبط حُذف'] + $line;

        $line = ['record_name' => (string) $p->name, 'record_status' => $p->status] + $line;
        if (in_array($p->status, ['متوقف', 'ملغى'], true)) return ['state' => 'stopped', 'why' => 'المشروعُ ' . $p->status] + $line;
        if ($p->status === 'مكتمل') return ['state' => 'done', 'pct' => 100] + $line;
        if ($p->launch_exp !== null && $i->due_on !== null && $p->launch_exp->gt($i->due_on)) $line['notes'][] = 'موعدُ المشروع ' . $p->launch_exp->toDateString() . '، بعد موعد المبادرة.';
        $pct = $p->progress === null ? null : (int) $p->progress;
        // «١٠٠٪» والمشروعُ لم يُغلق: لا يُقال تحقّق
        $line = self::judged($line, $pct, (string) $i->starts_on?->toDateString(), (string) $i->due_on?->toDateString(), $day, $pct === null ? 'لم يُكتب تقدمُ المشروع' : null);

        return $line['state'] === 'done' ? ['state' => $over ? 'late' : 'on_track', 'why' => 'التقدمُ مئة ولم يُغلق المشروع'] + $line : $line;
    }

    /** @param array<string, mixed> $line @return array<string, mixed> */
    private static function judged(array $line, ?int $pct, string $from, string $due, CarbonImmutable $day, ?string $why = null): array
    {
        $expected = $from === '' || $due === '' ? null : self::gone($from, $due, $day);
        $state = match (true) {
            $pct !== null && $pct >= 100 => 'done',
            $from !== '' && $day->toDateString() < $from => 'not_started',
            $due !== '' && $day->toDateString() > $due => 'late',
            $pct === null => 'unknown',
            $expected === null => 'unknown',
            default => $pct >= $expected - self::SLACK ? 'on_track' : 'behind',
        };

        return ['pct' => $pct, 'expected' => $expected, 'state' => $state, 'why' => $why ?? ($pct !== null && $expected === null ? 'بلا موعدٍ تُقاس عليه الوتيرة' : null)] + $line;
    }

    /** @return array<string, mixed> */
    private static function line(string $kind, string $key, string $name, array $x = []): array
    {
        return $x + ['kind' => $kind, 'key' => $key, 'name' => $name, 'module' => null, 'record_id' => null, 'record_name' => null, 'record_status' => null, 'state' => 'unknown', 'why' => null,
            'value' => null, 'target' => null, 'unit' => null, 'pct' => null, 'expected' => null, 'from' => null, 'due' => null, 'as_of' => null, 'period' => null, 'source' => null,
            'area' => null, 'person_id' => null, 'goals' => [], 'parts' => [], 'notes' => []];
    }

    /** @return array<string, mixed> */
    private static function part(): array
    {
        return ['id' => null, 'name' => null, 'value' => null, 'start' => null, 'target' => null, 'unit' => null, 'weight' => '1', 'pct' => null, 'counted' => true, 'eased' => false, 'by_hand' => false, 'as_of' => null, 'why' => null];
    }

    /** أمقيسٌ أم مكتوبٌ باليد أم الاثنان؟ @param array<array<string, mixed>> $parts */
    private static function sources(array $parts): ?string
    {
        $known = array_filter($parts, fn ($p) => $p['pct'] !== null);
        $hand = count(array_filter($known, fn ($p) => $p['by_hand']));

        return $known === [] ? null : ($hand === 0 ? 'measured' : ($hand === count($known) ? 'by_hand' : 'mixed'));
    }

    private static function percent(string $value, string $target): int
    {
        return (int) (string) BigDecimal::of($value)->multipliedBy(100)->dividedBy($target, 0, RoundingMode::DOWN);
    }

    public static function plain(mixed $n): ?string
    {
        return $n === null || $n === '' ? null : (string) BigDecimal::of((string) $n)->strippedOfTrailingZeros()->toBigDecimal();
    }
}
