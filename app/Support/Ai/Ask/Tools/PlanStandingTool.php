<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Insights\Strategy\PlanPage;
use App\Support\Insights\Strategy\PlanStanding;
use App\Support\Insights\Strategy\PlanView;
use App\Support\Money\CurrencyCode;
use Carbon\CarbonImmutable;

/** **«أين نحن من الخطة؟»** — حسابُ صفحة الخطة نفسُه، بحقِّ السائل. و`PlanLateTool` تقرأ منه ما تأخر وحدَه */
class PlanStandingTool implements AskTool
{
    private const NOTE = '`progress` نسبةُ ما تحقق من هدفه، و`expected_today` ما كان يُنتظر حتى اليوم لو مضى العمل بالتساوي. `null` يعني لا نعرف لسببه في `why`، وما يُقيّده في `notes`: لا تكتب مكانَه رقماً ولا صفراً. '
        . '`source` = «كُتب باليد» يعني أن أحداً كتبه ولم يُقس، فقل ذلك. لا رقمَ للخطة كلِّها فلا تحسب متوسطاً. ولا تذكر سبباً للتأخر غيرَ المكتوب في `reason_given`.';

    public function key(): string
    {
        return 'hub_plan_standing';
    }

    public function modules(): array
    {
        return ['okrs'];
    }

    protected function about(): string
    {
        return 'أين الشركةُ من خطتها الاستراتيجية اليوم: كلُّ هدفٍ ومؤشرٍ ماليٍّ ومبادرة، بحاله وتقدمه وما كان يُنتظر. **استعملها لكلِّ سؤالٍ عن الخطة أو أين وصلنا منها.**';
    }

    /** @param list<array<string, mixed>> $lines @return list<array<string, mixed>> */
    protected function pick(array $lines): array
    {
        return $lines;
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (PlanAccess::companyIds($u) === []) return null;

        return ['description' => $this->about(), 'properties' => ['company' => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة']]];
    }

    /** يومٌ بلغه المؤشرُ كما يُنتظر (آخرُ شهره، أو أمسِ، أو نهايةُ الخطة) يُمرَّر يوماً؛ وما توقّف مصدرُه قبله بساعته، فيُقال تأخّرُه @param array<string, mixed> $l */
    private static function through(array $l, bool $month): ?string
    {
        if ($l['as_of'] === null) return null;
        $due = $month ? CarbonImmutable::parse($l['period']['from'])->endOfMonth()->toDateString() : min((string) $l['due'], today()->subDay()->toDateString());

        return $l['as_of'] < $due ? CarbonImmutable::parse($l['as_of'], (string) config('app.timezone'))->endOfDay()->toIso8601String() : $l['as_of'];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $c = CompanyPick::of(PlanAccess::companyIds($u), $args['company'] ?? '');
        if ($c->ask !== null) return $c->ask;
        $p = PlanPage::plans($u, $c->id)->firstWhere('state', '!=', 'ended');
        if ($p === null) return AskToolResult::unavailable('لا خطةَ استراتيجيةً مكتوبةٌ لهذه الشركة');

        $now = PlanPage::now($u, $p);
        $said = array_column($p->reviews()->latest('on_day')->first()->lines ?? [], 'said', 'key');
        $all = $this->pick(array_values(array_filter($now['lines'], fn ($l) => $l['state'] !== 'withheld')));
        $rows = array_map(fn (array $l) => ['what' => $l['name'], 'kind' => PlanStanding::KINDS[$l['kind']], 'state' => PlanStanding::STATES[$l['state']], 'progress' => $l['pct'], 'expected_today' => $l['expected'], 'due' => $l['due'],
            'value' => $l['value'] === null ? null : PlanStanding::plain($l['value']), 'target' => $l['kind'] === 'measure' ? $l['target'] : null, 'currency' => $l['kind'] === 'measure' ? CurrencyCode::label((string) $l['unit']) : null,
            'source' => ['measured' => 'مقيس', 'by_hand' => 'كُتب باليد', 'mixed' => 'بعضه كُتب باليد'][$l['source']] ?? null, 'as_of' => $l['as_of'], 'why' => $l['why'], 'notes' => $l['notes'], 'reason_given' => $said[$l['key']] ?? null, 'responsible' => $l['person']], array_slice($all, 0, AskPolicy::MAX_ROWS_PER_TOOL));
        $link = route('strategy.show', $p->id);
        $counts = PlanView::counts($now['lines']);
        $measured = [new MeasuredValue('ما مضى من مدة الخطة', (string) $now['gone'], 'percent', null, $link, 'أيامٌ مضت على أيام الخطة كلِّها', null, $now['as_of'])];
        foreach (array_diff_key(PlanStanding::STATES, ['withheld' => 1]) as $k => $label) $measured[] = new MeasuredValue('ما حالُه: ' . $label, (string) ($counts[$k] ?? 0), 'count', null, $link, 'من أهداف الخطة ومؤشراتها ومبادراتها', null, $now['as_of']);
        $monthly = $now['version']->measures->where('span', 'month')->pluck('key')->all();
        foreach ($all as $l) {
            $asOf = $l['kind'] === 'measure' ? self::through($l, in_array($l['key'], $monthly, true)) : $now['as_of'];
            if ($l['pct'] !== null) $measured[] = new MeasuredValue('تقدمُ ' . $l['name'], (string) $l['pct'], 'percent', null, $link, 'من نتائجه الرئيسية أو مشروعه أو مؤشره', null, $asOf);
            if ($l['kind'] === 'measure' && $l['value'] !== null) $measured[] = new MeasuredValue($l['name'], (string) $l['value'], 'currency', $l['unit'], $link, 'من محرّك المؤشرات', $l['period'], $asOf);
        }
        $more = count($all) - count($rows);
        $note = implode(' ', array_filter(["الخطة: {$p->name}، {$c->name}، النسخة {$now['version']->version}.", $now['version']->state === 'in_force' ? null : 'هذه مسودةٌ لم تُعتمد: قل ذلك.', $now['sentence'],
            $rows === [] ? 'لا سطرَ في هذه الحال.' : null, $more > 0 ? "وبقي {$more} غيرَ معروض: قل إن القائمةَ جزءٌ." : null, self::NOTE]));

        return AskToolResult::ok($rows, $measured, [], $note, $more > 0, ['companies' => [$c->id],
            'areas' => array_values(array_unique(array_filter(array_column($all, 'area')))), 'projects' => array_filter($all, fn ($l) => $l['module'] === 'projects') !== []]);
    }

    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));

        if ($ids === [] || array_diff($ids, PlanAccess::companyIds($u)) !== []) return false;
        if (($seen['projects'] ?? false) && ! hub_can($u, 'projects', 'v')) return false;
        foreach (['okrs' => ['title', 'progress', 'status', 'start', 'due'], 'projects' => ($seen['projects'] ?? false) ? ['progress', 'status', 'launchExp'] : []] as $module => $fields) {
            foreach ($fields as $f) if (hub_field_mode($u, $module, $f) === 'hide') return false;
        }
        foreach ((array) ($seen['areas'] ?? []) as $area) {
            if (! PlanView::area($u, (string) $area, $ids[0])) return false;
        }

        return true;
    }
}
