<?php

namespace App\Support\Law\Rules;

use App\Models\LawPack;
use App\Models\LawRule;
use App\Models\LawRuleVersion;
use App\Models\LawSource;
use App\Models\LegalEntity;
use App\Models\User;
use App\Support\Law\Countries;
use App\Support\Law\EntityDesk;
use App\Support\Law\EntityScope;
use Illuminate\Support\Collection;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Rules/{RuleVerdict,RulesInForce,RuleForEntity}.php
 *
 * ما تقوله القواعدُ المعتمدةُ عن كيانٍ في يوم. يُحسب كلَّ مرّةٍ ولا يُحفظ: ما سُحب أو انتهى سقط حكمُه معه، وما سُحب حقُّ قراءته
 * لا يبقى له جواب. ومن بنى على حكمٍ حفظ معرّفَ النسخة، وسأل `stands` قبل أن يعتمد عليه.
 *
 * @phpstan-type Verdict array{version: LawRuleVersion, answer: string, says: array<string, string>, reasons: list<array{test: string, answer: string, held: string, grade: string}>, missing: array<string, string>, unverified: bool, cites: list<array{source: ?LawSource, article: string, quote: ?string}>}
 */
final class Verdicts
{
    /** لماذا لا حكم */
    public const WHY = ['hidden' => 'دولةُ الكيان لا تظهر لحسابك، فلا يُحسب له حكم.', 'none' => 'لا نعرف ما يلزم هنا: لا قواعدَ معتمدةً لهذه الدولة.', 'planned' => 'الكيانُ مخطَّطٌ له، ولا يُحكم إلا على مسجَّل.'];

    /**
     * @param  array<string, string>  $asked  ما كُتب ساعةَ السؤال: `asked.N` في نسخةٍ ⇒ قيمتُه، بمفتاح `معرّف النسخة:asked.N`
     * @return array{why: ?string, country: ?string, coverage: ?LawRuleVersion, verdicts: list<Verdict>, asks: list<array{key: string, label: string, type: string, unit: ?string, rule: string, value: string, wrong: bool}>, day: string}
     */
    public static function of(User $u, LegalEntity $e, string $day, array $asked = []): array
    {
        $none = fn (string $why, ?string $country = null) => ['why' => $why, 'country' => $country, 'coverage' => null, 'verdicts' => [], 'asks' => [], 'day' => $day];
        if (in_array('country', EntityScope::hidden($u), true)) return $none('hidden');
        $then = EntityDesk::on($e, $day);
        $country = (string) $then->country;
        if ($then->kind === 'planned') return $none('planned', $country);
        $live = self::inForce($country, $day);
        $coverage = $live->first(fn (LawRuleVersion $v) => $v->rule?->kind === RuleKinds::COVERAGE);
        if ($coverage === null) return $none('none', $country);

        $read = RuleInputs::reader($u, $e, $day);
        $sources = LawSource::where('pack_id', $coverage->rule?->pack_id)->orderBy('id')->get()->keyBy('id');
        $out = $asks = [];
        foreach ($live as $v) {
            if ($v->is($coverage)) continue;
            $given = [];
            foreach ((array) $v->inputs as $k => $in) {
                $typed = trim($asked["{$v->id}:$k"] ?? '');
                $kept = $typed === '' ? null : RuleValue::read($in['type'], $typed);
                $asks[] = ['key' => "{$v->id}:$k", 'label' => $in['label'], 'type' => $in['type'], 'unit' => $in['unit'] ?? null, 'rule' => $v->title, 'value' => $typed, 'wrong' => $typed !== '' && $kept === null];
                if ($kept !== null) $given[$k] = $kept;
            }
            $out[] = self::judge($v, $read($v, $given), $sources);
        }

        return ['why' => null, 'country' => $country, 'coverage' => $coverage, 'verdicts' => $out, 'asks' => $asks, 'day' => $day];
    }

    /** @param array<string, Held> $held @param Collection<string, LawSource> $sources @return Verdict */
    public static function judge(LawRuleVersion $v, array $held, Collection $sources): array
    {
        $inputs = RuleInputs::of($v);
        $trace = [];
        // ما يُقرأ منه محجوبٌ لا يُحسب به: «تنطبق» وحدَها تقول ما حُجب
        $answer = array_filter($held, fn (Held $h) => $h->state === Held::HIDDEN) !== [] ? Held::HIDDEN : RuleGrammar::judge($v->expression, $inputs, $held, $trace);
        $reasons = [];
        foreach ($trace as $t) {
            // مسندُها قد يُرفع من القائمة بعد اعتمادها، فتبقى «لا نعرف» ولا تسقط الصفحة
            [$in, $h] = [$inputs[$t['test']['input']] ?? null, $held[$t['test']['input']] ?? Held::unclear('لم يعد يُقرأ من الملف')];
            $reasons[] = ['test' => RuleWords::test($t['test'], $in), 'answer' => $t['answer'], 'held' => $in === null ? (string) $h->why : RuleWords::held($h, $in), 'grade' => RuleWords::grade($h->grades)];
        }
        // ما لم يُجَب من أسئلتها، ولو كان بعضُه مكتوباً
        $open = array_column(array_column(array_filter($trace, fn (array $t) => $t['answer'] === RuleGrammar::UNKNOWN), 'test'), 'input');
        $missing = $answer !== RuleGrammar::UNKNOWN ? [] : array_map(fn (Held $h) => $h->gap(), array_intersect_key($held, array_flip($open)));
        $labelled = [];
        foreach ($missing as $k => $why) $labelled[$inputs[$k]['label']] = $why;

        return ['version' => $v, 'answer' => $answer, 'says' => $answer === RuleGrammar::YES ? RuleKinds::say((string) $v->rule?->kind, (array) $v->outcome) : [], 'reasons' => $reasons, 'missing' => $labelled,
            'unverified' => $answer !== Held::HIDDEN && array_filter($held, fn (Held $h) => $h->grades !== [] && array_diff($h->grades, ['verified']) !== []) !== [],
            'cites' => array_map(fn (array $c) => ['source' => $sources->get($c['source']), 'article' => $c['article'], 'quote' => $c['quote'] ?? null], (array) $v->cites)];
    }

    /** ما اعتُمد ويسري في ذلك اليوم، بترتيب أرقامها. وما اختلف عمّا وُقّع عليه لا يُحتسب @return Collection<int, LawRuleVersion> */
    public static function inForce(string $country, string $day): Collection
    {
        $pack = LawPack::where('country', $country)->orderBy('id')->get()->get(0);
        if ($pack === null) return collect();
        $rules = LawRule::where('pack_id', $pack->id)->orderBy('no')->get()->each(fn (LawRule $r) => $r->setRelation('pack', $pack))->keyBy('id');
        $sources = LawSource::where('pack_id', $pack->id)->orderBy('id')->get()->keyBy('id');
        $versions = LawRuleVersion::whereIn('rule_id', $rules->keys())->where('state', 'active')->orderBy('id')->get()
            ->filter(fn (LawRuleVersion $v) => $v->isInForce($day))->each(fn (LawRuleVersion $v) => $v->setRelation('rule', $rules->get($v->rule_id)))
            ->filter(fn (LawRuleVersion $v) => hash_equals((string) $v->digest, RuleDesk::digest($v, $sources)));

        // لكلِّ قاعدةٍ حكمٌ واحد: الأحدثُ يغلب، ولو أعادت نسخةٌ احتياطيّةٌ ما قبلها بلا نهايته
        return $versions->sortByDesc('no')->unique('rule_id')->sortBy(fn (LawRuleVersion $v) => $v->rule?->no)->values()->toBase();
    }

    /** أما زالت هذه النسخةُ تسري في ذلك اليوم؟ لمن حفظ معرّفَها في عملٍ بناه عليها */
    public static function stands(string $versionId, string $day): bool
    {
        $v = LawRuleVersion::with('rule.pack')->find($versionId);

        return $v !== null && self::inForce((string) $v->rule?->pack?->country, $day)->contains(fn (LawRuleVersion $x) => $x->is($v));
    }

    public static function country(string $code): string
    {
        return Countries::name($code) ?? $code;
    }
}
