<?php

namespace App\Http\Controllers\Web;

use App\Models\Strategy\Improvement;
use App\Support\Insights\Strategy\Market\RivalDesk;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Insights\Strategy\Worth\Stage;
use App\Support\Insights\Strategy\Worth\Work;
use App\Support\Insights\Strategy\Worth\WorthBook;
use App\Support\Insights\Strategy\Worth\WorthDesk;
use App\Support\Security\StepUp;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** قيمةُ التحسينات. المنطقُ في `App\Support\Insights\Strategy\Worth` */
class WorthController extends StrategySectionController
{
    protected const SECTION = SectionAccess::VALUE;

    protected const NAMES = ['name' => 'اسم التحسين', 'on' => 'السجل', 'gauge' => 'المقياس', 'days' => 'أيام القياس', 'expected' => 'كم ننتظر', 'note' => 'السبب', 'why' => 'السبب', 'amount' => 'القيمة', 'cost' => 'الكلفة', 'cost_currency' => 'عملة الكلفة', 'beside' => 'ما حدث غيره', 'lesson' => 'ما تعلّمناه'];

    /** قواعدُ الكتابة، يقرؤها الجوال @return array<string, list<mixed>> */
    public static function rules(string $of): array
    {
        $number = 'regex:/^\d{1,15}(\.\d{1,6})?$/';
        $hope = ['expected' => ['nullable', 'string', $number], 'note' => ['nullable', 'string', 'max:600']];

        return match ($of) {
            'open' => ['name' => ['required', 'string', 'max:160'], 'on' => ['required', 'string', 'regex:/^(' . implode('|', array_keys(Work::KINDS)) . '):[0-9a-f-]{36}$/i'], 'gauge' => ['required', 'string', 'max:80'], 'days' => ['required', Rule::in(array_keys(WorthDesk::DAYS))]] + $hope,
            'expect' => ['expected' => ['required', 'string', $number]] + $hope,
            'learn' => ['lesson' => ['required', 'string', 'max:600']],
            'drop' => ['why' => ['required', 'string', 'max:300']],
            'attest' => ['amount' => ['required', 'string', 'regex:/^-?\d{1,15}(\.\d{1,6})?$/'], 'cost' => ['nullable', 'string', 'regex:/^\d{1,14}(\.\d{1,3})?$/'], 'cost_currency' => ['nullable', Rule::in(RivalDesk::CURRENCIES)], 'beside' => ['required', 'string', 'max:2000'], 'note' => ['nullable', 'string', 'max:600'], 'seen' => ['required', 'string', 'size:64']],
            default => throw new \InvalidArgumentException($of),
        };
    }

    public function index(Request $r)
    {
        $u = $this->reader($r);
        [$companies, $company] = $this->companies($r, $u);
        $writes = $company !== null && SectionAccess::mayWrite(self::SECTION, $u, $company);
        [$module, $record] = explode(':', hub_str($r->input('on')), 2) + [1 => ''];

        return view('value.index', ['companies' => $companies, 'company' => $company, 'mayWrite' => $writes, 'attests' => hub_flag($u, 'approve') && $writes, 'on' => "{$module}:{$record}", 'lessons' => $writes ? WorthBook::lessons($u, (string) $company) : [],
            'choices' => $writes ? WorthBook::choices($u, (string) $company, $module, $record) : ['records' => [], 'cut' => false, 'gauges' => []]] + ($company === null ? ['groups' => [], 'counts' => [], 'more' => 0] : WorthBook::all($u, $company)));
    }

    public function show(Request $r, string $id)
    {
        $u = $this->reader($r);
        $i = WorthBook::one($u, $id);

        return view('value.show', ['i' => WorthBook::page($u, $i), 'mayWrite' => SectionAccess::mayWrite(self::SECTION, $u, $i->company_id), 'confirmed' => StepUp::fresh(), 'mayTask' => hub_can($u, 'tasks', 'a')]);
    }

    public function act(Request $r)
    {
        $u = $this->reader($r);
        $do = hub_str($r->input('do'));
        if ($do === 'open') {
            [, $company] = $this->companies($r, $u);
            abort_if($company === null, 404);
            $in = $this->read($r, self::rules('open'));
            [$module, $record] = explode(':', $in['on'], 2);

            return $this->back(WorthDesk::open($u, $company, ['module' => $module, 'record' => $record] + $in), 'كُتب خطُّ الأساس. يُقرأ المقياسُ من جديد بعد التنفيذ بأيامه.');
        }
        $i = WorthBook::one($u, $this->read($r, ['improvement' => ['required', 'uuid']])['improvement']);
        switch ($do) {
            case 'expect':
                WorthDesk::expect($u, $i, $this->read($r, self::rules('expect')));

                return $this->back($i, 'حُفظ ما ننتظره');
            case 'drop':
                WorthDesk::drop($u, $i, $this->read($r, self::rules('drop'))['why']);

                return $this->back($i, 'تُرك التحسين، ويبقى ما كُتب عنه');
            case 'learn':
                WorthDesk::learn($u, $i, $this->read($r, self::rules('learn'))['lesson']);

                return $this->back($i, 'حُفظ. يظهر لمن يعلّق تحسيناً بعده.');
            case 'measure':
                WorthDesk::measure($u, $i);

                return $this->back($i, Stage::of($i)->name === 'measured' ? 'قُرئ المقياس. ينتظر تصديقاً.' : 'قُرئ المقياس، ورقمُه لم يتغيّر.');
            case 'attest':
                WorthDesk::demandAttest($u, $i);
                if ($stop = hub_require_stepup()) return $stop;
                $in = $this->read($r, self::rules('attest'));
                WorthDesk::attest($u, $i, $in, $in['seen']);

                return $this->back($i, 'صُدِّقت القيمةُ باسمك');
            case 'task':
                return $this->back($i, WorthDesk::task($u, $i)['created'] ? 'فُتحت مهمةٌ لقياس هذا التحسين' : 'له مهمةٌ مفتوحة من قبل');
            default:
                abort(422);
        }
    }

    private function back(Improvement $i, string $said)
    {
        return redirect()->to(route('value.show', $i->id))->with('ok', $said);
    }
}
