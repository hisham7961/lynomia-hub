<?php

namespace App\Support\Insights\Strategy;

use App\Models\Strategy\Initiative;
use App\Models\Strategy\Measure;
use App\Models\Strategy\PlanPart;
use App\Models\Strategy\PlanVersion;
use App\Models\Strategy\Point;
use App\Models\User;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Planning/PlanDifference.php
 *
 * الفرقُ بين نسختين بمفتاح الجزء لا بترتيبه. والهدفُ الذي صار أسهل يُقال وحدَه أولاً: هو أكثرُ ما يُغيَّر بصمت.
 */
final class PlanDifference
{
    private const FIELDS = [
        'points' => ['place' => 'الموضع', 'text' => 'النص'],
        'goals' => ['why' => 'السبب', 'due' => 'الموعد', 'krs' => 'النتائج'],
        'measures' => ['target' => 'الهدف', 'currency' => 'العملة', 'why' => 'السبب'],
        'initiatives' => ['name' => 'الاسم', 'what' => 'الوصف', 'person_id' => 'المسؤول', 'starts_on' => 'البداية', 'due_on' => 'الموعد', 'budget' => 'الميزانية'],
    ];

    public const PARTS = ['points' => 'التحليل', 'goals' => 'الأهداف', 'measures' => 'المؤشرات المالية', 'initiatives' => 'المبادرات'];

    /**
     * @return array{eased: list<string>, rows: list<array{part: string, how: 'added'|'removed'|'changed', name: string, fields: list<array{label: string, from: ?string, to: ?string}>}>}
     */
    public static function between(User $u, PlanVersion $a, PlanVersion $b): array
    {
        $rows = $eased = [];
        foreach (['aim' => 'إلى أين', 'starts_on' => 'البداية', 'ends_on' => 'النهاية', 'owner_id' => 'صاحب الخطة'] as $f => $label) {
            [$x, $y] = [self::say($u, $f, $a->$f), self::say($u, $f, $b->$f)];
            if ($x !== $y) $rows[] = ['part' => 'الخطة', 'how' => 'changed', 'name' => $label, 'fields' => [['label' => $label, 'from' => $x, 'to' => $y]]];
        }
        $names = self::goalNames($u, $a, $b);
        foreach (self::PARTS as $part => $title) {
            $was = $a->$part()->get()->keyBy('key');
            $now = $b->$part()->where(fn ($q) => $part === 'points' ? $q->where('suggested', false) : $q)->get()->keyBy('key');
            foreach ($was->keys()->merge($now->keys())->unique() as $key) {
                [$x, $y] = [$was[$key] ?? null, $now[$key] ?? null];
                $one = $y ?? $x;
                $money = $part !== 'measures' || PlanView::area($u, PlanStanding::METRICS[$one->metric][1] ?? 'sales', (string) $a->plan->company_id);
                $name = match ($part) {
                    'points' => PlanDesk::PLACES[$one->kind][$one->place],
                    'goals' => $names[$one->objective_id] ?? 'هدفٌ لا يظهر لحسابك',
                    'measures' => $money ? PlanStanding::METRICS[$one->metric][0] ?? 'مؤشر مالي' : 'مؤشر مالي',
                    default => $one->name,
                };
                if ($x === null || $y === null) {
                    $rows[] = ['part' => $title, 'how' => $x === null ? 'added' : 'removed', 'name' => $name, 'fields' => $part === 'points' ? [['label' => 'النص', 'from' => $x?->text, 'to' => $y?->text]] : []];
                    if ($y === null && in_array($part, ['goals', 'measures'], true)) $eased[] = "حُذف «{$name}».";
                    continue;
                }
                $fields = [];
                foreach (self::FIELDS[$part] as $f => $label) {
                    if ($part === 'goals' && $f !== 'why' && ! isset($names[$one->objective_id])) continue;
                    [$from, $to] = [self::value($u, $x, $f), self::value($u, $y, $f)];
                    if ($from === $to) continue;
                    $fields[] = $money ? ['label' => $label, 'from' => $from, 'to' => $to] : ['label' => $label, 'from' => '•••', 'to' => '•••'];
                }
                if ($fields !== []) $rows[] = ['part' => $title, 'how' => 'changed', 'name' => $name, 'fields' => $fields];
                if (($name === 'هدفٌ لا يظهر لحسابك' && $part === 'goals') || ! $money) continue;
                array_push($eased, ...self::easier($part, $x, $y, $name));
            }
        }

        return ['eased' => $eased, 'rows' => $rows];
    }

    /** @return list<string> */
    private static function easier(string $part, PlanPart $x, PlanPart $y, string $name): array
    {
        if ($x instanceof Measure && $y instanceof Measure) {
            return $x->currency === $y->currency && BigDecimal::of($y->target)->isLessThan($x->target) ? ["خُفّض هدفُ «{$name}»."] : [];
        }
        if ($x instanceof Initiative && $y instanceof Initiative) return $x->due_on !== null && $y->due_on !== null && $y->due_on->gt($x->due_on) ? ["أُجّل موعدُ «{$name}»."] : [];
        if ($part !== 'goals') return [];
        [$was, $now] = [self::shape($x), self::shape($y)];
        $out = $was['due'] !== null && $now['due'] !== null && $now['due'] > $was['due'] ? ["أُجّل موعدُ «{$name}»."] : [];
        $new = array_column($now['krs'], null, 'id');
        foreach ($was['krs'] as $k) {
            $n = $new[$k['id']] ?? null;
            if ($n === null) $out[] = "حُذفت نتيجةٌ من «{$name}».";
            elseif ($k['target'] !== null && $n['target'] !== null) {
                $up = BigDecimal::of($k['target'])->isGreaterThanOrEqualTo($k['start'] ?? '0');
                $c = BigDecimal::of($n['target'])->compareTo($k['target']);
                if ($up ? $c < 0 : $c > 0) $out[] = "سُهّل هدفُ نتيجةٍ في «{$name}».";
            }
        }

        return $out;
    }

    /** الهدفُ كما كان: ما حُفظ يومَ الإرسال، والمسودةُ كما هو الآن @return array{due: ?string, krs: list<array<string, mixed>>} */
    private static function shape(PlanPart $g): array
    {
        /** @var \App\Models\Strategy\Goal $g */
        return $g->pinned ?? PlanDesk::pin($g);
    }

    private static function value(User $u, PlanPart $row, string $f): ?string
    {
        if ($f === 'due') return self::shape($row)['due'];
        if ($f === 'krs') {
            if (! hub_can($u, 'krs', 'v') || hub_field_mode($u, 'krs', 'targetValue') === 'hide' || hub_field_mode($u, 'krs', 'title') === 'hide') return null;

            return implode("\n", array_map(fn ($k) => $k['title'] . ': ' . ($k['start'] ?? '؟') . ' ← ' . ($k['target'] ?? '؟') . ' ' . $k['unit'] . ($k['weight'] === '1' ? '' : "، وزنها {$k['weight']}"), self::shape($row)['krs'])) ?: null;
        }

        return $f === 'budget' && $row instanceof Initiative ? ($row->budget === null ? null : (PlanAccess::seesMoney($u) ? Money::group((string) PlanStanding::plain($row->budget)) . ' ' . $row->currency : '•••'))
            : self::say($u, $f, $f === 'place' && $row instanceof Point ? PlanDesk::PLACES[$row->kind][$row->place] : $row->$f);
    }

    private static function say(User $u, string $f, mixed $v): ?string
    {
        return match (true) {
            $v === null || $v === '' => null,
            in_array($f, ['person_id', 'owner_id'], true) => (string) (User::withTrashed()->whereKey($v)->value('name') ?? '؟'),
            $f === 'target' => Money::group((string) PlanStanding::plain($v)),
            $v instanceof \DateTimeInterface => $v->format('Y-m-d'),
            default => (string) $v,
        };
    }

    /** @return array<string, string> */
    private static function goalNames(User $u, PlanVersion $a, PlanVersion $b): array
    {
        if (hub_field_mode($u, 'okrs', 'title') === 'hide') return [];

        return hub_read('okrs', $u)?->whereIn('id', $a->goals()->pluck('objective_id')->merge($b->goals()->pluck('objective_id')))->pluck('title', 'id')->all() ?? [];
    }
}
