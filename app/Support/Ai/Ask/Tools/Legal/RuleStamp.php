<?php

namespace App\Support\Ai\Ask\Tools\Legal;

use App\Models\LawRuleVersion;
use App\Models\LawSource;
use App\Support\Law\Rules\RuleScope;
use App\Support\Law\Rules\RuleWords;
use App\Support\Law\Rules\Verdicts;

/**
 * سندُ كلِّ حكمٍ في جواب: القاعدةُ ونسختُها ومصدرُها وإخلاءُ المسؤولية. يلحقه الخادمُ بالجواب فلا يتوقّف على أن يكتبه النموذج.
 * ويحفظ مع الجواب أيَّ نسخةٍ ليوم أيِّ يوم، فيسقط الجوابُ إن سُحبت.
 */
final class RuleStamp
{
    private const MAX = 8;

    /** @param list<array{source: ?LawSource, article: string, quote?: ?string}> $cites */
    public static function line(LawRuleVersion $v, array $cites): string
    {
        $from = array_map(fn (array $c) => implode('، ', array_filter([(string) $c['source']?->line(), $c['article']])), $cites);

        return $v->rule?->ref() . ' نسخة ' . $v->no . ' «' . $v->title . '»' . ($from === [] ? '' : '، من ' . implode(' و', $from)) . ($v->review_at === null ? '' : '. تنتظر مراجعة: ' . $v->review_why);
    }

    /**
     * سندُ نسخٍ بمصادرها، لمن لم يحسب حكمَها.
     *
     * @param  iterable<LawRuleVersion>  $versions
     * @return list<string>
     */
    public static function lines(iterable $versions): array
    {
        $versions = collect($versions)->values();
        $sources = LawSource::whereIn('id', $versions->flatMap(fn (LawRuleVersion $v) => array_column((array) $v->cites, 'source'))->unique()->values())->orderBy('id')->get()->keyBy('id');

        return array_values($versions->map(fn (LawRuleVersion $v) => self::line($v, array_map(fn (array $c) => ['source' => $sources->get($c['source']), 'article' => (string) $c['article']], array_values((array) $v->cites))))->unique()->all());
    }

    /** @param list<array<string, mixed>> $sources من `AskContext::sources` */
    public static function under(array $sources): ?string
    {
        $lines = $unknown = [];
        foreach ($sources as $s) {
            foreach ((array) ($s['seen']['stamps'] ?? []) as $x) if (is_string($x)) $lines[$x] = true;
            if (is_string($x = $s['seen']['unknown'] ?? null)) $unknown[$x] = true;
        }
        $lines = array_keys($lines);
        $more = count($lines) - self::MAX;
        $out = $lines === [] ? [] : ['السند: ' . implode('؛ ', array_slice($lines, 0, self::MAX)) . ($more > 0 ? "؛ و{$more} أخرى في صفحة الكيان" : '') . '.', RuleWords::DISCLAIMER];

        return $out === [] && $unknown === [] ? null : implode("\n", [...array_keys($unknown), ...$out]);
    }

    /** أما زالت كلُّها تسري في أيّامها، والقواعدُ مفعَّلة؟ @param mixed $pairs قائمةُ [معرّف النسخة، اليوم] */
    public static function stand(mixed $pairs): bool
    {
        $pairs = array_filter((array) $pairs, 'is_array');
        if ($pairs === []) return true;
        if (! RuleScope::isOn()) return false;
        $of = LawRuleVersion::with('rule.pack')->whereIn('id', array_values(array_unique(array_map(fn (array $p) => (string) ($p[0] ?? ''), $pairs))))->orderBy('id')->get()->keyBy('id');
        $live = [];
        foreach ($pairs as $p) {
            $country = (string) $of->get((string) ($p[0] ?? ''))?->rule?->pack?->country;
            $day = (string) ($p[1] ?? '');
            if ($country === '' || $day === '') return false;
            $live["$country $day"] ??= Verdicts::inForce($country, $day)->map(fn (LawRuleVersion $v) => (string) $v->id)->all();
            if (! in_array((string) $p[0], $live["$country $day"], true)) return false;
        }

        return true;
    }
}
