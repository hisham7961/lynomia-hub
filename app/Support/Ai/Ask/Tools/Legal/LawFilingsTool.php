<?php

namespace App\Support\Ai\Ask\Tools\Legal;

use App\Models\ComplianceFiling;
use App\Models\LawRuleVersion;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\Tools\AskTool;
use App\Support\Ai\Ask\Tools\AskToolResult;
use App\Support\Ai\Ask\Tools\CompanyPick;
use App\Support\Ai\Ask\Tools\MeasuredValue;
use App\Support\Insights\Duties\Filings\FilingBook;
use App\Support\Law\EntityScope;

/** سجلُّ التقديمات كما في شاشته (`FilingBook`): ما قُدِّم بإيصال، وما ينتظر. بلا أسماء من أعدّ وقرّر، وبلا اسم الورقة ونصِّها، وبلا كلامٍ كتبه شخص */
final class LawFilingsTool implements AskTool
{
    public const KEY = 'hub_law_filings';

    public function key(): string
    {
        return self::KEY;
    }

    public function modules(): array
    {
        return ['compliance'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        return FilingBook::companies($u) === [] ? null : ['description' => 'تقديماتُ شركةٍ للجهات: عن أيِّ فترة، ومتى تُستحقّ، وبقول من، وأقُدّمت بإيصال. **استعملها لسؤال «هل قدّمنا إقرارَ كذا».**',
            'properties' => ['company' => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت']]];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $c = CompanyPick::of(FilingBook::companies($u), $args['company'] ?? '');
        if ($c->ask !== null) return $c->ask;
        $all = FilingBook::forReader($u, $c->id, true);
        $some = array_slice($all, 0, AskPolicy::MAX_ROWS_PER_TOOL);
        $rows = $rules = $stamps = [];
        $versions = LawRuleVersion::whereIn('id', array_values(array_filter(array_map(fn (array $f) => $f['basis']['version'], $some))))->with('rule.pack')->orderBy('id')->get()->keyBy('id');
        foreach ($some as $f) {
            $b = $f['basis'];
            $rows[] = ['filing' => $f['title'], 'authority' => $f['authority'], 'entity' => $f['entity'], 'from' => $f['from'], 'to' => $f['to'], 'amends_earlier' => $f['amends'], 'due' => $f['due'], 'state' => ComplianceFiling::STATES[$f['state']], 'filed_with_receipt' => $f['done'],
                'filed_on' => $f['filed_on'], 'result' => $f['result'] === null ? null : ComplianceFiling::RESULTS[$f['result']], 'basis' => $b['says'], 'basis_stands' => $b['stands'], 'basis_note' => $b['why'], 'next' => $f['needs']];
            $v = $b['version'] === null ? null : $versions->get($b['version']);
            if ($v === null || $b['stands'] !== true) continue;
            $rules[] = [(string) $v->id, min($f['to'], today()->toDateString())];
            $stamps[(string) $v->id] = $v;
        }
        $n = FilingBook::counts($all);
        $url = route('compliance.board', ['company' => $c->id, 'tab' => 'filings']);
        $measured = $all === [] ? [] : [new MeasuredValue('تقديماتٌ لم تكتمل', (string) $n['open'], 'count', null, $url, 'مسودةٌ أو تنتظر قراراً أو تقديماً، أو سقط إيصالُها', null, today()->toDateString()),
            new MeasuredValue('تقديماتٌ بإيصالٍ محفوظ', (string) $n['done'], 'count', null, $url, 'قرّرها إنسانٌ وقدّمها خارج النظام وسجّل إيصالَها', null, today()->toDateString())];
        $entities = array_values(array_unique(array_filter(array_map(fn (array $f) => $f['entity'] === null ? null : $f['id'], $some))));

        return AskToolResult::ok($rows, $measured, [], 'الشركة: ' . $c->name . '. ' . ($all === [] ? 'لا تقديمَ مسجَّلاً لها يراه القارئ. ولا يعني ذلك ألّا تقديمَ عليها. ' : '') . '«قُدّم» يعني أنّ إنساناً سجّله بإيصاله، لا أنّ الجهةَ قبلته. ولا يقدّم النظامُ شيئاً إلى جهة: لا تعرض أن تقدّم. '
            . '`basis` قولُ من سمّاه الفريقُ أو قاعدةٌ معتمدة؛ وما قاله شخصٌ ليس قاعدة. وما قيل فيه «يلزمه بيانٌ خاصّ» لا تقل أتنطبق قاعدتُه أم لا، ولا تخمّن أيَّ قاعدةٍ هي. وما خلا موعدُه من `due` لا نعرف موعدَه أو لا يظهر للقارئ.', count($all) > count($some),
            ['companies' => [$c->id], 'filings' => $entities, 'rules' => $rules, 'stamps' => RuleStamp::lines($stamps)]);
    }

    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));
        if ($ids === [] || array_diff($ids, FilingBook::companies($u)) !== []) return false;
        // ما سُمّي فيه الكيانُ لا يبقى لمن لم يعد يصله
        $of = ComplianceFiling::whereIn('id', (array) ($seen['filings'] ?? []))->orderBy('id')->pluck('legal_entity_id')->unique()->values()->all();
        if ($of !== [] && EntityScope::query($u)->whereIn('id', $of)->count() !== count($of)) return false;

        return RuleStamp::stand($seen['rules'] ?? []);
    }
}
