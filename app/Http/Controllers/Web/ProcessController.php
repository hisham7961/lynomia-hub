<?php

namespace App\Http\Controllers\Web;

use App\Support\Insights\Strategy\Flow\Collecting;
use App\Support\Insights\Strategy\Flow\FlowBook;
use App\Support\Insights\Strategy\Flow\FlowDesk;
use App\Support\Insights\Strategy\Flow\OrderFlows;
use App\Support\Insights\Strategy\Flow\Stages;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\Counted;
use App\Support\Platform\Digits;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** أين يقف العمل. الحسابُ في `App\Support\Insights\Strategy\Flow` */
class ProcessController extends StrategySectionController
{
    protected const SECTION = SectionAccess::VALUE;

    protected const NAMES = ['company' => 'الشركة', 'module' => 'العملية', 'stage' => 'المرحلة', 'limits' => 'المهل'];

    /** قواعدُ الكتابة، يقرؤها الجوال @return array<string, list<mixed>> */
    public static function rules(string $of): array
    {
        $place = ['company' => ['required', 'uuid'], 'module' => ['required', 'string', Rule::in(array_keys(Stages::ALL))]];
        $days = ['nullable', 'integer', 'min:1', 'max:' . FlowDesk::MOST];

        return $place + match ($of) {
            'limits' => ['limits' => ['required', 'array', 'max:20'], 'limits.*' => ['array:stage,days,was'], 'limits.*.stage' => ['required', 'string', 'max:60', 'distinct'], 'limits.*.days' => $days, 'limits.*.was' => $days],
            'task' => ['stage' => ['required', 'string', 'max:60']],
            default => throw new \InvalidArgumentException($of),
        };
    }

    public function index(Request $r)
    {
        $u = $this->reader($r);
        [$companies, $company] = $this->companies($r, $u);
        $days = $this->days($r);

        return view('processes.index', ['companies' => $companies, 'company' => $company, 'days' => $days, 'collecting' => $company === null ? null : Collecting::of($u, $company), 'ways' => $company === null ? [] : OrderFlows::of($u, $company), 'reads' => $company !== null && FlowBook::open($u, $company) !== [], 'processes' => $company === null ? [] : FlowBook::all($u, $company, $days)]);
    }

    public function show(Request $r, string $module)
    {
        $u = $this->reader($r);
        [$companies, $company] = $this->companies($r, $u);
        abort_if($company === null, 404);
        $days = $this->days($r);

        return view('processes.show', ['companies' => $companies, 'company' => $company, 'days' => $days, 'p' => FlowBook::one($u, $company, $module, $days), 'mayWrite' => SectionAccess::mayWrite(self::SECTION, $u, $company), 'mayTask' => hub_can($u, 'tasks', 'a')]);
    }

    public function act(Request $r)
    {
        $u = $this->reader($r);
        $do = hub_str($r->input('do'));
        abort_unless(in_array($do, ['limits', 'task'], true), 422);
        if (is_array($typed = $r->input('limits'))) {
            foreach ($typed as $i => $l) if (is_array($l) && is_string($l['days'] ?? null)) $typed[$i]['days'] = trim(Digits::latin($l['days']));
            $r->merge(['limits' => $typed]);
        }
        $in = $this->read($r, self::rules($do), ['limits.*.days.*' => 'اكتب المهلةَ بالأيام، من 1 إلى ' . FlowDesk::MOST . '، أو اتركها فارغة.']);
        if ($do === 'limits') {
            $n = FlowDesk::limits($u, $in['company'], $in['module'], array_values(array_map(fn (array $l) => ['stage' => $l['stage'], 'days' => self::number($l['days'] ?? null), 'was' => self::number($l['was'] ?? null)], $in['limits'])));
            $said = $n ? 'حُفظت ' . Counted::of($n, 'limit') : 'لم تتغيّر مهلة';
        } else {
            $said = FlowDesk::task($u, $in['company'], $in['module'], $in['stage'])['created'] ? 'فُتحت مهمةٌ لما جاوز المهلة' : 'لهذه المرحلة مهمةٌ مفتوحة من قبل';
        }

        return redirect()->to(route('processes.show', [$in['module'], 'company' => $in['company']]))->with('ok', $said);
    }

    private function days(Request $r): int
    {
        $days = (int) hub_str($r->input('days'));

        return isset(FlowBook::DAYS[$days]) ? $days : 90;
    }

    private static function number(mixed $typed): ?int
    {
        return blank($typed) ? null : (int) $typed;
    }
}
