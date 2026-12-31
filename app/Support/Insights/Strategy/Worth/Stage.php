<?php

namespace App\Support\Insights\Strategy\Worth;

use App\Models\Strategy\Improvement;
use App\Models\Strategy\ImprovementValue;
use Carbon\CarbonImmutable;

/**
 * أين وصل التحسين، وأيامُ قياسه. يُحسب من سجله ومما قيل عن قيمته ولا يُكتب، فلا يتأخّر عنهما. والمتوقَّعُ لا يغيّر حالَه:
 * ما لم يُقَس لا يُقال إنه تحقّق.
 */
final class Stage
{
    /** بترتيب ما يُسأل عنه أولاً */
    public const NAMES = ['measured' => 'قيس وينتظر تصديقاً', 'moved' => 'صُدِّق ثم تغيّر رقمُ مصدره', 'unread' => 'انتهت أيامُه ولم يُقَس', 'running' => 'تمرُّ أيامُ قياسه', 'waiting' => 'ينتظر التنفيذ',
        'attested' => 'صُدِّقت قيمتُه', 'stopped' => 'توقّف ما عُلِّق به', 'dropped' => 'تُرك'];

    private function __construct(public readonly string $name, public readonly Work $work, public readonly ?string $doneOn, public readonly ?string $from, public readonly ?string $to, public readonly ?string $why,
        public readonly ?ImprovementValue $expected, public readonly ?ImprovementValue $measured, public readonly ?ImprovementValue $attested)
    {
    }

    public static function of(Improvement $i): self
    {
        return self::many([$i])[$i->id];
    }

    /** @param iterable<Improvement> $all @return array<string, self> بمعرّف التحسين */
    public static function many(iterable $all): array
    {
        $ids = $values = $out = [];
        foreach ($all as $i) $ids[$i->module][$i->record_id] = $i->record_id;
        $work = Work::many(array_map(array_values(...), $ids));
        $q = ImprovementValue::query();
        $q->whereNull('ended_at')->whereIn('improvement_id', collect($all)->pluck('id')->all())->orderBy('id');
        foreach ($q->get() as $v) $values[$v->improvement_id][$v->kind] = $v;
        foreach ($all as $i) {
            $v = $values[$i->id] ?? [];
            $w = $work["{$i->module}:{$i->record_id}"];
            [$name, $done, $from, $to, $why] = self::place($i, $w, $v['measured'] ?? null, $v['attested'] ?? null);
            $out[$i->id] = new self($name, $w, $done, $from, $to, $why, $v['expected'] ?? null, $v['measured'] ?? null, $v['attested'] ?? null);
        }

        return $out;
    }

    /** @return array{0: string, 1: ?string, 2: ?string, 3: ?string, 4: ?string} الحال، ويومُ التنفيذ، وأوّلُ أيام القياس وآخرُها، ولماذا */
    private static function place(Improvement $i, Work $w, ?ImprovementValue $measured, ?ImprovementValue $attested): array
    {
        if ($i->state === 'dropped') return ['dropped', $w->doneOn, null, null, $i->dropped_why];
        if ($measured !== null) {
            // ما قيس بقي بأيامه، ولو أُعيد فتحُ السجل بعده
            $g = (array) $measured->ground;
            $same = $attested !== null && (int) ($attested->ground['value'] ?? 0) === $measured->id;

            return [! $same ? 'measured' : ($measured->moved_at !== null ? 'moved' : 'attested'), $g['done'], $g['after']['from'], $g['after']['to'], null];
        }
        if ($w->state !== 'done') return [in_array($w->state, ['waiting', 'begun'], true) ? 'waiting' : 'stopped', null, null, null, $w->said()];
        if ($w->doneOn === null) return ['unread', null, null, null, $w->said() . ' ولا يُعرف في أيِّ يوم، فلا تُحسب أيامُ قياسها'];
        if ($w->doneOn < $i->base_to->toDateString()) return ['unread', $w->doneOn, null, null, "يومُ التنفيذ المكتوب ({$w->doneOn}) قبل خطِّ الأساس ({$i->base_to->toDateString()})، فلا قبلَ ولا بعد"];
        $day = CarbonImmutable::parse($w->doneOn);
        $to = $day->addDays($i->days)->toDateString();

        return [$to < today()->toDateString() ? 'unread' : 'running', $w->doneOn, $day->addDay()->toDateString(), $to, null];
    }
}
