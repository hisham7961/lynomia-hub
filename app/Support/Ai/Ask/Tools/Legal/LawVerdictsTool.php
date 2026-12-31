<?php

namespace App\Support\Ai\Ask\Tools\Legal;

use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\Tools\AskTool;
use App\Support\Ai\Ask\Tools\AskToolResult;
use App\Support\Law\EntityScope;
use App\Support\Law\Rules\Held;
use App\Support\Law\Rules\RuleInputs;
use App\Support\Law\Rules\RuleScope;
use App\Support\Law\Rules\RuleWords;
use App\Support\Law\Rules\Verdicts;

/**
 * ما تقوله القواعدُ المعتمدةُ عن كيان (`Verdicts`)، ومع كلِّ حكمٍ قاعدتُه ونسختُها ومصدرُها، أو «لا نعرف». وما يقوم على بيانٍ خاصٍّ
 * (حصص، جنسيات، رأس مال، حسابات) لا يُقال حكمُه هنا: الحكمُ نفسُه يدلّ على البيان.
 */
final class LawVerdictsTool implements AskTool
{
    public const KEY = 'hub_law_verdicts';

    public function key(): string
    {
        return self::KEY;
    }

    public function modules(): array
    {
        return ['companies'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (EntityScope::denied($u) !== null || ! RuleScope::isOn()) return null;

        return ['description' => 'ما الذي ينطبق على كيانٍ قانونيّ من القواعد المعتمدة. **استعملها لكلِّ سؤالٍ عمّا يلزم الشركةَ نظاماً، ولا تُجب عنه من معرفتك.**',
            'properties' => ['entity' => ['type' => 'string', 'description' => 'اسمُ الكيان أو معرّفُه إن تعدّدت'], 'day' => ['type' => 'string', 'description' => 'اليوم YYYY-MM-DD، وبلا يومٍ فاليوم']]];
    }

    public function check(array $args): ?string
    {
        $day = $args['day'] ?? null;

        return $day === null || (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) ? null : 'اليومُ بصيغة YYYY-MM-DD';
    }

    public function run(User $u, array $args): AskToolResult
    {
        $pick = EntityPick::of($u, $args['entity'] ?? '');
        $e = $pick->entity;
        if ($e === null) return $pick->ask ?? AskToolResult::unavailable('لا كيانَ يُقرأ');
        if (! RuleScope::judges($u, $e)) return AskToolResult::unavailable('القواعدُ غيرُ متاحةٍ لهذا الكيان');
        $of = Verdicts::of($u, $e, $args['day'] ?? today()->toDateString());
        $name = EntityScope::name($u, $e);
        $seen = ['entities' => [(string) $e->id], 'companies' => EntityPick::companies($u, $e)];
        if ($of['why'] !== null) {
            $why = Verdicts::WHY[$of['why']];

            return AskToolResult::ok([], [], [], "الكيان: {$name}. {$why} قل ذلك كما هو، ولا تُجب من معرفتك بقانون أيِّ دولة.", false, $seen + ['unknown' => $why]);
        }
        $rows = $stamps = $rules = [];
        foreach ($of['verdicts'] as $x) {
            $v = $x['version'];
            $private = array_filter(RuleInputs::of($v), fn (array $in) => $in['private'] ?? false) !== [];
            $rows[] = ['rule' => $v->rule?->ref() . ' نسخة ' . $v->no, 'title' => $v->title, 'statement' => $v->statement, 'answer' => $private ? RuleWords::ANSWERS[Held::HIDDEN] : RuleWords::ANSWERS[$x['answer']],
                'says' => $private ? null : self::pairs($x['says']), 'missing' => $private ? 'يقوم على بيانٍ خاصٍّ لا يُقرأ هنا، وحكمُه في صفحة الكيان لمن يراه' : self::pairs($x['missing']), 'unverified_facts' => $private ? null : $x['unverified'],
                'source' => implode('؛ ', array_map(fn (array $c) => implode('، ', array_filter([(string) $c['source']?->line(), $c['article']])), $x['cites'])), 'needs_review' => $v->review_at === null ? null : $v->review_why];
            $stamps[] = RuleStamp::line($v, $x['cites']);
            $rules[] = [(string) $v->id, $of['day']];
        }
        $cut = count($rows) > AskPolicy::MAX_ROWS_PER_TOOL;
        [$rows, $stamps] = [array_slice($rows, 0, AskPolicy::MAX_ROWS_PER_TOOL), array_slice($stamps, 0, AskPolicy::MAX_ROWS_PER_TOOL)];
        if ($of['coverage'] !== null) $rules[] = [(string) $of['coverage']->id, $of['day']];
        $lacks = (string) ($of['coverage']?->outcome['lacks'] ?? '');
        $note = "الكيان: {$name}، بيوم {$of['day']}. القواعدُ المعتمدةُ لا تغطّي كلَّ شيء" . ($lacks === '' ? '' : ": لا تغطّي {$lacks}") . '. ما ليس في الصفوف «لا نعرفه»: لا تُكمله من معرفتك، ولا تذكر غرامةً ولا نسبةً ولا موعداً ليس فيها. '
            . '`missing` ما ينقص الحكمَ فتبقى «لا نعرف». واذكر مع كلِّ حكمٍ `rule` و`source`.';

        return AskToolResult::ok($rows, [], [], $note, $cut, $seen + ['rules' => $rules, 'stamps' => $stamps] + ($rows === [] ? ['unknown' => 'لا قاعدةَ معتمدةً تُحسب لهذا الكيان في هذا اليوم، فلا نعرف ما يلزمه.'] : []));
    }

    public function stillVisible(User $u, array $seen): bool
    {
        if (EntityScope::denied($u) !== null || ! EntityPick::stillReads($u, $seen)) return false;
        if (! isset($seen['rules'])) return true;
        if (in_array('country', EntityScope::hidden($u), true)) return false;
        foreach (EntityScope::query($u)->whereIn('id', (array) ($seen['entities'] ?? []))->orderBy('id')->get() as $e) if (! RuleScope::judges($u, $e)) return false;

        return RuleStamp::stand($seen['rules']);
    }

    /** @param array<string, string> $x */
    private static function pairs(array $x): ?string
    {
        return $x === [] ? null : implode('؛ ', array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($x), array_values($x)));
    }
}
