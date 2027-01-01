<?php

namespace App\Support\Law\Rules;

use App\Models\LawPack;
use App\Models\LawQualified;
use App\Models\LawRule;
use App\Models\LawRuleVersion;
use App\Models\LawSource;
use App\Models\User;
use App\Support\Law\Sources\SourceMarks;
use App\Support\Law\Sources\SourceWatch;
use App\Support\Law\Countries;
use Illuminate\Support\Collection;

/** ما يُقرأ في صفحات القواعد */
final class RulePage
{
    /** @return array<string, mixed> */
    public static function packs(User $u): array
    {
        $day = today()->toDateString();
        $packs = LawPack::orderBy('country')->get();
        $rules = LawRule::orderBy('id')->get(['id', 'pack_id', 'kind'])->keyBy('id');
        $of = LawRuleVersion::whereIn('state', ['draft', 'signed', 'active'])->orderBy('id')->get(['id', 'rule_id', 'state', 'in_force_from', 'in_force_to', 'capped_to', 'review_at'])->groupBy(fn (LawRuleVersion $v) => $rules->get($v->rule_id)?->pack_id);
        $rows = [];
        foreach ($packs as $p) {
            $all = $of->get($p->id, collect());
            $now = $all->filter(fn (LawRuleVersion $v) => $v->isInForce($day));
            $is = fn (LawRuleVersion $v) => $rules->get($v->rule_id)?->kind === RuleKinds::COVERAGE;
            $rows[] = ['pack' => $p, 'name' => Countries::name($p->country), 'open' => $now->contains($is), 'rules' => $now->reject($is)->count(), 'signed' => $all->where('state', 'signed')->count(), 'review' => $now->whereNotNull('review_at')->count()];
        }

        return ['rows' => $rows, 'countries' => array_diff_key(Countries::NAMES, $packs->keyBy('country')->all())];
    }

    /** @return array<string, mixed> */
    public static function pack(LawPack $p): array
    {
        $rules = LawRule::where('pack_id', $p->id)->with(['versions' => fn ($q) => $q->orderByDesc('no')])->orderBy('no')->get()->each(fn (LawRule $r) => $r->setRelation('pack', $p));
        $sources = LawSource::where('pack_id', $p->id)->orderBy('title')->orderBy('id')->get();
        $cited = [];
        foreach ($rules as $r) foreach ($r->versions as $v) if (in_array($v->state, ['signed', 'active'], true)) foreach ((array) $v->cites as $c) $cited[$c['source']][$r->id] = true;

        $changes = SourceWatch::changes($p->id);
        $watches = SourceWatch::all($sources->pluck('id')->all());
        $names = self::names([...$changes->pluck('done_by')->all(), ...$watches->flatMap(fn ($w) => array_column((array) $w->skips, 'by'))->all()]);
        $hit = LawRuleVersion::with('rule.pack')->whereIn('id', $changes->pluck('rules')->flatten()->filter()->unique()->values()->all())->orderBy('id')->get()->keyBy('id');

        return ['citing' => $changes->pluck('source_id')->unique()->mapWithKeys(fn ($id) => [$id => $rules->filter(fn (LawRule $r) => $r->versions->contains(fn (LawRuleVersion $v) => in_array($v->state, ['draft', 'signed', 'active'], true) && in_array($id, array_column((array) $v->cites, 'source'), true)))->count()])->all(), 'moves' => SourceMarks::moves($sources->pluck('id')->all()), 'watches' => $watches, 'held' => SourceWatch::held(), 'changes' => $changes, 'done' => $names, 'hit' => $hit, 'p' => $p, 'name' => Countries::name($p->country), 'rules' => $rules->reject(fn (LawRule $r) => $r->kind === RuleKinds::COVERAGE), 'coverage' => $rules->first(fn (LawRule $r) => $r->kind === RuleKinds::COVERAGE), 'sources' => $sources, 'cited' => array_map('count', $cited), 'day' => today()->toDateString()];
    }

    /** @return array<string, mixed> */
    public static function version(User $u, LawRuleVersion $v): array
    {
        $p = $v->rule()->firstOrFail()->pack()->firstOrFail();
        $sources = RuleDesk::sources($p);
        $names = self::names([$v->created_by, $v->signed_by, $v->approved_by, $v->ended_by, ...(array) $v->hands]);
        $writes = RuleScope::writes($u);
        $approves = RuleScope::approves($u);
        $open = in_array($v->state, ['draft', 'signed'], true);

        return ['v' => $v, 'p' => $p, 'country' => Countries::name($p->country), 'inputs' => RuleInputs::of($v), 'sources' => $sources, 'names' => $names, 'tried' => RuleDesk::tried($v), 'lacks' => $open ? RuleDesk::lacks($v) : [],
            'follows' => $open ? RuleDesk::follows($v) : [], 'seen' => RuleDesk::seen($v), 'others' => LawRuleVersion::where('rule_id', $v->rule_id)->whereKeyNot($v->id)->orderByDesc('no')->get(),
            'may' => ['write' => $writes && $open, 'next' => $writes && ! $open && ! LawRuleVersion::where('rule_id', $v->rule_id)->whereIn('state', ['draft', 'signed'])->exists(), 'return' => $v->state === 'signed' && ($writes || $approves),
                'withdraw' => $v->state === 'active' && ($approves || RuleScope::qualification($u, $p->country) !== null), 'keep' => $v->state === 'active' && $v->review_at !== null && RuleScope::qualification($u, $p->country) !== null],
            'stopped' => $open ? SourceWatch::stopped(array_column((array) $v->cites, 'source')) : [],
            'marked' => $marked = SourceMarks::since($v)['marked'], 'unread' => $v->state === 'signed' ? $sources->only(array_keys(array_filter((array) $v->signed_texts, fn ($d) => $d === null)))->pluck('title')->all() : [],
            'unsignable' => $v->state === 'draft' ? RuleDesk::unsignable($u, $v) : null, 'unapprovable' => $v->state === 'signed' ? RuleDesk::unapprovable($u, $v, SourceMarks::confirms($marked)) : null];
    }

    /** @return array<string, mixed> */
    public static function form(LawRuleVersion $v): array
    {
        return ['v' => $v, 'kind' => (string) $v->rule?->kind, 'rows' => RuleForm::rows($v), 'inputs' => RuleInputs::all(), 'sources' => RuleDesk::sources($v->rule()->firstOrFail()->pack()->firstOrFail())];
    }

    /** @return array<string, mixed> */
    public static function people(User $u): array
    {
        $rows = LawQualified::orderByRaw('case when revoked_at is null then 0 else 1 end')->orderBy('country')->orderBy('starts_on')->orderBy('id')->get();

        return ['rows' => $rows, 'names' => self::names($rows->flatMap(fn (LawQualified $q) => [$q->user_id, $q->recorded_by, $q->revoked_by])->all()), 'candidates' => RuleScope::approves($u) ? QualifiedDesk::candidates($u) : collect(), 'countries' => Countries::NAMES];
    }

    /** @param array<array-key, ?string> $ids @return Collection<string, string> */
    public static function names(array $ids): Collection
    {
        return User::withTrashed()->whereIn('id', array_values(array_unique(array_filter($ids))))->orderBy('id')->pluck('name', 'id')->toBase();
    }
}
