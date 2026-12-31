<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Fabric\Figures\StoreSales;
use App\Support\Insights\Sales\SalesFollowUp;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Commerce\ProductClasses;
use App\Support\Metrics\Commerce\Warm;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesDays;
use App\Support\Metrics\SalesEvidence;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Reports\Charts\DayGrid;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * مبيعاتُ الشركة: ما الذي تغيّر، وما الذي صنعه، ومن أين الرقم، وأيُّ مستنداتٍ خلفه.
 * الحسابُ كلُّه في `SalesMetrics`، وهنا الاختيارُ والعرض.
 */
class CompanySalesController extends Controller
{
    public function index(Request $r, StoreSales $stores)
    {
        $companies = $this->companies();
        $pick = SalesScreen::filters($r->query(), $companies, is_string($c = session('hub.company')) ? $c : null, $names = MirrorScope::seesCustomers($r->user()));
        abort_if($pick === null, 404);
        ['f' => $f, 'bad' => $bad] = $pick;
        // داخلَ قناةٍ: ما يخصّ الشركةَ كلَّها (المتابعةُ والأيّامُ والمتاجر) لا يُعرض تحت رقمها
        if (($within = SalesScreen::within($r->user(), $r->query(), $f)) !== null) $f = ['within' => $within['key'], 'by' => $f['by'] === 'channel' ? 'product' : $f['by']] + $f;
        $a = SalesScreen::answer($r->user(), $f);
        $next = $a === null || $within !== null ? null : SalesFollowUp::state($r->user(), $a);
        $byDay = $a?->current === null || $within !== null ? null : SalesDays::for($r->user(), $f['company'], MetricRegistry::get($f['metric']));

        return view('companysales.index', ['next' => $next, 'byDay' => $byDay === null ? null : $byDay + ['grid' => DayGrid::of($byDay['days'], $byDay['from'], $byDay['to'])], 'people' => $next['can_decide'] ?? false ? SalesFollowUp::assignable($f['company']) : [],
            'companies' => $companies, 'f' => $f, 'bad' => $bad,
            // بجانب المفوتر لا فوقه: للأيّام التي عُرض رقمُها هنا
            'within' => $within, 'stores' => $a?->current === null || $within !== null ? null : $stores->beside($r->user(), $f['company'], $a->period->from(), $a->period->to()),
            'a' => $a?->toArray(), 'bars' => self::bars($a?->toArray()), 'money' => fn (?string $v, bool $sign = false) => $v === null ? '—' : Money::group($v, $sign),
            'cur' => $a?->currency === null ? '' : CurrencyCode::label($a->currency), 'def' => $def = MetricRegistry::get($f['metric']), 'dims' => array_values(array_diff($def->dimensionsFor($names), $within === null ? [] : ['channel'])),
            'stock' => $f['by'] === 'product' && MirrorScope::areaCompanies('stock', $r->user(), [$f['company']]) !== []]);
    }

    /** تصنيفُ الأصناف ABC: القائمةُ خلف كلِّ فئة */
    public function classes(Request $r)
    {
        [$companies, $company] = CompanyCustomersController::choose($r, $this->companies());
        abort_if($company === '', 404);
        Warm::opened('classes', $company);
        $c = ProductClasses::forReader($r->user(), $company);
        $class = isset($c['classes'][$k = SalesScreen::word($r->query(), 'class')]) ? $k : '';
        $of = $class === '' ? $c['entries'] : array_filter($c['entries'], fn (array $e) => $e['class'] === $class);
        $page = max(1, $r->integer('page', 1));
        $rows = array_slice($of, ($page - 1) * 50, 50, true);
        $names = ProductClasses::labels($r->user(), $company, array_keys($rows));

        return view('companysales.classes', ['c' => $c, 'class' => $class, 'company' => $company, 'companyName' => $companies[$company], 'sum' => $class === '' ? $c['total'] : $c['classes'][$class]['amount'], 'cur' => $c['currency'] === null ? '' : CurrencyCode::label($c['currency']),
            'rows' => (new LengthAwarePaginator(array_map(fn (string $k, array $e) => ['key' => $k, 'name' => $names[$k]] + $e, array_keys($rows), array_values($rows)), count($of), 50, $page))->withPath(route('companysales.classes'))->appends(array_filter(['company' => $company, 'class' => $class])),
            'stock' => MirrorScope::areaCompanies('stock', $r->user(), [$company]) !== []]);
    }

    /** المهمّةُ بقرار إنسان — اعتماداً لاقتراح الراصد أو من رقمٍ منخفضٍ يراه */
    public function followUp(Request $r)
    {
        $d = $r->validate(SalesScreen::followUpRules());
        abort_unless(isset($this->companies()[$d['company']]), 404);
        abort_if(($q = SalesScreen::question($d)) === null, 404);
        $res = SalesFollowUp::open($r->user(), $q, $d);
        if (! $res['ok']) return back()->withInput()->with('err', 'لم تُنشأ المهمّة: ' . $res['why']);
        if (! hub_scope(\App\Models\Task::query(), 'tasks')->whereKey($res['task']->id)->exists()) return back()->with('ok', 'لهذا الانخفاض مهمّةٌ عند زميلٍ لك');

        return redirect()->route('m.show', ['tasks', $res['task']->id])->with('ok', $res['created'] ? 'أُنشئت مهمّةُ المتابعة' : 'لهذا الانخفاض مهمّةٌ مفتوحة، وهذه هي');
    }

    public function rejectFollowUp(Request $r)
    {
        $d = $r->validate(['company' => ['required', 'string'], 'reason' => ['required', 'string', 'max:290']], ['reason.required' => 'اكتب سببَ الرفض']);
        abort_unless(isset($this->companies()[$d['company']]), 404);
        $res = SalesFollowUp::reject($r->user(), $d['company'], $d['reason']);

        return back()->with($res['ok'] ? 'ok' : 'err', $res['ok'] ? 'رُفض الاقتراح، ولن يعود لهذا الانخفاض نفسِه' : 'لم يُرفض: ' . $res['why']);
    }

    public function evidence(Request $r)
    {
        $companies = $this->companies();
        $company = SalesScreen::word($r->query(), 'company');
        abort_unless(isset($companies[$company]) && MetricRegistry::has(SalesScreen::word($r->query(), 'metric')), 404);
        try {
            $range = DateRange::of(SalesScreen::word($r->query(), 'from'), SalesScreen::word($r->query(), 'to'));
            $e = SalesEvidence::page($r->user(), SalesScreen::word($r->query(), 'metric'), $company, $range,
                SalesScreen::word($r->query(), 'group') !== '' ? SalesScreen::word($r->query(), 'by') : null, SalesScreen::word($r->query(), 'group') !== '' ? SalesScreen::word($r->query(), 'group') : null, max(1, $r->integer('page', 1)), SalesScreen::word($r->query(), 'within') ?: null);
        } catch (\InvalidArgumentException) {
            abort(404);
        }
        abort_if($e === null, 404);
        $e['rows']->withPath(route('companysales.evidence'))->appends($r->except('page'));

        return view('companysales.evidence', $e + ['company' => $companies[$company], 'range' => $range, 'def' => MetricRegistry::get(SalesScreen::word($r->query(), 'metric')),
            'back' => self::back($r, $company, $range)]);
    }

    /** إلى الأرقام كما كانت معروضة (`view`)، وإلا إلى فترة المستندات */
    private static function back(Request $r, string $company, DateRange $range): string
    {
        parse_str(SalesScreen::word($r->query(), 'view'), $was);
        $was = array_filter(array_intersect_key($was, array_flip(['period', 'from', 'to', 'span', 'compare', 'by', 'within'])), 'is_string');

        return route('companysales.index', ['company' => $company, 'metric' => SalesScreen::word($r->query(), 'metric')]
            + ($was !== [] ? $was : ['period' => 'custom', 'from' => $range->from(), 'to' => $range->to()]));
    }

    /** @return array<string, string> معرّفُ الشركة ⇒ اسمُها، ممّا تُقرأ أرقامُه لهذا القارئ */
    private function companies(): array
    {
        $why = MirrorScope::denied(auth()->user());
        abort_if($why !== null, 403, (string) $why);

        return SalesScreen::companies(auth()->user());
    }

    /**
     * أطوالُ الأعمدة نسباً مئويّةً نصّاً: مجموعةُ الفترتين بمقياسٍ، والمساهماتُ بمقياسٍ واحدٍ حول الصفر.
     *
     * @return array{current: string, previous: string, groups: list<string>}
     */
    private static function bars(?array $a): array
    {
        if ($a === null || $a['current'] === null) return ['current' => '0', 'previous' => '0', 'groups' => []];
        $size = fn (?string $v) => BigDecimal::of($v ?? '0')->abs();
        $pct = fn (BigDecimal $v, BigDecimal $max) => $max->isZero() ? '0' : (string) $v->multipliedBy(100)->dividedBy($max, 2, RoundingMode::HalfUp);
        $max = $size($a['current'])->isGreaterThan($size($a['previous'])) ? $size($a['current']) : $size($a['previous']);
        $deltas = array_map(fn ($g) => $size($g['delta']), $a['groups']);
        $top = array_reduce($deltas, fn ($m, $d) => $d->isGreaterThan($m) ? $d : $m, BigDecimal::zero());

        return ['current' => $pct($size($a['current']), $max), 'previous' => $pct($size($a['previous']), $max), 'groups' => array_map(fn ($d) => $pct($d, $top), $deltas)];
    }
}
