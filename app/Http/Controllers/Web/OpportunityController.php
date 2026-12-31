<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Idea;
use App\Models\User;
use App\Support\Insights\Decisions\Criteria;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Insights\Decisions\Weights;
use App\Support\Insights\Strategy\ChanceDesk;
use App\Support\Insights\Strategy\ChanceScore;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Insights\Strategy\PlanDesk;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** ورقةُ جدوى الفرصة من صفحة الفكرة: كتابتُها ودليلُها وما تصير إليه، وأوزانُ ترتيب الفرص */
class OpportunityController extends Controller
{
    private const WORDS = ['*.regex' => 'اكتب «:attribute» رقماً موجباً بلا فواصل آلاف، مثل 2500.000', '*.required' => 'اكتب «:attribute».', '*.required_with' => 'اختر «:attribute».', 'url.url' => 'اكتب رابطاً كاملاً يبدأ بـ https.'];

    private const NAMES = ['company_id' => 'الشركة', 'gain_low' => 'ما تدرّه', 'cost_high' => 'ما تكلّفه', 'months' => 'المدة', 'currency' => 'العملة', 'objective_id' => 'الهدف', 'risk_likelihood' => 'احتمال الخطر', 'risk_effect' => 'أثر الخطر', 'plan_id' => 'الخطة', 'why' => 'السبب'];

    public function act(Request $r, string $id)
    {
        /** @var User $u */
        $u = $r->user();
        abort_unless(hub_can($u, 'ideas', 'v') && PlanAccess::companyIds($u) !== [], 404);
        $i = hub_scope(Idea::query(), 'ideas', $u)->findOrFail($id);
        $read = fn (array $rules) => $r->validate($rules, self::WORDS, self::NAMES);
        $back = redirect()->to(route('m.show', ['ideas', $i->id]) . '#paper');

        switch (hub_str($r->input('do'))) {
            case 'paper':
                $num = ['nullable', 'string', StrategyController::NUMBER];
                $text = ['nullable', 'string', 'max:3000'];
                $grade = ['nullable', 'required_with:risk', Rule::in(array_keys(Criteria::GRADES))];
                $in = $read(['company_id' => ['required', 'uuid'], 'gain_low' => $num, 'cost_high' => $num, 'currency' => ['nullable', 'required_with:gain_low,cost_high', Rule::in(array_keys(PlanDesk::CURRENCIES))], 'months' => ['nullable', 'integer', 'min:1', 'max:120'],
                    'figures_from' => ['nullable', 'string', 'max:300'], 'serves' => ['nullable', 'in:goal,none'], 'objective_id' => ['nullable', 'required_if:serves,goal', 'uuid'], 'risk' => ['nullable', 'string', 'max:300'], 'risk_likelihood' => $grade, 'risk_effect' => $grade,
                    'known' => $text, 'unknown' => $text, 'find_out' => $text]);
                ChanceDesk::write($u, (string) $i->id, $in['company_id'], array_diff_key($in, ['company_id' => 1]));

                return $back->with('ok', 'حُفظت نسخةٌ جديدة من الورقة');
            case 'evidence':
                ChanceDesk::attach($u, $i, $read(StrategyController::EVIDENCE));

                return $back->with('ok', 'أُسند الدليل');
            case 'withdraw_evidence':
                Evidence::withdraw($u, 'ideas', (string) $i->id, hub_str($r->input('evidence')), (string) ChanceDesk::mustWrite($u, $i)->company_id);

                return $back->with('ok', 'سُحب الدليل');
            case 'initiative':
                $plan = ChanceDesk::toInitiative($u, (string) $i->id, $read(['plan_id' => ['required', 'uuid']])['plan_id']);

                return redirect()->to(route('strategy.edit', $plan->id) . '#initiatives')->with('ok', 'صارت الفرصةُ مبادرةً في المسودة. حدد مسؤولَها وموعدَها.');
            case 'decision':
                $d = ChanceDesk::toDecision($u, (string) $i->id);

                return redirect()->route('m.show', ['decisions', $d->id])->with('ok', 'سُجّل القرار. اكتب خياراته ودليله من هنا.');
        }
        abort(422);
    }

    public function weights(Request $r)
    {
        abort_unless(PlanAccess::companyIds($r->user()) !== [], 404);
        if ($r->filled('id')) {
            $yes = hub_str($r->input('do')) === 'approve';
            if ($yes && Weights::mayDecideNow($r->user(), ChanceScore::MODEL) && ($stop = hub_require_stepup())) return $stop;
            Weights::decide($r->user(), hub_str($r->input('id')), $yes, ChanceScore::MODEL);

            return back()->with('ok', $yes ? 'اعتُمدت الأوزان الجديدة' : 'رُفضت الأوزان المقترحة');
        }
        $in = $r->validate(['weights' => ['required', 'array'], 'why' => ['required', 'string', 'max:1000']], self::WORDS, self::NAMES);
        Weights::propose($r->user(), $in['weights'], $in['why'], ChanceScore::MODEL);

        return back()->with('ok', 'أُرسلت الأوزان، ويعتمدها شخص آخر');
    }
}
