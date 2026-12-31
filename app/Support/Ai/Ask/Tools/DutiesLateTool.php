<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyJudge;

/** **«ما الذي يتأخّر علينا نظاميّاً؟»** — حكمُ شاشة الامتثال نفسُه (`DutyBook`)، بلا رأيٍ قانونيّ */
final class DutiesLateTool implements AskAnyModule
{
    private const NOTE = 'الحالةُ محسوبةٌ من الدليل المسند وسريانه والموعد الذي كتبه أصحابُه. **لا تُفتِ قانونيّاً**: لا تذكر غرامةً ولا مدّةً نظاميّةً ولا حكماً، وإن سُئلت عنها فقل إنّ Hub لا يعرفها ويُسأل عنها مختصّ. '
        . '`claim` ما كُتب يدويّاً بلا دليلٍ يثبته: لا تقدّمه حقيقةً. و`unknown` تعني لا نعرف، لا «سليم»، و`withheld` أنّ الموعدَ محجوبٌ عن القارئ.';

    public function key(): string
    {
        return 'hub_duties_late';
    }

    public function modules(): array
    {
        return ['compliance', 'obligations'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (DutyBook::companies($u) === []) return null;
        $states = implode(' · ', array_map(fn ($k, $n) => "{$k}: {$n}", array_keys(DutyJudge::STATES), DutyJudge::STATES));

        return ['description' => 'التزاماتُ شركةٍ النظاميّةُ والتعاقديّةُ بحالتها المحسوبة من الدليل: المتأخّرُ وما ينتهي قريباً وما هو بلا دليل. **استعملها لكلِّ سؤالٍ عن التراخيص والتجديدات والالتزامات المتأخّرة.** بلا `state` تعيد المتأخّرَ والقريب.',
            'properties' => ['company' => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة'], 'state' => ['type' => 'string', 'enum' => array_keys(DutyJudge::STATES), 'description' => $states]]];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $c = CompanyPick::of(DutyBook::companies($u), $args['company'] ?? '');
        if ($c->ask !== null) return $c->ask;
        $all = DutyBook::forReader($u, $c->id);
        $want = isset($args['state']) ? [(string) $args['state']] : [DutyJudge::LATE, DutyJudge::SOON];
        $hit = array_values(array_filter($all, fn (array $d) => in_array($d['state'], $want, true)));
        $rows = array_map(fn (array $d) => ['duty' => $d['title'], 'kind' => $d['kind'], 'authority' => $d['authority'], 'state' => DutyJudge::STATES[$d['state']], 'deadline' => $d['deadline'], 'days_left' => $d['days'], 'why' => $d['why'], 'claim' => $d['claim'],
            'has_owner' => $d['owner_hidden'] ? null : $d['owner_id'] !== null], array_slice($hit, 0, AskPolicy::MAX_ROWS_PER_TOOL));
        $measured = [];
        $count = DutyBook::counts($all);
        foreach ($count as $k => $n) {
            if ($k === DutyJudge::CLOSED || ($k === DutyJudge::WITHHELD && $n === 0)) continue;
            $measured[] = new MeasuredValue('عددُ الالتزامات: ' . DutyJudge::STATES[$k], (string) $n, 'count', null, route('compliance.board', ['company' => $c->id, 'tab' => 'duties', 'state' => $k]), self::means($k), null, today()->toDateString());
        }
        $more = count($hit) - count($rows);
        $only = hub_can($u, 'compliance', 'v') ? (hub_can($u, 'obligations', 'v') ? null : 'هذا القارئُ يرى النظاميّةَ وحدَها، لا التزاماتِ العقود: قل ذلك.') : 'هذا القارئُ يرى التزاماتِ العقود وحدَها، لا النظاميّة: قل ذلك.';
        $note = implode(' ', array_filter(['الشركة: ' . $c->name . '.', $only, $all === [] ? 'لا التزامَ مسجَّلاً لها يراه القارئ. ولا يعني ذلك ألّا التزامَ عليها.' : ($hit === [] ? 'لا التزامَ في هذه الحال.' : null),
            $count[DutyJudge::WITHHELD] > 0 ? "لا يُعرف حالُ {$count[DutyJudge::WITHHELD]} منها لأنّ موعدَها محجوبٌ عن القارئ: قل ذلك، ولا تقل إنّها سليمةٌ ولا متأخّرة." : null, $more > 0 ? "وبقي {$more} غيرَ معروض: قل إن القائمةَ جزءٌ." : null, self::NOTE]));

        return AskToolResult::ok($rows, $measured, [], $note, $more > 0, ['companies' => [$c->id], 'modules' => self::seenBy($u)]);
    }

    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));

        // جوابٌ جمع الوحدتين لا يبقى لمن سُحبت منه إحداهما
        return $ids !== [] && array_diff($ids, DutyBook::companies($u)) === [] && array_diff((array) ($seen['modules'] ?? $this->modules()), self::seenBy($u)) === [];
    }

    /** @return list<string> */
    private static function seenBy(User $u): array
    {
        return array_values(array_filter(array_keys(DutyBook::SOURCES), fn (string $m) => hub_can($u, $m, 'v')));
    }

    private static function means(string $state): string
    {
        return match ($state) {
            DutyJudge::LATE => 'فات موعدُه ولا دليلَ سارياً يغطّيه، أو انتهى دليلُه',
            DutyJudge::SOON => 'موعدُه أو انتهاءُ دليله داخل مهلة نوعه',
            DutyJudge::NONE => 'موعدُه قادمٌ ولا دليلَ قائماً عليه',
            DutyJudge::OK => 'له دليلٌ سارٍ يغطّي موعدَه أو دورتَه',
            DutyJudge::WITHHELD => 'موعدُه محجوبٌ عن القارئ، فلا يُقال له حكمُه',
            default => 'ينقصه موعدٌ أو تاريخُ دليل، فلم يُحكم عليه',
        };
    }
}
