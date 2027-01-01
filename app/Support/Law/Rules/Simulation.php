<?php

namespace App\Support\Law\Rules;

use App\Models\LawPack;
use App\Models\LawRuleVersion;
use App\Models\LawSource;
use App\Models\LegalEntity;
use App\Models\LegalEntityFact;
use App\Models\User;
use App\Support\Law\EntityDesk;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\Facts\FactKey;
use App\Support\Platform\CompanyFeatures;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/{Simulation/{ScenarioRun,GoverningRules,SimulationDisclosure},Expansion/MarketRequirements}.php
 *
 * «لو حلّت هذه المسودةُ محلَّ السارية»: الحكمان معاً على ما هو مكتوبٌ في ملفِّ كلِّ كيان، بمحرّك الأحكام نفسِه. لا يُحفظ شيء، ولا يدخل
 * في حكمٍ ولا في جوابٍ محفوظ. وما لا يُعرف قبلُ أو بعدُ يبقى «لا نعرف» ولا يُعدّ «لم يتغيّر».
 */
final class Simulation
{
    public const FEATURE = 'law.simulation';

    public const MOST = 100;

    public const CHANGES = ['changed' => 'يتغيّر', 'unknown' => 'لا نعرف', 'hidden' => 'لا يظهر لحسابك', 'same' => 'لا يتغيّر'];

    public const NOT_A_VERDICT = 'مسودةٌ لم تُعتمد: هذا ما كانت ستقوله، لا ما يلزم. ولم يُحفظ منه شيء.';

    public static function reads(?User $u): bool
    {
        return RuleScope::reads($u) && self::companies($u) !== [];
    }

    /** @return list<string> شركاتُه التي فُعِّلت لها هذه والقواعدُ معاً */
    private static function companies(?User $u): array
    {
        return array_values(array_intersect(CompanyFeatures::onlyEnabled(self::FEATURE, $of = EntityScope::companyIds($u)), CompanyFeatures::onlyEnabled(RuleScope::FEATURE, $of)));
    }

    /** @return array{why: ?string, day: string, now: ?LawRuleVersion, covered: bool, more: bool, rows: list<array{entity: string, id: string, before: string, after: string, was: array<string, string>, says: array<string, string>, missing: array<string, string>, unverified: bool, change: string}>} */
    public static function of(User $u, LawRuleVersion $v): array
    {
        // من غدِ سريانها إن لم يبدأ بعد، وإلا فاليوم
        $day = max(today()->toDateString(), $v->in_force_from?->toDateString() ?? '');
        $country = (string) $v->rule?->pack?->country;
        $out = ['why' => null, 'day' => $day, 'now' => null, 'covered' => false, 'more' => false, 'rows' => []];
        $why = match (true) {
            ! in_array($v->state, ['draft', 'signed'], true) => 'هذه النسخةُ لم تعد مسودة: حكمُها في صفحات الكيانات.',
            $v->rule?->kind === RuleKinds::COVERAGE => 'بيانُ التغطية لا يحكم على كيان.',
            $v->expression === null || RuleGrammar::wrong($v->expression, RuleInputs::all($v->inputs)) !== [] => 'لا نعرف: لم يُكتب متى تنطبق.',
            RuleKinds::outcome((string) $v->rule?->kind, (array) $v->outcome)[1] !== [] => 'لا نعرف: لم يُكتب ما تقوله حين تنطبق.',
            ($v->until() ?? '9999') < $day => 'انتهى ما كُتب من سريانها، فلا يومَ تُحسب فيه.',
            in_array('country', EntityScope::hidden($u), true) => Verdicts::WHY['hidden'],
            default => null,
        };
        if ($why !== null) return ['why' => $why] + $out;

        $live = Verdicts::inForce($country, $day);
        $now = $live->first(fn (LawRuleVersion $x) => $x->rule_id === $v->rule_id);
        $covered = $live->contains(fn (LawRuleVersion $x) => $x->rule?->kind === RuleKinds::COVERAGE);
        $sources = LawSource::where('pack_id', $v->rule?->pack_id)->orderBy('id')->get()->keyBy('id');
        $companies = self::companies($u);
        $all = EntityScope::query($u)->whereHas('verified', fn ($l) => $l->whereIn('company_id', $companies))->orderBy('name_ar')->orderBy('id')->limit(self::MOST + 1)->get();
        $ids = $all->take(self::MOST)->pluck('id')->map('strval')->all();
        $private = array_values(array_intersect($ids, EntityScope::privateIds($u)));
        $facts = FactBook::onMany($ids, $day, $private);
        // ما كان اسمُه أو دولتُه غيرَ اليوم في ذلك اليوم: نادر، فلا يُسأل عنه إلا حيث كُتب
        $was = LegalEntityFact::whereIn('legal_entity_id', $ids)->where('fact_key', FactKey::WAS)->whereDate('effective_to', '>=', $day)->pluck('legal_entity_id')->map('strval')->flip();
        $hidden = EntityScope::hidden($u);
        $rows = [];
        foreach ($all->take(self::MOST) as $e) {
            $then = $was->has((string) $e->id) ? EntityDesk::on($e, $day) : $e;
            if ($then->country !== $country || $then->kind === 'planned') continue;
            $read = RuleInputs::reader($u, $e, $day, ['then' => $then, 'private' => in_array((string) $e->id, $private, true), 'facts' => $facts->get((string) $e->id, collect()), 'hidden' => $hidden]);
            $rows[] = self::row($e, EntityScope::name($u, $e), $now === null ? null : Verdicts::judge($now, $read($now, []), $sources), Verdicts::judge($v, $read($v, []), $sources), $covered);
        }
        $order = array_flip(array_keys(self::CHANGES));
        usort($rows, fn (array $a, array $b) => [$order[$a['change']], $a['entity'], $a['id']] <=> [$order[$b['change']], $b['entity'], $b['id']]);

        return ['now' => $now, 'covered' => $covered, 'more' => $all->count() > self::MOST, 'rows' => $rows] + $out;
    }

    /**
     * @param  ?array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return array{entity: string, id: string, before: string, after: string, was: array<string, string>, says: array<string, string>, missing: array<string, string>, unverified: bool, change: string}
     */
    private static function row(LegalEntity $e, string $name, ?array $old, array $new, bool $covered): array
    {
        // بلا قاعدةٍ سارية: لا شيءَ يقوله النظامُ اليوم. وبلا تغطيةٍ: لا نعرف ما يلزم أصلاً
        $before = $covered ? ($old['answer'] ?? 'none') : RuleGrammar::UNKNOWN;
        $was = $covered ? ($old['says'] ?? []) : [];
        $change = match (true) {
            in_array(Held::HIDDEN, [$before, $new['answer']], true) => 'hidden',
            in_array(RuleGrammar::UNKNOWN, [$before, $new['answer']], true) => 'unknown',
            ($before === RuleGrammar::YES) === ($new['answer'] === RuleGrammar::YES) && $was === $new['says'] => 'same',
            default => 'changed',
        };

        return ['entity' => $name, 'id' => (string) $e->id, 'before' => $before, 'after' => $new['answer'], 'was' => $was, 'says' => $new['says'], 'missing' => ($covered ? $old['missing'] ?? [] : []) + $new['missing'],
            'unverified' => $new['unverified'] || ($covered && ($old['unverified'] ?? false)), 'change' => $change];
    }

    /**
     * ما نحتاج أن نعرفه قبل دخول دولة: ما تسأل عنه قواعدُها المعتمدةُ السارية، وأيُّ قاعدةٍ تسأل. أو null: لا نعرف.
     *
     * @return ?array{coverage: LawRuleVersion, rules: list<array{version: LawRuleVersion, from: string}>, asks: array<string, list<string>>}
     */
    public static function entering(string $country): ?array
    {
        $live = Verdicts::inForce($country, today()->toDateString());
        $coverage = $live->first(fn (LawRuleVersion $v) => $v->rule?->kind === RuleKinds::COVERAGE);
        if ($coverage === null) return null;
        $sources = LawSource::whereIn('pack_id', LawPack::where('country', $country)->select('id'))->orderBy('id')->get()->keyBy('id');
        $rules = $asks = [];
        foreach ($live as $v) {
            if ($v->is($coverage)) continue;
            $rules[] = ['version' => $v, 'from' => implode('؛ ', array_map(fn (array $c) => implode('، ', array_filter([$c['article'], (string) $sources->get($c['source'])?->line()])), (array) $v->cites))];
            foreach (RuleInputs::of($v) as $in) $asks[$in['label']][] = (string) $v->rule?->ref();
        }

        return ['coverage' => $coverage, 'rules' => $rules, 'asks' => $asks];
    }
}
