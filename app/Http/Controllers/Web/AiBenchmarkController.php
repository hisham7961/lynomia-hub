<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AiBenchmarkRun;
use App\Support\Ai\Benchmark\Advice;
use App\Support\Ai\Benchmark\Questions;
use App\Support\Ai\Benchmark\Runs;
use App\Support\Ai\Benchmark\Score;
use App\Support\Ai\Benchmark\Tally;
use App\Support\Ai\Center\AiAccess;
use App\Support\Ai\Workforce\Money;
use App\Support\Platform\SchemaCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** **قياسُ النماذج** (C-054): يُقرأ بباب الكلفة. والبدءُ والميزانيّةُ والإيقافُ وقبولُ الاقتراح للمالك وحدَه بهويّةٍ طازجة. */
class AiBenchmarkController extends Controller
{
    public function index(Request $r)
    {
        AiAccess::gateCost();
        abort_unless(SchemaCache::hasTable('ai_benchmark_runs'), 404);
        $runs = AiBenchmarkRun::recent(6);
        $latest = $runs->get(0);
        $asked = hub_str($r->query('run', ''));
        $run = $asked === '' ? $latest : (AiBenchmarkRun::query()->whereKey($asked)->first() ?? abort(404));
        $cases = $run?->cases()->with('model')->get() ?? collect();

        return view('ai.benchmark', [
            'sections' => AiAccess::sections(), 'section' => 'benchmark',
            'owner' => hub_is_owner(), 'runs' => $runs, 'run' => $run, 'cases' => $cases,
            'tally' => Tally::of($cases), 'questions' => Questions::ALL, 'measures' => Score::MEASURES,
            'spent' => $run === null ? 0 : ($run->spent_micro ?? Runs::spent($run)), 'ranks' => Runs::ranks(),
            // الاقتراحُ من أحدثِ جولةٍ وحدَها: ما قبلها يُقرأ ولا يُبنى عليه
            'advice' => $run !== null && $run->is($latest) && ! in_array($run->state, AiBenchmarkRun::OPEN, true) ? Advice::of($run) : null,
            'offer' => Runs::open() === null && hub_is_owner() ? Runs::offer() : [],
        ]);
    }

    public function store(Request $r)
    {
        if ($resp = $this->owner()) return $resp;
        $budget = Money::micro(hub_str($r->input('budget')));
        if ($budget === null) return back()->withInput()->withErrors(['budget' => 'اكتب ميزانية بالدولار، مثل 0.50.']);
        $why = Runs::start($r->user(), (array) $r->input('models', []), $budget);

        return $why === null ? redirect()->route('ai.benchmark')->with('ok', 'بدأ القياس. تُسأل النماذج على دفعات كل خمس دقائق، وتظهر النتائج هنا أولاً بأول.')
            : back()->withInput()->withErrors(['models' => $why]);
    }

    public function raise(Request $r, AiBenchmarkRun $run)
    {
        if ($resp = $this->owner()) return $resp;
        $budget = Money::micro(hub_str($r->input('budget')));
        $why = $budget === null ? 'اكتب ميزانية بالدولار، مثل 0.50.' : Runs::raise($run, $budget);

        return $why === null ? back()->with('ok', 'رُفعت الميزانية، ويُكمل القياس من حيث وقف.') : back()->withInput()->withErrors(['budget' => $why]);
    }

    public function stop(AiBenchmarkRun $run)
    {
        if ($resp = $this->owner()) return $resp;

        return back()->with('ok', Runs::stop($run) ? 'أُوقف القياس. تبقى نتائج ما سُئل.' : 'كان القياس قد انتهى.');
    }

    public function accept(Request $r, AiBenchmarkRun $run)
    {
        if ($resp = $this->owner()) return $resp;
        abort_unless($run->is(AiBenchmarkRun::latestOne()), 409, 'هذا الاقتراح من قياس أقدم.');
        $why = Advice::accept($run, hub_str($r->input('digest')));

        return $why === null ? back()->with('ok', 'تغيّر ترتيب سلسلة «اسأل Hub».') : back()->withErrors(['digest' => $why]);
    }

    private function owner(): RedirectResponse|\Symfony\Component\HttpFoundation\Response|null
    {
        abort_unless(hub_is_owner(), 403, 'قياس النماذج ينفق مالاً ويغيّر ترتيبها، فهو للمالك وحده.');

        return hub_require_stepup();
    }
}
