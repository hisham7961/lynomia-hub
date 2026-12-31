<?php

namespace App\Support\Insights\Strategy;

use App\Models\Strategy\Goal;
use App\Models\Strategy\Initiative;
use App\Models\Strategy\Measure;
use App\Models\Strategy\Plan;
use App\Models\Strategy\PlanPart;
use App\Models\Strategy\PlanVersion;
use App\Models\Strategy\Point;
use App\Models\User;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Planning/PlanDifference.php
 *
 * الفرقُ بين نسختين: الهدفُ بهدفه في السجل، والمؤشرُ باسمه ومدته، وما سواهما بمفتاحه؛ فما حُذف وأُعيد ليس جديداً.
 * والهدفُ الذي صار أسهل يُقال وحدَه أولاً: هو أكثرُ ما يُغيَّر بصمت. والمضافُ والمحذوفُ بكلِّ حقولهما.
 */
final class PlanDifference
{
    private const FIELDS = [
        'points' => ['place' => 'الموضع', 'text' => 'النص'],
        'goals' => ['why' => 'السبب', 'from' => 'البداية', 'due' => 'الموعد', 'krs' => 'النتائج'],
        'measures' => ['target' => 'الهدف', 'currency' => 'العملة', 'span' => 'المدة', 'why' => 'السبب'],
        'initiatives' => ['name' => 'الاسم', 'what' => 'الوصف', 'person_id' => 'المسؤول', 'starts_on' => 'البداية', 'due_on' => 'الموعد', 'budget' => 'الميزانية', 'goals' => 'تخدم'],
    ];

    public const HOW = ['added' => 'أُضيف', 'removed' => 'حُذف', 'changed' => 'تغيّر'];

    public const PARTS = ['points' => 'التحليل', 'goals' => 'الأهداف', 'measures' => 'المؤشرات المالية', 'initiatives' => 'المبادرات'];

    private const HIDDEN = 'هدفٌ لا يظهر لحسابك';

    /** @var array<string, array<string, mixed>> الهدفُ كما ثُبِّت في نسخته، والمسودةُ كما هو الآن */
    private array $shapes = [];

    /** @var array<string, string> */
    private array $people;

    /** @var array<string, string> أسماءُ الأهداف التي يقرؤها، بمعرّفها */
    private array $names = [];

    /** @var array<string, string> الأسماءُ نفسُها بمفتاح الهدف في الخطة */
    private array $keys = [];

    /** @var array<string, bool> */
    private array $areas = [];

    private function __construct(private readonly User $u, private readonly PlanVersion $a, private readonly PlanVersion $b)
    {
        $goals = $a->goals->toBase()->merge($b->goals->toBase());
        $live = GoalStanding::pins($goals->whereNull('pinned'));
        foreach ($goals as $g) $this->shapes[$g->id] = $g->pinned ?? $live[$g->objective_id] ?? ['title' => null, 'from' => null, 'due' => null, 'krs' => []];
        if (hub_field_mode($u, 'okrs', 'title') !== 'hide') $this->names = hub_read('okrs', $u)?->whereIn('id', $goals->pluck('objective_id'))->pluck('title', 'id')->all() ?? [];
        foreach ($goals as $g) $this->keys[$g->key] = $this->names[$g->objective_id] ?? self::HIDDEN;
        $this->people = User::withTrashed()->whereIn('id', [$a->owner_id, $b->owner_id, ...$a->initiatives->pluck('person_id'), ...$b->initiatives->pluck('person_id')])->pluck('name', 'id')->all();
        foreach (PlanStanding::METRICS as [, $area]) $this->areas[$area] ??= PlanView::area($u, $area, (string) $a->plan->company_id);
    }

    /**
     * أيُّ نسختين تُقارنان؟ الأحدثُ بما بُنيت عليه ما لم تُسمَّيا. والملغاةُ خارجها.
     *
     * @return array{from: PlanVersion, to: PlanVersion, all: Collection<int, PlanVersion>}|null
     */
    public static function pair(Plan $p, ?int $to = null, ?int $from = null): ?array
    {
        $all = $p->versions()->where('state', '!=', 'cancelled')->get()->keyBy('version');
        $b = $all->get($to ?? (int) $all->keys()->max());
        $a = $b === null ? null : $all->get($from ?? (int) $b->base_version);

        return $a === null || $b === null || $a->version >= $b->version ? null : ['from' => $a, 'to' => $b, 'all' => $all];
    }

    /**
     * @return array{eased: list<string>, rows: list<array{part: string, how: 'added'|'removed'|'changed', name: string, fields: list<array{label: string, from: ?string, to: ?string}>}>}
     */
    public static function between(User $u, PlanVersion $a, PlanVersion $b): array
    {
        return (new self($u, $a, $b))->read();
    }

    /** محتوى نسخةٍ واحدة كاملاً، بالحقول نفسِها @return array<string, list<array{name: string, fields: list<array{label: string, text: string}>}>> بعنوان الجزء */
    public static function whole(User $u, PlanVersion $v): array
    {
        $d = new self($u, $v, $v);
        $out = [];
        foreach (array_diff_key(self::PARTS, ['points' => 1]) as $part => $title) {
            foreach ($v->$part as $row) {
                $fields = array_map(fn ($f) => ['label' => $f['label'], 'text' => (string) $f['to']], $d->fields($part, null, $row));
                $out[$title][] = ['name' => $d->name($part, $row), 'fields' => array_values(array_filter($fields, fn ($f) => $f['label'] !== 'الاسم'))];
            }
        }

        return $out;
    }

    /** @return array{eased: list<string>, rows: list<array<string, mixed>>} */
    private function read(): array
    {
        $rows = [];
        $eased = [[], [], []];   // ما خُفِّض، ثم ما حُذف، ثم ما أُجِّل
        foreach (['aim' => 'إلى أين', 'starts_on' => 'البداية', 'ends_on' => 'النهاية', 'owner_id' => 'صاحب الخطة'] as $f => $label) {
            [$x, $y] = [$this->say($f, $this->a->$f), $this->say($f, $this->b->$f)];
            if ($x !== $y) $rows[] = ['part' => 'الخطة', 'how' => 'changed', 'name' => $label, 'fields' => [['label' => $label, 'from' => $x, 'to' => $y]]];
        }
        foreach (self::PARTS as $part => $title) {
            $by = fn (PlanPart $r) => $r instanceof Goal ? $r->objective_id : ($r instanceof Measure ? $r->metric . ':' . $r->span : $r->key);
            $was = $this->a->$part->keyBy($by);
            $now = $this->b->$part->reject(fn ($r) => $r instanceof Point && $r->suggested)->keyBy($by);
            foreach ($was->keys()->merge($now->keys())->unique() as $key) {
                [$x, $y] = [$was[$key] ?? null, $now[$key] ?? null];
                $name = $this->name($part, $y ?? $x);
                $fields = $this->fields($part, $x, $y);
                if ($x !== null && $y !== null && $fields === []) continue;
                $rows[] = ['part' => $title, 'how' => $x === null ? 'added' : ($y === null ? 'removed' : 'changed'), 'name' => $name, 'fields' => $fields];
                if ($y === null && in_array($part, ['goals', 'measures'], true)) $eased[1][] = "حُذف «{$name}».";
                if ($x !== null && $y !== null && $this->sees($y)) foreach ($this->easier($x, $y, $name) as [$at, $text]) $eased[$at][] = $text;
            }
        }

        return ['eased' => array_merge(...$eased), 'rows' => $rows];
    }

    private function name(string $part, PlanPart $r): string
    {
        return match (true) {
            $r instanceof Point => PlanDesk::PLACES[$r->kind][$r->place],
            $r instanceof Goal => $this->names[$r->objective_id] ?? self::HIDDEN,
            $r instanceof Measure => $this->sees($r) ? PlanStanding::METRICS[$r->metric][0] ?? 'مؤشر مالي' : 'مؤشر مالي',
            $r instanceof Initiative => $r->name,
            default => self::PARTS[$part],
        };
    }

    /** أيقرأ هذا الحسابُ ما وراء السطر؟ */
    private function sees(PlanPart $r): bool
    {
        return $r instanceof Goal ? isset($this->names[$r->objective_id]) : (! $r instanceof Measure || $this->areas[PlanStanding::METRICS[$r->metric][1] ?? 'sales']);
    }

    /** ما يختلف من الحقول. وللمضاف والمحذوف كلُّ ما كُتب فيه @return list<array{label: string, from: ?string, to: ?string}> */
    private function fields(string $part, ?PlanPart $x, ?PlanPart $y): array
    {
        $out = [];
        $sees = $this->sees($y ?? $x);
        foreach (self::FIELDS[$part] as $f => $label) {
            if (! $sees && $part === 'goals' && $f !== 'why') continue;
            if ($f === 'name' && ($x === null || $y === null)) continue;
            [$from, $to] = [$x === null ? null : $this->value($x, $f), $y === null ? null : $this->value($y, $f)];
            if ($from === $to) continue;
            $mask = fn (?string $v) => $v === null || $sees || $part === 'goals' ? $v : '•••';
            $out[] = ['label' => $label, 'from' => $mask($from), 'to' => $mask($to)];
        }

        return $out;
    }

    /** @return list<array{0: int, 1: string}> */
    private function easier(PlanPart $x, PlanPart $y, string $name): array
    {
        if ($x instanceof Measure && $y instanceof Measure) {
            return $x->currency === $y->currency && BigDecimal::of($y->target)->isLessThan($x->target) ? [[0, "خُفّض هدفُ «{$name}» من {$this->value($x, 'target')} إلى {$this->value($y, 'target')}."]] : [];
        }
        if ($x instanceof Initiative && $y instanceof Initiative) return $x->due_on !== null && $y->due_on !== null && $y->due_on->gt($x->due_on) ? [[2, "أُجّل موعدُ «{$name}»."]] : [];
        if (! $x instanceof Goal || ! $y instanceof Goal) return [];
        [$was, $now] = [$this->shapes[$x->id], $this->shapes[$y->id]];
        $out = [];
        $new = array_column($now['krs'], null, 'id');
        foreach ($was['krs'] as $k) {
            if (! isset($new[$k['id']])) $out[] = [1, "حُذفت نتيجةٌ من «{$name}»."];
            elseif (GoalStanding::easier($k, $new[$k['id']])) $out[] = [0, "سُهّل هدفُ نتيجةٍ في «{$name}»."];
        }
        if ($was['due'] !== null && $now['due'] !== null && $now['due'] > $was['due'] && hub_field_mode($this->u, 'okrs', 'due') !== 'hide') $out[] = [2, "أُجّل موعدُ «{$name}»."];

        return $out;
    }

    private function value(PlanPart $row, string $f): ?string
    {
        if ($row instanceof Goal && $f !== 'why') return $this->shaped($this->shapes[$row->id], $f);
        if ($row instanceof Point && $f === 'place') return PlanDesk::PLACES[$row->kind][$row->place];
        if ($row instanceof Measure && $f === 'span') return PlanStanding::SPANS[$row->span] ?? $row->span;
        if ($row instanceof Initiative && $f === 'goals') return implode('، ', array_intersect_key($this->keys, array_flip((array) $row->goals))) ?: null;
        if ($row instanceof Initiative && $f === 'budget') return $row->budget === null ? null : (PlanAccess::seesMoney($this->u) ? Money::group((string) PlanStanding::plain($row->budget)) . ' ' . (PlanDesk::CURRENCIES[$row->currency] ?? $row->currency) : '•••');

        return $this->say($f, $row->$f);
    }

    /** @param array<string, mixed> $was */
    private function shaped(array $was, string $f): ?string
    {
        $see = fn (string $m, string $field) => hub_field_mode($this->u, $m, $field) !== 'hide';
        if ($f !== 'krs') return $see('okrs', $f === 'from' ? 'start' : 'due') ? $was[$f] : null;
        if (! hub_can($this->u, 'krs', 'v') || ! $see('krs', 'targetValue') || ! $see('krs', 'title')) return null;
        [$start, $weight] = [$see('krs', 'startValue'), $see('krs', 'weight')];

        return implode("\n", array_map(fn ($k) => $k['title'] . ': ' . ($start ? ($k['start'] ?? '؟') . ' ← ' : '') . ($k['target'] ?? '؟') . ' ' . $k['unit'] . (! $weight || $k['weight'] === '1' ? '' : "، وزنها {$k['weight']}"), $was['krs'])) ?: null;
    }

    private function say(string $f, mixed $v): ?string
    {
        return match (true) {
            $v === null || $v === '' => null,
            in_array($f, ['person_id', 'owner_id'], true) => (string) ($this->people[$v] ?? '؟'),
            $f === 'target' => Money::group((string) PlanStanding::plain($v)),
            $f === 'currency' => PlanDesk::CURRENCIES[$v] ?? (string) $v,
            $v instanceof \DateTimeInterface => $v->format('Y-m-d'),
            default => (string) $v,
        };
    }
}
