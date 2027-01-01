<?php

namespace App\Support\Mobile;

use App\Models\LawRuleVersion;
use App\Models\LawSource;
use App\Models\LawSourceChange;
use App\Models\LegalEntity;
use App\Models\User;
use App\Support\Law\EntityScope;
use App\Support\Law\Rules\RuleWords;
use App\Support\Law\Rules\Verdicts;

/** ما يقرؤه الجوالُ من القواعد: الحكمُ على كيان، وما تغيّر من النصوص وينتظر من ينظر فيه. قراءةٌ فقط، ومن قارئ الويب نفسِه */
final class RuleShape
{
    /** @return array<string, mixed> */
    public static function verdicts(User $u, LegalEntity $e, string $day): array
    {
        $of = Verdicts::of($u, $e, $day);
        $out = [];
        foreach ($of['verdicts'] as $x) {
            $v = $x['version'];
            $out[] = ['rule' => (string) $v->rule?->ref(), 'version_id' => (string) $v->id, 'version' => (int) $v->no, 'title' => $v->title, 'statement' => $v->statement, 'answer' => $x['answer'], 'answer_label' => RuleWords::ANSWERS[$x['answer']],
                'says' => self::pairs($x['says']), 'missing' => self::pairs($x['missing']), 'unverified' => $x['unverified'], 'from' => $v->in_force_from?->toDateString(), 'until' => $v->until(), 'review' => $v->review_at === null ? null : $v->review_why,
                'sources' => array_map(fn (array $c) => ['title' => (string) $c['source']?->line(), 'article' => $c['article'], 'site' => self::site($c['source'])], $x['cites'])];
        }

        return ['id' => (string) $e->id, 'name' => EntityScope::name($u, $e), 'day' => $of['day'], 'country' => $of['country'], 'unknown' => $of['why'] === null ? null : Verdicts::WHY[$of['why']],
            'covers' => $of['coverage']?->statement, 'lacks' => $of['coverage']?->outcome['lacks'] ?? null, 'verdicts' => $out, 'questions' => array_map(fn (array $a) => ['rule' => $a['rule'], 'label' => $a['label']], $of['asks']), 'disclaimer' => RuleWords::DISCLAIMER];
    }

    /** @return array<string, mixed> */
    public static function changes(): array
    {
        $q = LawSourceChange::query()->where('done_at', null);
        $waiting = (clone $q)->count();
        $rows = $q->oldest('seen_at')->oldest('id')->limit(50)->get();
        $sources = LawSource::with('pack')->where(fn ($q) => $q->whereIn('id', $rows->pluck('source_id')->unique()->all()))->oldest('id')->get()->keyBy('id');
        $rules = LawRuleVersion::with('rule.pack')->where(fn ($q) => $q->whereIn('id', $rows->pluck('rules')->flatten()->filter()->unique()->values()->all()))->oldest('id')->get()->keyBy('id');
        $line = fn (array $l) => ['line' => $l[0], 'text' => $l[1]];

        return ['waiting' => $waiting, 'disclaimer' => RuleWords::DISCLAIMER, 'items' => $rows->map(fn ($c) => ['id' => (string) $c->id, 'source_id' => (string) $c->source_id, 'title' => (string) $sources->get($c->source_id)?->title, 'country' => $sources->get($c->source_id)?->pack?->country, 'site' => self::site($sources->get($c->source_id)),
            'kind' => $c->kind, 'kind_label' => LawSourceChange::KINDS[$c->kind] ?? '', 'seen_at' => $c->seen_at->toIso8601String(), 'since' => $c->since?->toIso8601String(), 'added' => array_map($line, $c->added ?? []), 'added_count' => $c->added_count, 'removed' => array_map($line, $c->removed ?? []), 'removed_count' => $c->removed_count,
            'rules' => array_values(array_filter(array_map(fn ($id) => ($v = $rules->get($id)) === null ? null : ['version_id' => (string) $id, 'version' => (int) $v->no, 'rule' => (string) $v->rule?->ref(), 'title' => $v->title, 'waits' => $v->review_at !== null], $c->rules ?? [])))])->values()->all()];
    }

    /** الموقعُ وحدَه: الهاتفُ لا يُعطى رابطاً */
    private static function site(?LawSource $s): ?string
    {
        return parse_url((string) $s?->url, PHP_URL_HOST) ?: null;
    }

    /** @param array<string, string> $x @return list<array{label: string, text: string}> */
    private static function pairs(array $x): array
    {
        return array_map(fn ($k, $v) => ['label' => (string) $k, 'text' => (string) $v], array_keys($x), array_values($x));
    }
}
