<?php

namespace App\Support\Insights\Strategy\Entry;

use App\Models\Strategy\Market;
use App\Models\Strategy\MarketFact;

/**
 * أين يقف كلُّ سؤالٍ من أسئلة السوق اليوم. الافتراضُ يقوم حيث لم يعدّ أحد، ومصدران يختلفان في الشيء نفسِه للعام نفسِه
 * يبقيان معاً حتى يسحب إنسانٌ أحدَهما، والمصدرُ الذي كتب رقماً بعد رقمٍ صحّح نفسَه. وما جاوز عمرَه عاد ممّا لا نعرفه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Markets/MarketFacts.php
 */
final class Facts
{
    /** من الأقلّ علماً: السؤالُ الذي له أكثرُ من سطرٍ يأخذ أقلَّها */
    public const STATES = ['differs' => 'مصدران يختلفان', 'old' => 'عرفناه وقدُم', 'unknown' => 'لا نعرفه', 'assumed' => 'نفترضه', 'known' => 'نعرفه'];

    /** عمرُ ما يُعرف عن سوقٍ بالأيام */
    public static function maxAge(): int
    {
        return max(30, min(1095, (int) setting('strategy.market_days', 365)));
    }

    /** في أيِّ قسمٍ من الورقة يقع السؤال @return 'unknown'|'assumed'|'known' */
    public static function part(string $state): string
    {
        return $state === 'known' || $state === 'assumed' ? $state : 'unknown';
    }

    /**
     * @param  list<string>  $marketIds
     * @return array<string, array<string, array{state: string, lines: list<array{state: string, facts: list<MarketFact>}>}>> السوقُ ⇒ السؤالُ ⇒ حالُه
     */
    public static function standing(array $marketIds): array
    {
        $q = MarketFact::query();
        $q->whereNull('withdrawn_at')->whereIn('market_id', $marketIds)->orderByDesc('seen_on')->orderByDesc('id');
        $by = $out = [];
        foreach ($q->get() as $f) $by[$f->market_id][$f->question][] = $f;
        $limit = today()->subDays(self::maxAge())->toDateString();
        foreach ($marketIds as $m) foreach (array_keys(Questions::ALL) as $k) $out[$m][$k] = self::of($k, $by[$m][$k] ?? [], $limit);

        return $out;
    }

    /** كم سؤالاً نعرف وكم نفترض وكم لا نعرف @param array<string, array{state: string}> $one @return array{known: int, assumed: int, unknown: int} */
    public static function tally(array $one): array
    {
        $n = ['known' => 0, 'assumed' => 0, 'unknown' => 0];
        foreach ($one as $s) $n[self::part($s['state'])]++;

        return $n;
    }

    /**
     * ما يُحفظ مع الورقة: تعريفُ السوق، وحالُ كلِّ سؤالٍ وأرقامُ ما قام عليه
     *
     * @param  array<string, array{state: string, lines: list<array{state: string, facts: list<MarketFact>}>}>  $one
     * @return list<array{q: string, state: string, ids: list<int>}>
     */
    public static function pins(Market $m, array $one): array
    {
        $out = [['q' => 'market', 'state' => sha1(implode('|', [$m->name, $m->country, $m->about, $m->buyers])), 'ids' => []]];
        foreach ($one as $q => $s) {
            $ids = [];
            foreach ($s['lines'] as $l) foreach ($l['facts'] as $f) $ids[] = $f->id;
            sort($ids);
            $out[] = ['q' => $q, 'state' => $s['state'], 'ids' => $ids];
        }

        return $out;
    }

    /** ما الذي تغيّر بين ما حُفظ وما هو الآن؟ @param list<array{q: string, state: string, ids: list<int>}> $then @param list<array{q: string, state: string, ids: list<int>}> $now @return list<string> مفاتيحُ الأسئلة */
    public static function moved(array $then, array $now): array
    {
        $flat = fn (array $all) => array_map(fn ($p) => $p['state'] . ':' . implode(',', $p['ids']), array_column($all, null, 'q'));
        [$a, $b] = [$flat($then), $flat($now)];

        return array_values(array_filter(array_unique([...array_keys($b), ...array_keys($a)]), fn ($q) => ($a[$q] ?? null) !== ($b[$q] ?? null)));
    }

    /** @param list<MarketFact> $facts الأحدثُ أولاً @return array{state: string, lines: list<array{state: string, facts: list<MarketFact>}>} */
    private static function of(string $q, array $facts, string $limit): array
    {
        $text = Questions::isText($q);
        $of = [];
        foreach ($facts as $f) $of[$text ? ($f->kind === 'assumed' ? 'assumed' : 'said') : 'n ' . mb_strtolower(hub_ar_norm($f->counts))][] = $f;
        $lines = array_map(fn (array $g) => $text ? self::texts($g, $limit) : self::numbers($g, $limit), array_values($of));
        $states = array_column($lines, 'state');
        $state = 'unknown';
        foreach ($states === [] ? [] : array_keys(self::STATES) as $s) {
            if (! in_array($s, $states, true)) continue;
            $state = $s;
            break;
        }

        return ['state' => $state, 'lines' => $lines];
    }

    /** @param non-empty-list<MarketFact> $g @return array{state: string, facts: list<MarketFact>} */
    private static function texts(array $g, string $limit): array
    {
        if ($g[0]->kind === 'assumed') return ['state' => 'assumed', 'facts' => $g];
        $fresh = array_values(array_filter($g, fn (MarketFact $f) => $f->seen_on->toDateString() >= $limit));

        return $fresh === [] ? ['state' => 'old', 'facts' => [$g[0]]] : ['state' => 'known', 'facts' => $fresh];
    }

    /** @param non-empty-list<MarketFact> $g ما يعدّ الشيءَ نفسَه @return array{state: string, facts: list<MarketFact>} */
    private static function numbers(array $g, string $limit): array
    {
        $said = array_values(array_filter($g, fn (MarketFact $f) => $f->kind !== 'assumed'));
        if ($said === []) return ['state' => 'assumed', 'facts' => [$g[0]]];
        $year = max(array_map(self::year(...), $said));
        $last = [];
        foreach ($said as $f) if (self::year($f) === $year) $last[mb_strtolower(hub_ar_norm($f->source))] ??= $f;
        $differ = [];
        foreach ($last as $f) $differ["{$f->value}|{$f->value_to}|{$f->currency}"] ??= $f;
        $facts = array_values($differ);
        $fresh = array_filter($last, fn (MarketFact $f) => $f->seen_on->toDateString() >= $limit) !== [];

        return ['state' => ! $fresh ? 'old' : (count($facts) > 1 ? 'differs' : 'known'), 'facts' => $facts];
    }

    /** العامُ الذي يتكلم عنه الرقم، أو عامُ رؤيته إن لم يُذكر */
    private static function year(MarketFact $f): int
    {
        return $f->about_year ?? $f->seen_on->year;
    }
}
