<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\Idea;
use App\Models\Project;
use App\Models\Strategy\OpportunityPaper;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Insights\Strategy\ChanceDesk;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Insights\Strategy\PlanStanding;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;

/**
 * **«أيُّ الفرص أولى؟»** — أفكارُ مركز الابتكار بدرجتها في صفحتها، وما تقوله ورقةُ جدواها، وما لا نعرفه عنها. والقرارُ لصاحبه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Tools/Definitions/StrategyOpportunitiesTool.php
 */
final class OpportunitiesTool extends SectionTool
{
    protected const SECTION = SectionAccess::PLANS;

    protected const ABOUT = 'الفرصُ والأفكارُ التي ندرسها: درجةُ كلٍّ منها من 100، وما تدرّه وما تكلّفه في ورقة جدواها، وأشدُّ مخاطرها، وما لا نعرفه عنها. **استعملها لكلِّ سؤالٍ عن الفرص أو أيُّها أولى.**';

    protected const NOTE = '`score` = null يعني أن المعروفَ عنها أقلُّ من أن تُعطى درجة، وما ينقصها في `missing`: لا تكتب مكانَه رقماً ولا صفراً. و`gain_low` أقلُّ ما قدّره صاحبُها و`cost_high` أكثرُ ما قدّره: تقديرٌ لا مبلغٌ محصَّل، فقل ذلك. ولا تقل إن الأعلى درجةً هي القرار.';

    /** ما انتهى أمرُه لا يُسأل عن أولويته */
    private const CLOSED = ['مرفوضة', 'مُنجزة'];

    /** ما يُقرأ قبل الترتيب */
    private const READ = 200;

    public function key(): string
    {
        return 'hub_opportunities';
    }

    public function modules(): array
    {
        return ['okrs', 'ideas'];
    }

    protected function read(User $u, CompanyPick $c, array $args): AskToolResult
    {
        if (hub_field_mode($u, 'ideas', 'title') === 'hide') return AskToolResult::unavailable('عنوانُ الأفكار محجوبٌ عنك');
        $seesStatus = hub_field_mode($u, 'ideas', 'status') !== 'hide';
        $q = hub_scope(Idea::query(), 'ideas', $u);
        // من لا يرى الحالَ لا يعرف منها ما رُفض: تُقرأ كلُّها ويُقال ذلك
        if ($seesStatus) $q->where(fn ($w) => $w->whereNull('status')->orWhereNotIn('status', self::CLOSED));
        // ما لا ورقةَ لها شركتُه شركةُ مشروعه، وما لا مشروعَ له لا شركةَ له فيُقال في كلٍّ منها
        $q->where(fn ($w) => $w->whereNull('project_id')->orWhereIn('project_id', Project::withTrashed()->where(fn ($x) => $x->whereNull('company_id')->orWhere('company_id', $c->id))->select('id'))
            ->orWhereIn('id', OpportunityPaper::query()->where('company_id', $c->id)->select('idea_id')));
        $total = (clone $q)->count();
        $ideas = $q->orderByDesc('created_at')->orderBy('id')->limit(self::READ)->get()->toBase();
        $papers = ChanceDesk::papers($u, $ideas);
        // ورقتُها لشركةٍ أخرى من شركاته: تُسأل عنها هناك
        $ideas = $ideas->filter(fn (Idea $i) => ! isset($papers[$i->id]) || (string) $papers[$i->id]->company_id === $c->id)->values();
        $scores = ChanceDesk::scores($u, $ideas);
        $rank = fn (Idea $i) => [$scores[$i->id]['score'] === null, -(float) $scores[$i->id]['score'], -(float) $scores[$i->id]['coverage'], (string) $i->id];
        $ideas = $ideas->sort(fn (Idea $a, Idea $b) => $rank($a) <=> $rank($b))->values();
        $money = PlanAccess::seesMoney($u);

        $rows = $refs = [];
        foreach ($ideas as $i) {
            $p = $papers[$i->id] ?? null;
            $s = $scores[$i->id];
            $sum = fn (?string $n) => $p === null || $n === null || ! $money ? null : Money::group((string) PlanStanding::plain($n)) . ' ' . CurrencyCode::label((string) $p->currency);
            $rows[] = ['opportunity' => (string) $i->title, 'status' => $seesStatus ? $i->status : null, 'score' => $s['score'], 'known_part' => $s['coverage'] . '٪', 'missing' => implode('، ', $s['missing']) ?: null,
                'paper' => $p === null ? 'لا ورقةَ جدوى' : "النسخة {$p->version} في " . $p->created_at?->toDateString(), 'gain_low' => $sum($p?->gain_low), 'cost_high' => $sum($p?->cost_high), 'figures_from' => $money ? $p?->figures_from : null, 'risk' => $p?->risk,
                'unknown' => $p?->unknown, 'open_questions' => $p === null || count($rows) >= AskPolicy::MAX_ROWS_PER_TOOL ? null : (implode(' ', ChanceDesk::gaps($p, $i)) ?: null)];
            if (count($refs) < AskPolicy::MAX_ROWS_PER_TOOL) $refs[] = 'ideas:' . $i->id;
        }
        $link = route('innovation');
        $scored = count(array_filter($rows, fn (array $r) => $r['score'] !== null));

        return self::told($u, $c, $rows, [self::count('فرصٌ لها درجة', $scored, $link, 'المعروفُ عنها يكفي لدرجة'), self::count('فرصٌ لا يكفي ما نعرفه عنها', count($rows) - $scored, $link, 'ينقصها تقديرٌ أو ورقةُ جدوى أو دليل')],
            $refs, ['ideas', 'projects'], [$rows === [] ? 'لا فرصةَ مفتوحةً مسجَّلة.' : null, $seesStatus ? null : 'حالُ الأفكار محجوبٌ عنه: قد يكون بينها ما رُفض.', $money ? null : 'أرقامُ الدخل والكلفة محجوبةٌ عنه: قل ذلك.', $total > self::READ ? 'ولم يُقرأ إلا الأحدثُ منها لكثرتها.' : null]);
    }
}
