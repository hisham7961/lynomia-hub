<?php

namespace App\Support\Insights\Strategy;

use App\Models\Project;
use App\Models\Strategy\Initiative;
use App\Models\Strategy\InitiativeProject;
use App\Models\Strategy\Measure;
use App\Models\Strategy\PlanVersion;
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
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Planning/PlanStanding.php
 *
 * أين نحن من الخطة اليوم: سطرٌ لكلِّ هدفٍ ومؤشّرٍ ومبادرة، بحاله وسببه ومصدره. تقرؤه الشاشةُ والمراجعةُ
 * والجوالُ والمساعد من هنا. لا رقمَ للخطة كلِّها: جمعُ هدفٍ ومبيعاتٍ ومشروعٍ في نسبةٍ لا معنى له.
 *
 * الهدفُ في `GoalStanding`. والناتجُ كاملٌ بلا حجب، فلا يُعرض إلا بعد `PlanView::lines`.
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

    /** @return list<array<string, mixed>> */
    public static function of(PlanVersion $v): array
    {
        $company = (string) $v->plan->company_id;
        $day = CarbonImmutable::today();
        $links = InitiativeProject::query()->where('plan_id', $v->plan_id)->where('state', 'linked')->get()->keyBy('initiative_key');
        $projects = Project::withTrashed()->whereIn('id', $links->pluck('project_id'))->get()->keyBy('id');

        return [
            ...GoalStanding::lines($v, PlanReader::user($company), $day),
            ...$v->measures->map(fn (Measure $m) => self::measure($v, $m, $company, $day))->values()->all(),
            ...$v->initiatives->map(fn (Initiative $i) => self::initiative($i, $links[$i->key] ?? null, $projects, $day))->values()->all(),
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
    private static function measure(PlanVersion $v, Measure $m, string $company, CarbonImmutable $day): array
    {
        [$label, $area] = self::METRICS[$m->metric] ?? ['مؤشرٌ لم يعد مسجّلاً', 'sales'];
        [$from, $end] = [$v->starts_on->toDateString(), $v->ends_on->toDateString()];
        $month = $m->span === 'month';
        $line = self::line('measure', $m->key, $label, ['area' => $area, 'target' => self::plain($m->target), 'unit' => $m->currency, 'due' => $end, 'from' => $from, 'source' => 'measured']);
        $range = $month ? self::month($v, $day) : ($v->starts_on->lt($day) ? DateRange::of($from, min($end, $day->subDay()->toDateString())) : null);
        if ($range === null) {
            $none = $month && $day->toDateString() > $end;

            return ['state' => $none ? 'unknown' : 'not_started', 'why' => ! $month ? null : ($none ? 'لا شهرَ كاملاً في مدة الخطة' : 'لم يكتمل شهرٌ من مدة الخطة بعد')] + $line;
        }

        $r = self::reading($m->metric, $company, $range);
        if ($r['value'] !== null && $r['currency'] !== $m->currency) [$r['value'], $r['why']] = [null, 'عملةُ المصدر غيرُ عملة الهدف'];
        $behind = $r['to'] < $range->to();
        $name = $month ? CarbonImmutable::parse($range->from())->locale('ar')->translatedFormat('F Y') : null;
        $line = ['value' => $r['value'], 'as_of' => $r['value'] === null ? null : $r['to'], 'period' => ['from' => $range->from(), 'to' => $r['to']]] + $line;
        if ($r['value'] === null) return ['why' => $r['why']] + $line;

        $line['notes'] = [$month ? "شهرُ {$name} على هدف الشهر." : 'المنتظرُ موزَّعٌ بالتساوي على أيام الخطة.',
            ...($behind ? ["توقّف المصدرُ عند {$r['to']}، والرقمُ حتى ذلك اليوم."] : []), ...$r['notes']];
        $pct = self::percent($r['value'], (string) $m->target);
        if ($month) return ['pct' => $pct, 'state' => $behind ? 'unknown' : ($pct >= 100 ? 'on_track' : 'behind'), 'why' => $behind ? "لم يكتمل استيرادُ {$name}" : null] + $line;

        // الرقمُ قد ينقص بمرتجعٍ أو مصروف: لا يُقال تحقق قبل أن تنتهي المدةُ ويكتملَ مصدرُها وتخلو من تحفّظٍ يغيّره
        $over = $r['to'] >= $end;
        $line = self::judged($line, $pct, $from, $end, CarbonImmutable::parse($r['to'])->addDay(), null, $over && ! $r['doubt']);
        if (! $over && $day->toDateString() > $end) return ['state' => 'unknown', 'why' => 'انتهت المدةُ ولم يكتمل استيرادُ آخرها'] + $line;
        if ($pct >= 100 && $line['state'] !== 'done') return ['state' => $over ? 'unknown' : 'on_track', 'why' => $over ? 'بلغ الهدف، وفي مصدره ما قد يغيّر الرقم' : 'بلغ الهدف، والمدةُ لم تنتهِ وقد ينقص'] + $line;

        return $line;
    }

    /** آخرُ شهرٍ كاملٍ داخل مدة الخطة */
    private static function month(PlanVersion $v, CarbonImmutable $day): ?DateRange
    {
        $end = CarbonImmutable::parse(min($day->toDateString(), $v->ends_on->copy()->addDay()->toDateString()))->startOfMonth()->subDay();

        return $end->startOfMonth()->toDateString() < $v->starts_on->toDateString() ? null : DateRange::of($end->startOfMonth(), $end, 'month');
    }

    /** القيمةُ وعملتُها وآخرُ يومها، وما يتحفّظ به محرّكُها، أو سببُ غيابها @return array{value: ?string, currency: ?string, to: string, why: ?string, notes: list<string>, doubt: bool} */
    private static function reading(string $metric, string $company, DateRange $range): array
    {
        if (MetricRegistry::has($metric)) {
            $a = SalesMetrics::compareForCompany($company, new SalesQuestion($metric, $company, $range->from(), $range->to()));

            return ['value' => $a->current, 'currency' => $a->currency, 'to' => ($a->period ?? $range)->to(), 'why' => $a->current === null ? $a->reason : null, 'notes' => $n = self::own($a->notes),
                'doubt' => $a->held > 0 || array_filter($n, fn ($t) => str_starts_with($t, 'رُفضت')) !== []];
        }
        if (! isset(self::METRICS[$metric])) return ['value' => null, 'currency' => null, 'to' => $range->to(), 'why' => 'المؤشرُ لم يعد مسجّلاً', 'notes' => [], 'doubt' => false];
        $a = Statements::profit(Books::forCompany($company), $range);
        $notes = self::own([...array_column($a['gaps'], 'text'), ...$a['notes']]);

        return ['value' => $a['figures'][substr($metric, 6)] ?? null, 'currency' => $a['currency'], 'to' => $a['period']['to'] ?? $range->to(), 'why' => $a['reason'] ?? 'الدفترُ لا يعطي رقماً لهذه الفترة', 'notes' => $notes, 'doubt' => $notes !== []];
    }

    /** ما يخصّ رقمَ الخطة من تحفّظات محرّكه: لا مقارنةَ هنا، وقصُّ الفترة يُقال وحدَه @param list<string> $notes @return list<string> */
    private static function own(array $notes): array
    {
        return array_values(array_filter($notes, fn (string $t) => preg_match('/فترةُ? المقارنة|فقُصّت/u', $t) !== 1));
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
        if ($p === null || $p->trashed()) return ['why' => 'المشروعُ المرتبط حُذف'] + $line;

        $line = ['record_name' => (string) $p->name, 'record_status' => $p->status, 'as_of' => $p->updated_at?->toDateString()] + $line;
        if (in_array($p->status, ['متوقف', 'ملغى'], true)) return ['state' => 'stopped', 'why' => 'المشروعُ ' . $p->status] + $line;
        if ($p->status === 'مكتمل') return ['state' => 'done', 'pct' => 100] + $line;
        if ($p->launch_exp !== null && $i->due_on !== null && $p->launch_exp->gt($i->due_on)) $line['guarded'][] = ['projects.launchExp', 'موعدُ المشروع ' . $p->launch_exp->toDateString() . '، بعد موعد المبادرة.'];
        $pct = $p->progress === null ? null : (int) $p->progress;
        // «١٠٠٪» والمشروعُ لم يُغلق: لا يُقال تحقّق
        $line = self::judged($line, $pct, (string) $i->starts_on?->toDateString(), (string) $i->due_on?->toDateString(), $day, $pct === null ? 'لم يُكتب تقدمُ المشروع' : null, true);

        return $line['state'] === 'done' ? ['state' => $over ? 'late' : 'on_track', 'why' => 'التقدمُ مئة ولم يُغلق المشروع'] + $line : $line;
    }

    /** @param array<string, mixed> $line @param bool $whole قيس كلُّه، وبلا ذلك لا يُقال «تحقق» @return array<string, mixed> */
    public static function judged(array $line, ?int $pct, string $from, string $due, CarbonImmutable $day, ?string $why, bool $whole): array
    {
        $expected = $from === '' || $due === '' ? null : self::gone($from, $due, $day);
        $state = match (true) {
            $pct !== null && $pct >= 100 && $whole => 'done',
            $from !== '' && $day->toDateString() < $from => 'not_started',
            $due !== '' && $day->toDateString() > $due => 'late',
            $pct === null => 'unknown',
            $expected === null => 'unknown',
            default => $pct >= $expected - self::SLACK ? 'on_track' : 'behind',
        };

        return ['pct' => $pct, 'expected' => $expected, 'state' => $state, 'why' => $why ?? ($pct !== null && $expected === null ? 'بلا موعدٍ تُقاس عليه الوتيرة' : null)] + $line;
    }

    /** سطرٌ بكلِّ مفاتيحه. و`guarded` ملاحظاتٌ لكلٍّ منها حقلٌ يحجبها، يفصل فيها `PlanView` @return array<string, mixed> */
    public static function line(string $kind, string $key, string $name, array $x = []): array
    {
        return $x + ['kind' => $kind, 'key' => $key, 'name' => $name, 'module' => null, 'record_id' => null, 'record_name' => null, 'record_status' => null, 'state' => 'unknown', 'why' => null,
            'value' => null, 'target' => null, 'unit' => null, 'pct' => null, 'expected' => null, 'from' => null, 'due' => null, 'as_of' => null, 'period' => null, 'source' => null,
            'area' => null, 'person_id' => null, 'goals' => [], 'parts' => [], 'notes' => [], 'guarded' => []];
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
