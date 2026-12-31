<?php

namespace App\Support\Ai\Ask\Tools\Legal;

use App\Models\LawRuleVersion;
use App\Models\LawSourceChange;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\Tools\AskTool;
use App\Support\Ai\Ask\Tools\AskToolResult;
use App\Support\Law\EntityScope;
use App\Support\Law\Rules\RuleScope;
use App\Support\Law\Rules\Verdicts;
use App\Support\Mobile\RuleShape;

/** ما تغيّر من النصوص الرسمية المراقَبة وينتظر من ينظر فيه. بلا نصِّ الصفحة: هو كلامُ غيرنا */
final class LawChangesTool implements AskTool
{
    public const KEY = 'hub_law_changes';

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
        return RuleScope::reads($u) ? ['description' => 'النصوصُ القانونيةُ المراقَبةُ التي تغيّرت صفحتُها وتنتظر من ينظر فيها، والقواعدُ المبنيةُ عليها.', 'properties' => []] : null;
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $of = RuleShape::changes();
        $some = array_slice($of['items'], 0, AskPolicy::MAX_ROWS_PER_TOOL);
        // رمزُ القاعدة يحمل رمزَ دولتها: من حُجبت عنه الدولةُ يُسمّى له العنوانُ وحدَه
        $dark = in_array('country', EntityScope::hidden($u), true);
        $named = array_values(array_unique(array_column(array_merge([], ...array_column($some, 'rules')), 'version_id')));
        $rows = array_map(fn (array $x) => ['source' => $x['title'], 'country' => $dark || $x['country'] === null ? null : Verdicts::country($x['country']), 'what' => $x['kind_label'], 'seen_on' => substr($x['seen_at'], 0, 10), 'lines_added' => $x['added_count'], 'lines_removed' => $x['removed_count'],
            'rules' => implode('؛ ', array_map(fn (array $r) => ($dark ? '' : $r['rule'] . ' ') . '«' . $r['title'] . '»' . ($r['waits'] ? ' (تنتظر مراجعة)' : ''), $x['rules'])) ?: null], $some);

        return AskToolResult::ok($rows, [], [], ($rows === [] ? 'لا تغيُّرَ ينتظر النظر في الصفحات المراقَبة. ولا يعني ذلك أنّ القانونَ لم يتغيّر: تُراقَب صفحاتٌ بعينها. ' : '')
            . 'تغيُّرُ نصِّ الصفحة ليس تغيُّرَ القاعدة: القاعدةُ تبقى كما اعتُمدت حتى يراجعها مؤهَّل. لا تشرح ما تغيّر ولا أثرَه: لم يُقرأ نصُّه.', $of['waiting'] > count($rows), ['changes' => array_column($some, 'id'), 'named' => $named, 'states' => self::states($named)]);
    }

    public function stillVisible(User $u, array $seen): bool
    {
        $named = array_values(array_filter((array) ($seen['named'] ?? []), 'is_string'));

        return RuleScope::reads($u) && LawSourceChange::whereIn('id', $ids = (array) ($seen['changes'] ?? []))->count() === count($ids)
            // قاعدةٌ سُمّيت فيه ثم سُحبت أو حلّت غيرُها محلَّها
            && hash_equals((string) ($seen['states'] ?? self::states([])), self::states($named));
    }

    /** حالُ القواعد المسمّاة: بصمةٌ لا تُقال @param list<string> $ids */
    private static function states(array $ids): string
    {
        return hash('sha256', (string) json_encode(LawRuleVersion::whereIn('id', $ids)->orderBy('id')->get()->map(fn (LawRuleVersion $v) => [(string) $v->id, $v->state, $v->capped_to?->toDateString(), $v->isInForce(today()->toDateString())])->all()));
    }
}
