<?php

namespace App\Support\Insights\Strategy;

use App\Models\KeyResult;
use App\Models\Objective;
use App\Models\Strategy\Goal;
use App\Models\Strategy\PlanVersion;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Planning/PlanProgress.php
 *
 * حالُ الهدف من نتائجه، على ما كان عليه يومَ أُرسلت النسخة: بدايتُه وموعدُه، ولكلِّ نتيجةٍ بدايتُها وهدفُها ووزنُها
 * ومصدرُها. وما تغيّر بعده في السجل يُكتب بجانب السطر ولا يبدّل الحكم. والنسبةُ بحساب `hub_okr_progress` نفسِه.
 */
final class GoalStanding
{
    /** أقلُّ ما يُقاس من أوزان النتائج ليُقال رقمٌ للهدف */
    private const LEAST = 60;

    /** @param Collection<int, Goal> $goals @return array<string, array<string, mixed>> بمعرّف الهدف */
    public static function pins(Collection $goals): array
    {
        [$objectives, $krs] = self::records($goals);
        $sources = ResultReading::sources($krs->collapse());

        return $objectives->map(fn (Objective $o) => ['title' => $o->title, 'from' => $o->date_start?->toDateString(), 'due' => $o->due?->toDateString(),
            'krs' => ($krs[$o->id] ?? new Collection())->reject(fn (KeyResult $k) => $k->trashed() || $k->status === 'ملغاة')->map(fn (KeyResult $k) => self::shape($k, $sources[$k->id]))->values()->all()])->all();
    }

    /** @return array<string, mixed> */
    private static function shape(KeyResult $k, array $src): array
    {
        // وزنٌ لم يُكتب أو كُتب صفراً واحدٌ، كما في سجل الأهداف
        $w = PlanStanding::plain($k->weight);

        return ['id' => (string) $k->id, 'title' => $k->title, 'start' => PlanStanding::plain($k->start_value), 'target' => PlanStanding::plain($k->target_value), 'weight' => $w === null || $w === '0' ? '1' : $w, 'unit' => $k->unit, 'src' => $src];
    }

    /** @param Collection<int, Goal> $goals @return array{0: Collection<string, Objective>, 1: Collection<string, Collection<int, KeyResult>>} */
    private static function records(Collection $goals): array
    {
        $ids = $goals->pluck('objective_id');
        // المحذوفُ يُقرأ: حذفُ المتعثّر لا يخفيه من خطةٍ معتمدة
        $krs = KeyResult::withTrashed()->whereIn('objective_id', $ids)->orderBy('created_at')->orderBy('id')->get();

        return [Objective::withTrashed()->whereIn('id', $ids)->get()->keyBy('id'), $krs->groupBy('objective_id')->map(fn ($g) => $g->toBase())->toBase()];
    }

    /** @return list<array<string, mixed>> */
    public static function lines(PlanVersion $v, string $company, CarbonImmutable $day): array
    {
        $goals = $v->goals->toBase();
        [$objectives, $krs] = self::records($goals);
        $sources = ResultReading::sources($krs->collapse());
        $was = [];
        foreach ($goals as $g) foreach ($g->pinned['krs'] ?? [] as $k) $was[] = $k['src'];
        $read = ResultReading::of([...array_values($sources), ...$was], $company);

        return $goals->map(fn (Goal $g) => self::line($v, $g, $objectives[$g->objective_id] ?? null, $krs[$g->objective_id] ?? new Collection(), $sources, $read, $day))->values()->all();
    }

    /** @param Collection<int, KeyResult> $krs @param array<string, array<string, mixed>> $sources @return array<string, mixed> */
    private static function line(PlanVersion $v, Goal $g, ?Objective $o, Collection $krs, array $sources, ResultReading $read, CarbonImmutable $day): array
    {
        $pinned = $g->pinned;
        $line = PlanStanding::line('goal', $g->key, (string) ($o->title ?? $pinned['title'] ?? ''), ['module' => 'okrs', 'record_id' => $g->objective_id]);
        if ($o === null || $o->trashed()) return ['state' => 'stopped', 'why' => 'الهدفُ حُذف من سجل الأهداف'] + $line;

        $kept = array_column($pinned['krs'] ?? [], null, 'id');
        $parts = $changed = [];
        foreach ($krs as $kr) {
            $was = $kept[$kr->id] ?? null;
            unset($kept[$kr->id]);
            if ($was === null && ($kr->trashed() || $kr->status === 'ملغاة')) continue;
            $now = self::shape($kr, $sources[$kr->id]);
            $parts[] = self::part($kr, $was ?? $now, $read, $pinned === null || $was !== null);
            if ($was !== null && ! $kr->trashed()) $changed += self::changed($was, $now);
        }
        foreach ($kept as $gone) $parts[] = ['id' => $gone['id'], 'name' => $gone['title'], 'start' => $gone['start'], 'target' => $gone['target'], 'unit' => $gone['unit'], 'weight' => $gone['weight'], 'src' => $gone['src'], 'why' => 'حُذفت بعد اعتماد الخطة'] + self::blank();

        $from = ($pinned === null ? $o->date_start?->toDateString() : $pinned['from']) ?? $v->starts_on->toDateString();
        $due = ($pinned === null ? $o->due?->toDateString() : $pinned['due']) ?? $v->ends_on->toDateString();
        $counted = array_values(array_filter($parts, fn ($p) => $p['counted']));
        $days = array_filter(array_column($counted, 'as_of'));
        $line = ['parts' => $parts, 'due' => $due, 'from' => $from, 'target' => '100', 'unit' => '%', 'source' => self::source($counted), 'as_of' => $days === [] ? null : min($days),
            'notes' => self::notes($parts, $changed), 'guarded' => $pinned === null ? [] : self::moved($pinned, $o)] + $line;

        if ($o->status === 'ملغى') return ['state' => 'stopped', 'why' => 'أُلغي في سجل الأهداف'] + $line;
        if ($counted === []) return ['why' => 'بلا نتائج رئيسية تقيسه'] + $line;

        [$pct, $known] = self::progress($counted);
        $line = PlanStanding::judged($line, $pct, $from, $due, $day, $known < count($counted) ? "قيس {$known} من " . count($counted) . ' من نتائجه' : null, $known === count($counted));
        if ($o->status === 'مكتمل' && $line['state'] !== 'done') $line['guarded'][] = ['okrs.status', 'أُغلق في سجل الأهداف «مكتملاً»، ونتائجُه لا تقول ذلك.'];

        return $line;
    }

    /** المتوسطُ الموزون كما في `hub_okr_progress`، ولا رقمَ إن كان المقيسُ أقلَّ من أقلِّه @param list<array<string, mixed>> $counted @return array{0: ?int, 1: int} النسبةُ وعددُ ما عُرف */
    private static function progress(array $counted): array
    {
        $sum = $weight = $all = BigDecimal::zero();
        $known = 0;
        foreach ($counted as $p) {
            $all = $all->plus($p['weight']);
            if ($p['pct'] === null) continue;
            $known++;
            $weight = $weight->plus($p['weight']);
            $sum = $sum->plus(BigDecimal::of($p['pct'])->multipliedBy($p['weight']));
        }
        if (! $weight->isPositive() || $weight->multipliedBy(100)->isLessThan($all->multipliedBy(self::LEAST))) return [null, $known];

        return [$sum->dividedBy($weight, 0, RoundingMode::HALF_UP)->toInt(), $known];
    }

    /** نتيجةٌ على هدفها يومَ أُرسلت. والملغاةُ والمحذوفةُ بعدها تبقى بآخر قيمتها: إلغاءُ المتعثّر لا يرفع الهدف @return array<string, mixed> */
    private static function part(KeyResult $kr, array $on, ResultReading $read, bool $counted): array
    {
        $manual = $on['src']['source'] === 'manual';
        [$value, $day, $why] = $manual ? [PlanStanding::plain($kr->current_value), $kr->current_value === null || $kr->trashed() ? null : $kr->updated_at?->toDateString(), null] : $read->value($on['src']);
        $one = (new KeyResult())->forceFill(['start_value' => $on['start'], 'target_value' => $on['target'], 'current_value' => $value]);
        $pct = $one->pct();
        $said = $pct === null && $one->forceFill(['status' => $kr->status])->pct() !== null;   // المئةُ من كلمة «مكتملة» لا من قياس

        return ['id' => (string) $kr->id, 'name' => (string) $kr->title, 'value' => $value, 'start' => $on['start'], 'target' => $on['target'], 'unit' => $on['unit'], 'weight' => $on['weight'], 'src' => $on['src'],
            'pct' => $said ? 100 : $pct, 'counted' => $counted, 'by_hand' => $manual || $said, 'as_of' => $day,
            'why' => match (true) {
                $kr->trashed() => 'حُذفت بعد اعتماد الخطة',
                $kr->status === 'ملغاة' => 'أُلغيت بعد اعتماد الخطة',
                $on['target'] === null => 'بلا هدفٍ مكتوب',
                $value === null => $manual ? 'لم تُكتب قيمتُها' : ($why === null ? 'مصدرُها لا يعطي رقماً' : "لا رقمَ من مصدرها: {$why}"),
                $said => 'أُعلن اكتمالُها باليد، بلا قيمة بدايةٍ تُقاس عليها',
                $pct === null => 'بلا قيمة بداية، فلا يُعرف أتتقدم أم تتراجع',
                default => null,
            }] + self::blank();
    }

    /** ما تغيّر في نتيجةٍ بعد إرسالها @return array<string, true> */
    private static function changed(array $was, array $now): array
    {
        $eased = self::easier($was, $now);

        return array_fill_keys(array_keys(array_filter(['eased' => $eased, 'هدف' => ! $eased && $was['target'] !== $now['target'], 'بداية' => $was['start'] !== $now['start'],
            'وزن' => $was['weight'] !== $now['weight'], 'مصدر' => PlanPrint::json($was['src']) !== PlanPrint::json($now['src'])])), true);
    }

    /** أصار الهدفُ أسهل؟ أقلُّ حين نريد الزيادة، أو أكثرُ حين نريد النقص */
    public static function easier(array $was, array $now): bool
    {
        if ($was['target'] === null || $now['target'] === null) return $was['target'] !== null;
        [$old, $new] = [BigDecimal::of($was['target']), BigDecimal::of($now['target'])];

        return $old->isGreaterThanOrEqualTo($was['start'] ?? '0') ? $new->isLessThan($old) : $new->isGreaterThan($old);
    }

    /** @param list<array<string, mixed>> $parts @param array<string, true> $changed @return list<string> */
    private static function notes(array $parts, array $changed): array
    {
        $other = array_keys(array_diff_key($changed, ['eased' => 1]));

        return array_values(array_filter([
            isset($changed['eased']) ? 'خُفّض هدفُ نتيجةٍ بعد اعتماد الخطة. الحسابُ هنا على ما اعتُمد.' : null,
            $other ? 'تغيّر في نتائجه بعد اعتماد الخطة: ' . implode('، و', $other) . '. الحسابُ هنا على ما اعتُمد.' : null,
            array_filter($parts, fn ($p) => ! $p['counted']) ? 'أُضيفت نتيجةٌ بعد اعتماد الخطة ولا تدخل في الحساب.' : null,
            array_filter($parts, fn ($p) => $p['counted'] && in_array($p['why'], ['حُذفت بعد اعتماد الخطة', 'أُلغيت بعد اعتماد الخطة'], true)) ? 'حُذفت نتيجةٌ أو أُلغيت بعد اعتماد الخطة، وتبقى في الحساب بآخر قيمةٍ لها.' : null,
        ]));
    }

    /** تاريخٌ تغيّر بعد الإرسال، ومعه الحقلُ الذي يحجبه @return list<array{0: string, 1: string}> */
    private static function moved(array $was, Objective $o): array
    {
        $out = [];
        foreach (['from' => ['okrs.start', 'بدايتُه', $o->date_start?->toDateString()], 'due' => ['okrs.due', 'موعدُه', $o->due?->toDateString()]] as $k => [$field, $what, $now]) {
            if ($was[$k] === $now) continue;
            $out[] = [$field, ($now === null ? "حُذفت من السجل {$what} بعد اعتماد الخطة" : ($was[$k] === null ? 'كُتب' : ($now > $was[$k] ? 'أُجّل' : 'قُدّم')) . ($k === 'from' ? 'ت ' : ' ') . "{$what} بعد اعتماد الخطة إلى {$now}") . '. الحسابُ هنا على ما اعتُمد.'];
        }

        return $out;
    }

    /** أمقيسٌ أم مكتوبٌ باليد أم الاثنان؟ @param list<array<string, mixed>> $parts */
    private static function source(array $parts): ?string
    {
        $known = array_filter($parts, fn ($p) => $p['pct'] !== null);
        $hand = count(array_filter($known, fn ($p) => $p['by_hand']));

        return $known === [] ? null : ($hand === 0 ? 'measured' : ($hand === count($known) ? 'by_hand' : 'mixed'));
    }

    /** @return array<string, mixed> */
    private static function blank(): array
    {
        return ['id' => null, 'name' => null, 'value' => null, 'start' => null, 'target' => null, 'unit' => null, 'weight' => '1', 'pct' => null, 'counted' => true, 'by_hand' => false, 'as_of' => null, 'src' => null, 'why' => null];
    }
}
