<?php

namespace App\Support\Insights\Strategy\Worth;

use App\Models\Strategy\Improvement;
use App\Models\Strategy\ImprovementValue;
use App\Models\User;
use App\Support\Insights\Strategy\PlanPrint;
use App\Support\Insights\Strategy\SectionAccess;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/**
 * التحسيناتُ كما يراها هذا القارئ: ما ننتظره في عمودٍ وما تحقّق في عمود، ولا يُجمعان ولا يُجمع مقياسٌ إلى مقياس. وما
 * لم يُقَس يُقال إنه غيرُ معلوم، ولا يُكتب صفراً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Value/{ImprovementTold,Ledger}.php
 */
final class WorthBook
{
    /** ما يُعرض مما انتهى أمرُه، وما بعده يُقال عددُه. وما يحتاج عملاً يُعرض كلُّه */
    private const MOST = 100;

    /** سجلاتٌ تُعرض للاختيار من كلِّ نوع: أحدثُها. وما عداها يُختار من صفحته */
    public const OFFERED = 100;

    /** تغييراتٌ أخرى تُعرض بجانب ما قيس */
    private const MEANWHILE = 10;

    private const ENDED = ['attested', 'stopped', 'dropped'];

    /** متى يُكتب ما تعلّمناه؟ وما صُدِّق ثم تغيّر مصدرُه صُدِّق */
    public const LEARNS = [...self::ENDED, 'moved'];

    public static function one(User $u, string $id): Improvement
    {
        $i = Improvement::query()->find($id);
        if ($i === null || ! self::sees($u, $i)) abort(404);

        return $i;
    }

    /** يراه من يقرأ القسمَ في شركته، والسجلَّ الذي عُلِّق به وحالَه */
    public static function sees(User $u, Improvement $i): bool
    {
        return SectionAccess::mayRead(SectionAccess::VALUE, $u, $i->company_id) && Work::seen($u, [$i->module => [$i->record_id]])["{$i->module}:{$i->record_id}"];
    }

    /** والأرقامُ لمن يقرأ مقياسَه. مقياسٌ حُذف لا يُعرف من كان يقرؤه، فيبقى للمالك */
    public static function seesNumbers(User $u, Improvement $i): bool
    {
        return Gauge::find($i->gauge, $i->company_id)?->seenBy($u) ?? hub_is_owner($u);
    }

    /** @return array{groups: array<string, list<array<string, mixed>>>, counts: array<string, int>, more: int} بحالها، بترتيب ما يُسأل عنه أولاً */
    public static function all(User $u, string $companyId): array
    {
        $out = ['groups' => [], 'counts' => [], 'more' => 0];
        if (! SectionAccess::mayRead(SectionAccess::VALUE, $u, $companyId)) return $out;
        $q = Improvement::query()->where('company_id', $companyId);
        $q->orderByDesc('created_at')->orderBy('id');
        $all = $q->get();
        $seen = Work::seen($u, self::records($all));
        $all = $all->filter(fn (Improvement $i) => $seen["{$i->module}:{$i->record_id}"])->values();
        $stages = Stage::many($all);
        foreach (array_keys(Stage::NAMES) as $name) {
            $some = $all->filter(fn (Improvement $i) => $stages[$i->id]->name === $name)->values();
            if ($some->isEmpty()) continue;
            $out['counts'][$name] = $some->count();
            $out['groups'][$name] = in_array($name, self::ENDED, true) ? $some->take(self::MOST)->all() : $some->all();
            $out['more'] += $some->count() - count($out['groups'][$name]);
        }
        $rows = self::rows($u, $companyId, array_merge(...array_values($out['groups'])), $stages);
        $out['groups'] = array_map(fn (array $g) => array_map(fn (Improvement $i) => $rows[$i->id], $g), $out['groups']);

        return $out;
    }

    /** @return array<string, mixed> */
    public static function page(User $u, Improvement $i): array
    {
        $s = Stage::of($i);
        $row = self::rows($u, $i->company_id, [$i], [$i->id => $s])[$i->id];
        $q = ImprovementValue::query()->where('improvement_id', $i->id);
        $q->orderByDesc('id');
        $values = $q->get();
        $people = User::withTrashed()->whereIn('id', [$i->created_by, $i->dropped_by, $i->lesson_by, ...$values->pluck('written_by')->filter()->all()])->pluck('name', 'id')->all();
        $by = fn (?string $id) => $id === null ? null : ($people[$id] ?? 'حسابٌ لم يعد قائماً');
        $see = $row['numbers'];
        $told = [];
        foreach (['expected', 'measured', 'attested'] as $kind) {
            $told[$kind] = $see ? $values->where('kind', $kind)->values()->map(fn (ImprovementValue $v) => self::told($i, $v, $by($v->written_by)))->all() : [];
        }

        return $row + ['base' => $see ? ['said' => Words::value($i->base, $i->unit), 'from' => $i->base_from?->toDateString(), 'to' => $i->base_to->toDateString()] : null,
            'lesson' => $see && filled($i->lesson) ? ['said' => $i->lesson, 'by' => $by($i->lesson_by), 'on' => $i->lesson_on?->toDateString()] : null, 'may_learn' => $see && in_array($s->name, self::LEARNS, true),
            'by' => $by($i->created_by), 'on' => $i->created_at?->toDateString(), 'begun' => $s->work->state !== 'waiting', 'values' => $told,
            'blocked' => $s->name === 'unread' ? WorthWatch::blocked($i, $s) : null, 'near' => $s->from === null || ! $see ? [] : self::near($u, $i, $s),
            'most' => $row['amounts']['measured'] ?? null, 'seen' => $s->measured === null ? null : self::sum($i, $s), 'bar' => WorthDesk::bar($u, $i)] + self::meanwhile($u, $i, $s);
    }

    /** في صفحة السجل: ما يُقاس به أثرُه، ورابطُ قياسه إن لم يبدأ. null لمن لا يقرأ القسمَ في شركته أو حالَ السجل @return array{improvements: list<array{url: string, name: string, stage: string}>, add: ?string}|null */
    public static function onRecord(?User $u, string $module, Model $row): ?array
    {
        if ($u === null || hub_field_mode($u, $module, 'status') === 'hide') return null;
        $company = $row->getAttribute('company_id');
        $open = SectionAccess::companyIds(SectionAccess::VALUE, $u, $company === null ? null : [(string) $company]);
        if ($open === []) return null;
        $q = Improvement::query()->where('module', $module)->where('record_id', $row->getKey());
        $q->whereIn('company_id', $open)->orderBy('created_at')->orderBy('id');
        $all = $q->get();
        $stages = Stage::many($all);
        $may = Work::waits($module, $row->getAttribute('status')) && SectionAccess::mayWrite(SectionAccess::VALUE, $u, $open[0]);

        return ['improvements' => array_values($all->map(fn (Improvement $i) => ['url' => WorthDesk::link($i), 'name' => $i->name, 'stage' => Stage::NAMES[$stages[$i->id]->name]])->all()),
            'add' => $may ? route('value.index', ['company' => $open[0], 'on' => "{$module}:{$row->getKey()}"], false) . '#add' : null];
    }

    /** ما يُعلَّق به تحسين: سجلاتٌ لم تبدأ يقرؤها الكاتب، ومقاييسُ يقرؤها على الشركة كلِّها @return array{records: array<string, array<string, string>>, cut: bool, gauges: array<string, array<string, Gauge>>} */
    public static function choices(User $u, string $companyId, string $module = '', string $record = ''): array
    {
        $records = [];
        $cut = false;
        foreach (Work::KINDS as $m => $kind) {
            if (hub_field_mode($u, $m, 'status') === 'hide' || hub_field_mode($u, $m, 'title') === 'hide' || ($q = Work::open($u, $m, $companyId)) === null) continue;
            $one = $m === $module && WorthDesk::mayHang($u, $m, $record, $companyId) ? Work::names($u, [$m => [$record]])["{$m}:{$record}"] : null;
            $q->where(fn ($w) => $w->whereNull('status')->orWhereNotIn('status', [...$kind['done'], ...$kind['begun'], ...$kind['off']]));
            $last = $q->orderByDesc('created_at')->orderBy('id')->limit(self::OFFERED + 1)->pluck('title', 'id')->map('strval')->all();
            $cut = $cut || count($last) > self::OFFERED;
            $some = ($one === null ? [] : [$record => $one]) + array_slice($last, 0, self::OFFERED, true);
            if ($some) $records[$m] = $some;
        }

        return ['records' => $records, 'cut' => $cut, 'gauges' => Gauge::offers($u, $companyId)];
    }

    /** آخرُ ما تعلّمته هذه الشركة، ممّا يقرأ هذا الحسابُ سجلَّه ومقياسَه @return list<array{id: string, name: string, said: string}> */
    public static function lessons(User $u, string $companyId, int $most = 5): array
    {
        $q = Improvement::query()->where('company_id', $companyId);
        $q->whereNotNull('lesson')->orderByDesc('lesson_on')->orderByDesc('id')->limit(50);
        $all = $q->get();
        $seen = Work::seen($u, self::records($all));

        return array_values($all->filter(fn (Improvement $i) => $seen["{$i->module}:{$i->record_id}"] && self::seesNumbers($u, $i))->take($most)->map(fn (Improvement $i) => ['id' => $i->id, 'name' => $i->name, 'said' => (string) $i->lesson])->all());
    }

    /** بصمةُ ما كان أمام من صدّق. تتغيّر إن قيس من جديد أو تغيّر رقمُ المصدر */
    public static function sum(Improvement $i, Stage $s): string
    {
        return hash('sha256', PlanPrint::json([$i->id, $i->gauge_print, $s->measured?->id, $s->measured?->amount, $s->measured?->ground, $s->measured?->moved_to, $s->expected?->id]));
    }

    /** @param iterable<Improvement> $all @return array<string, list<string>> سجلاتُها بوحداتها */
    private static function records(iterable $all): array
    {
        $out = [];
        foreach ($all as $i) $out[$i->module][$i->record_id] = $i->record_id;

        return array_map(array_values(...), $out);
    }

    /** @param list<Improvement> $all @param array<string, Stage> $stages @return array<string, array<string, mixed>> */
    private static function rows(User $u, string $companyId, array $all, array $stages): array
    {
        $gauges = Gauge::many(array_unique(array_map(fn (Improvement $i) => $i->gauge, $all)), $companyId);
        $open = Gauge::seen($u, $gauges);
        $names = Work::names($u, self::records($all));
        $by = array_map(fn (Improvement $i) => $i->state === 'dropped' ? $i->dropped_by : $stages[$i->id]->attested?->written_by, $all);
        $people = User::withTrashed()->whereIn('id', array_filter($by))->pluck('name', 'id')->all();
        // ما قيس وينتظر تصديقاً: أيصدّقه هذا القارئ؟ كما في `WorthDesk::bar`، مقروءاً مرةً لها كلِّها
        $asked = hub_flag($u, 'approve') && SectionAccess::mayWrite(SectionAccess::VALUE, $u, $companyId) ? array_values(array_filter($all, fn (Improvement $i) => $stages[$i->id]->name === 'measured')) : [];
        $hands = hub_is_owner($u) ? [] : WorthDesk::handsOf($asked);
        $asked = array_flip(array_map(fn (Improvement $i) => $i->id, $asked));
        $out = [];
        foreach ($all as $n => $i) {
            $s = $stages[$i->id];
            $see = $open[$i->gauge] ?? hub_is_owner($u);
            $say = fn (?ImprovementValue $v) => $v === null || ! $see ? null : Words::change($v->amount, $i->unit);
            $kind = Work::KINDS[$i->module]['label'];
            $out[$i->id] = ['id' => $i->id, 'company_id' => $i->company_id, 'name' => $i->name, 'stage' => $s->name, 'stage_label' => Stage::NAMES[$s->name], 'said' => self::said($i, $s, $people[$by[$n] ?? ''] ?? 'حسابٌ لم يعد قائماً', $see),
                'module' => $i->module, 'record_id' => $i->record_id, 'kind' => $kind, 'record' => $names["{$i->module}:{$i->record_id}"], 'record_url' => $s->work->state === 'gone' ? null : route('m.show', [$i->module, $i->record_id]),
                'numbers' => $see, 'gauge' => $see ? $i->gauge_name : null, 'gauge_key' => $see ? $i->gauge : null, 'days' => $i->days, 'done_on' => $s->doneOn, 'from' => $s->from, 'to' => $s->to,
                'expected' => $say($s->expected), 'measured' => $say($s->measured), 'attested' => $say($s->attested), 'unit' => $see ? $i->unit : null, 'amounts' => $see ? array_map(Words::plain(...), array_filter(['expected' => $s->expected?->amount, 'measured' => $s->measured?->amount, 'attested' => $s->attested?->amount], fn (?string $a) => $a !== null)) : [], 'yours' => $see && isset($asked[$i->id]) && ! in_array((string) $u->id, $hands[$i->id] ?? [], true)];
        }

        return $out;
    }

    /** حالُه في جملة. وسببُ تركه نصٌّ قد يذكر الرقم، فلمن يقرأ المقياسَ وحدَه */
    private static function said(Improvement $i, Stage $s, string $by, bool $see): string
    {
        return match ($s->name) {
            'measured' => "انتهت أيامُ قياسه في {$s->to}.",
            'moved' => 'تغيّر رقمُ مصدره في ' . $s->measured?->moved_at?->toDateString() . '. ما صُدِّق باقٍ كما كُتب.',
            'unread' => $s->why === null ? "انتهت أيامُه في {$s->to} ولم يُقرأ مقياسُه بعد." : $s->why . '.',
            'running' => "نُفِّذ في {$s->doneOn}، ويُقاس بعد {$s->to}.",
            'attested' => "صدّق قيمتَه {$by} في " . $s->attested?->created_at?->toDateString() . '.',
            'dropped' => "تركه {$by} في " . $i->dropped_on?->toDateString() . ($see ? ": {$i->dropped_why}" : '.'),
            default => $s->why . '.',
        };
    }

    /** @return array<string, mixed> نسخةٌ مما قيل عن قيمته */
    private static function told(Improvement $i, ImprovementValue $v, ?string $by): array
    {
        $g = (array) $v->ground;
        $out = ['id' => $v->id, 'version' => $v->version, 'said' => Words::change($v->amount, $i->unit), 'on' => $v->created_at?->toDateString(), 'by' => $by, 'note' => $v->note, 'current' => $v->ended_at === null];
        if ($v->kind === 'measured') $out += ['before' => Words::value((string) $g['before']['value'], $i->unit), 'after' => Words::value((string) $g['after']['value'], $i->unit), 'from' => $g['after']['from'], 'to' => $g['after']['to'], 'was_from' => $g['before']['from'], 'was_to' => $g['before']['to'],
            'notes' => $g['notes'], 'moved_to' => $v->moved_to === null ? null : Words::change($v->moved_to, $i->unit), 'moved_on' => $v->moved_at?->toDateString()];
        if ($v->kind === 'attested') $out += ['beside' => $v->beside, 'cost' => $v->cost === null ? null : Words::value($v->cost, $v->cost_currency)] + self::outcome($i, $v);

        return $out;
    }

    /** الحكمُ بعد الكلفة إن عُرفت بعملة المقياس نفسِها. وما لا تُعرف كلفتُه لا يُقال إنه ربح @return array{outcome: string, net: ?string} */
    private static function outcome(Improvement $i, ImprovementValue $v): array
    {
        $same = $v->cost !== null && WorthDesk::sameMoney($i->unit, $v->cost_currency);
        $net = BigDecimal::of($v->amount)->minus($same ? (string) $v->cost : '0');

        return ['outcome' => $net->isZero() ? 'nothing' : ($net->isNegative() ? 'lost' : 'won'), 'net' => $same ? Words::change((string) $net, $i->unit) : null];
    }

    /** تحسيناتٌ يقيسها المقياسُ نفسُه في أيامٍ مشتركة: التغيُّرُ الواحد قد يُنسب إلى أكثرَ من واحد @return list<array{name: ?string, id: ?string, from: string, to: string}> */
    private static function near(User $u, Improvement $i, Stage $s): array
    {
        $q = Improvement::query()->where('company_id', $i->company_id)->where('gauge', $i->gauge)->where('state', 'open')->where('id', '!=', $i->id);
        $q->orderBy('created_at')->orderBy('id');
        $all = $q->get();
        $seen = Work::seen($u, self::records($all));
        $out = [];
        foreach (Stage::many($all) as $id => $o) {
            if ($o->from === null || $o->to === null || $o->from > $s->to || $s->from > $o->to) continue;
            $its = $all->firstWhere('id', $id);
            $may = $its !== null && $seen["{$its->module}:{$its->record_id}"];
            $out[] = ['name' => $may ? $its->name : null, 'id' => $may ? $id : null, 'from' => $o->from, 'to' => $o->to];
        }

        return $out;
    }

    /** تغييراتٌ نُفِّذت في أيام القياس نفسِها، مما يقرؤه هذا الحساب @return array{meanwhile: list<array{name: string, url: string, on: string}>, meanwhile_more: int} */
    private static function meanwhile(User $u, Improvement $i, Stage $s): array
    {
        $none = ['meanwhile' => [], 'meanwhile_more' => 0];
        if ($s->from === null || hub_field_mode($u, 'changes', 'title') === 'hide' || hub_field_mode($u, 'changes', 'status') === 'hide' || ($q = Work::open($u, 'changes', $i->company_id)) === null) return $none;
        $q->whereIn('status', Work::KINDS['changes']['done'])->where('id', '!=', $i->record_id)->where('done_at', '>=', $s->from . ' 00:00:00')->where('done_at', '<=', $s->to . ' 23:59:59');
        $total = (clone $q)->count();
        $rows = $q->orderBy('done_at')->orderBy('id')->limit(self::MEANWHILE)->get(['id', 'title', 'done_at'])->map(fn ($c) => ['name' => (string) $c->title, 'url' => route('m.show', ['changes', $c->id]), 'on' => substr((string) $c->done_at, 0, 10)])->all();

        return ['meanwhile' => $rows, 'meanwhile_more' => $total - count($rows)];
    }
}
