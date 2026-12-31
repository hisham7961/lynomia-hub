<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiRun;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Verify\Text;
use App\Support\Platform\BusinessDate;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * **متابعةُ العمل ونهايةُ اليوم والبحث** (E-017) — من الجولات والمهامّ وحدَها، بلا نداء نموذجٍ ولا جدولٍ ثانٍ.
 *
 * العددُ عددُ صفوف قائمته نفسِها، فلا يختلفان. وما كان مفتوحاً في يومٍ مضى لا يُحفظ، فلا يُقال.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Tower/{Tower,EndOfDay}.php وSearch/*
 */
final class Day
{
    /** القائمة ⇒ اسمُها. وما بعد `accepted` ليومٍ بعينه */
    public const LISTS = ['working' => 'بيدهم الآن', 'waits' => 'تنتظر إنساناً', 'late' => 'تأخرت عن موعدها', 'rounds' => 'دورات تبدأ غداً', 'due' => 'مهام تُستحق غداً',
        'accepted' => 'قُبلت', 'returned' => 'أُعيدت', 'failed' => 'تعذّرت وما زالت'];

    /** لا معنى لها إلا اليوم */
    public const NOW = ['working', 'waits', 'late', 'rounds', 'due'];

    /** أحدثُ ما يُبحث في عناوينه */
    public const SEARCHED = 1000;

    public static function read(mixed $day): string
    {
        $today = BusinessDate::today();
        if (! is_string($day) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return $today;

        return min($day, $today);
    }

    /**
     * @param  iterable<AiDeployment>  $seen  ما يراه القارئ
     * @return array{day:string, today:bool, lists:array<string, array{label:string, count:?int, why:?string, rows:list<array<string, mixed>>}>}
     */
    public static function of(User $u, iterable $seen, string $day): array
    {
        $by = collect($seen)->keyBy('id');
        $isToday = $day === BusinessDate::today();
        $from = BusinessDate::at($day, '00:00') ?? BusinessDate::now()->startOfDay();
        $tz = (string) config('app.timezone', 'UTC');
        $within = [$from->copy()->setTimezone($tz), $from->copy()->addDay()->setTimezone($tz)];
        $of = fn () => AiRun::query()->tap(fn ($q) => $q->whereIn('deployment_id', $by->keys()));

        $decided = $of()->tap(fn ($q) => $q->whereIn('state', ['accepted', 'returned'])->where('decided_at', '>=', $within[0])->where('decided_at', '<', $within[1]))->oldest('decided_at')->oldest('id')->get();
        $failed = $of()->tap(fn ($q) => $q->where('state', 'blocked')->where('updated_at', '>=', $within[0])->where('updated_at', '<', $within[1]))->oldest('updated_at')->oldest('id')->get();
        $open = $isToday ? $of()->tap(fn ($q) => $q->whereIn('state', AiRun::OPEN))->oldest('created_at')->oldest('id')->get() : new Collection;
        $tasks = Drafts::tasks($u, $decided->concat($failed)->concat($open)->pluck('task_id'));
        $rows = fn (Collection $runs): array => array_values($runs->map(fn (AiRun $r) => Board::row($u, $r, $by[$r->deployment_id], $tasks[$r->task_id] ?? null))->all());

        $lists = ['accepted' => $rows($decided->where('state', 'accepted')), 'returned' => $rows($decided->where('state', 'returned')), 'failed' => $rows($failed)];
        $why = [];
        if ($isToday) {
            $lists['working'] = $rows($open->whereIn('state', ['queued', 'running', 'held']));
            $lists['waits'] = $rows($open->whereIn('state', ['review', 'blocked']));
            // الموعدُ حقلٌ في المهمّة: من لا يراه لا يُقال له إنها تأخرت، ولا إنه لا متأخّر
            $noDue = match (true) {
                ! hub_can($u, 'tasks', 'v') => 'لا ترى المهام',
                hub_field_mode($u, 'tasks', 'due') === 'hide' => 'مواعيد المهام محجوبة عنك',
                $by->contains(fn (AiDeployment $d) => Board::hides($u, $d)) => 'مسؤول المهام محجوب عنك',
                default => null,
            };
            $when = fn (AiRun $r): ?string => ($t = $tasks[$r->task_id] ?? null) === null || Board::hides($u, $by[$r->deployment_id]) || blank($t->due) ? null : substr((string) $t->due, 0, 10);
            $tomorrow = BusinessDate::now()->addDay()->toDateString();
            $lists['late'] = $noDue !== null ? [] : $rows($open->filter(fn (AiRun $r) => ($d = $when($r)) !== null && $d < $day));
            $lists['due'] = $noDue !== null ? [] : $rows($open->filter(fn (AiRun $r) => $when($r) === $tomorrow));
            if ($noDue !== null) $why = ['late' => $noDue, 'due' => $noDue];
            $lists['rounds'] = self::rounds($by);
        }
        $out = [];
        foreach (self::LISTS as $k => $label) {
            if (isset($lists[$k])) $out[$k] = ['label' => $label, 'count' => isset($why[$k]) ? null : count($lists[$k]), 'why' => $why[$k] ?? null, 'rows' => $lists[$k]];
        }

        return ['day' => $day, 'today' => $isToday, 'lists' => $out];
    }

    /** من تبدأ دورتُه غداً بشروطه كما هي الآن @param Collection<string, AiDeployment> $by @return list<array<string, mixed>> */
    private static function rounds(Collection $by): array
    {
        $weekly = BusinessDate::now()->addDay()->dayOfWeek === CarbonInterface::SUNDAY;
        $due = $by->filter(fn (AiDeployment $d) => $d->state === 'active' && ($d->version?->cadence === 'daily' || ($weekly && $d->version?->cadence === 'weekly')));
        $busy = Runner::unfinishedRounds($due->keys()->all());
        $due = $due->reject(fn (AiDeployment $d) => isset($busy[$d->id]));
        $can = $due->isEmpty() ? [] : Judge::many($due->keys()->all(), Acts::OWN_ROUND);

        return array_values($due->filter(fn (AiDeployment $d) => $can[$d->id]->ok())->map(fn (AiDeployment $d) => ['run_id' => null, 'deployment_id' => $d->id, 'name' => $d->name, 'task_id' => null,
            'title' => Roles::get($d->role_key)['round'] ?? 'دورته', 'state' => 'round', 'state_label' => Staff::CADENCES[(string) $d->version?->cadence] ?? '', 'why' => null, 'at' => null])->all());
    }

    /**
     * بحثٌ فيمن يراهم وفي عناوين أعمالهم التي يراها.
     *
     * @param  iterable<AiDeployment>  $seen
     * @return array{q:string, people:list<array{id:string, name:string, role_label:string, company:string}>, work:list<array<string, mixed>>, older:bool}|null null: لا كلمةَ يُبحث عنها
     */
    public static function search(User $u, iterable $seen, mixed $q): ?array
    {
        $q = is_string($q) ? mb_substr(trim($q), 0, 80) : '';
        $words = array_values(array_filter(explode(' ', Text::loose($q)), 'filled'));
        if (mb_strlen($q) < 2 || $words === []) return null;
        $has = function (string ...$in) use ($words): bool {
            $in = Text::loose(implode(' ', $in));
            foreach ($words as $w) if (! str_contains($in, $w)) return false;

            return true;
        };
        $by = collect($seen)->keyBy('id');
        $people = array_values($by->filter(fn (AiDeployment $d) => $has($d->name, Roles::title($d->role_key), (string) $d->company?->name_ar, (string) $d->responsible?->name))
            ->map(fn (AiDeployment $d) => ['id' => $d->id, 'name' => $d->name, 'role_label' => Roles::title($d->role_key), 'company' => (string) ($d->company?->name_ar ?: $d->company?->name_en)])->all());

        // عنوانُ المهمّة لمن يراها ويرى مسؤولَها: لا يُبحث في غيره، ولا يُقال إن فيه شيئاً
        $open = $by->filter(fn (AiDeployment $d) => ! Board::hides($u, $d));
        $latest = AiRun::query()->tap(fn ($r) => $r->whereIn('deployment_id', $open->keys())->latest('created_at')->latest('id')->limit(self::SEARCHED + 1))->get();
        $older = $latest->count() > self::SEARCHED;
        $latest = $latest->take(self::SEARCHED)->unique('task_id');
        $tasks = array_filter(Drafts::tasks($u, $latest->pluck('task_id')), fn (Task $t) => ($title = Board::title($u, $t)) !== null && $has($title));

        return ['q' => $q, 'people' => $people, 'work' => array_values($latest->filter(fn (AiRun $r) => isset($tasks[$r->task_id]))->map(fn (AiRun $r) => Board::row($u, $r, $by[$r->deployment_id], $tasks[$r->task_id]))->all()), 'older' => $older];
    }
}
