<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Decision;
use App\Support\Insights\Decisions\Criteria;
use App\Support\Insights\Decisions\DecisionCase;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Insights\Decisions\Weights;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** أفعالُ قضية القرار من صفحة سجلّه. المنطقُ في `App\Support\Insights\Decisions` */
class DecisionCaseController extends Controller
{
    /** رقمٌ عشري نصّاً، بثلاث منازل كعموده */
    private const NUMBER = ['nullable', 'string', 'regex:/^-?\d{1,14}(\.\d{1,3})?$/'];

    private const WORDS = ['*.regex' => 'اكتب «:attribute» رقماً بلا فواصل آلاف، مثل 2500.000', '*.required' => 'اكتب «:attribute».',
        'review_on.after' => 'اختر يوم مراجعة قادماً.', 'url.url' => 'اكتب رابطاً كاملاً يبدأ بـ https.'];

    private const NAMES = ['name' => 'الخيار', 'gain' => 'الصافي المتوقع', 'worst' => 'الصافي في الحالة السيئة', 'cash_need' => 'النقد اللازم',
        'cash_available' => 'النقد المتوفر', 'measure' => 'المقياس', 'before_value' => 'القيمة الآن', 'expected_value' => 'القيمة المتوقعة',
        'review_on' => 'يوم المراجعة', 'tolerance' => 'الهامش', 'actual' => 'القيمة الفعلية', 'why' => 'السبب', 'option' => 'الخيار',
        'risk' => 'أشد المخاطر', 'risk_likelihood' => 'احتمال الخطر', 'risk_effect' => 'أثر الخطر'];

    public function act(Request $r, string $id)
    {
        $user = $r->user();
        abort_unless(hub_can($user, 'decisions', 'v'), 403);
        $d = hub_scope(Decision::query(), 'decisions')->findOrFail($id);
        abort_unless(DecisionCase::mayWrite($user), 403, 'الكتابة في قضية القرار تتطلب صلاحية تعديله');
        $do = hub_str($r->input('do'));
        if ($do === 'agree' && DecisionCase::mayAgree($user, $d) && ($stop = hub_require_stepup())) return $stop;

        $said = match ($do) {
            'option'   => $this->option($r, $d),
            'drop'     => $this->drop($r, $d),
            'plan'     => $this->plan($r, $d),
            'choose'   => $this->choose($r, $d),
            'agree'    => $this->agree($r, $d),
            'reopen'   => $this->reopen($r, $d),
            'outcome'  => $this->outcome($r, $d),
            'evidence' => $this->evidence($r, $d),
            'withdraw' => $this->withdraw($r, $d),
            default    => abort(422),
        };

        return redirect()->to(route('m.show', ['decisions', $d->id]) . '#case')->with('ok', $said);
    }

    public function weights(Request $r)
    {
        if ($r->filled('id')) {
            $yes = hub_str($r->input('do')) === 'approve';
            if ($yes && Weights::mayDecideNow($r->user()) && ($stop = hub_require_stepup())) return $stop;
            Weights::decide($r->user(), hub_str($r->input('id')), $yes);

            return back()->with('ok', $yes ? 'اعتُمدت الأوزان الجديدة' : 'رُفضت الأوزان المقترحة');
        }
        $in = $this->read($r, ['weights' => ['required', 'array'], 'why' => ['required', 'string', 'max:1000']]);
        Weights::propose($r->user(), $in['weights'], $in['why']);

        return back()->with('ok', 'أُرسلت الأوزان، ويعتمدها شخص آخر');
    }

    private function option(Request $r, Decision $d): string
    {
        $in = $this->read($r, ['name' => ['required', 'string', 'max:200'], 'note' => ['nullable', 'string', 'max:2000'],
            'gain' => self::NUMBER, 'worst' => self::NUMBER, 'cash_need' => self::NUMBER,
            'risk' => ['nullable', 'string', 'max:300'],
            'risk_likelihood' => ['nullable', 'required_with:risk', Rule::in(array_keys(Criteria::GRADES))],
            'risk_effect' => ['nullable', 'required_with:risk', Rule::in(array_keys(Criteria::GRADES))]]
            + array_map(fn ($said) => ['nullable', Rule::in(array_keys($said))], Criteria::STATED));
        DecisionCase::draft($r->user(), $d, fn ($round) => DecisionCase::saveOption($round, hub_str($r->input('option')) ?: null, $in));

        return 'حُفظ الخيار';
    }

    private function drop(Request $r, Decision $d): string
    {
        DecisionCase::draft($r->user(), $d, fn ($round) => DecisionCase::dropOption($round, hub_str($r->input('option'))));

        return 'حُذف الخيار';
    }

    private function plan(Request $r, Decision $d): string
    {
        $in = $this->read($r, ['currency' => ['nullable', 'string', 'max:20'], 'cash_available' => self::NUMBER,
            'measure' => ['nullable', 'string', 'max:200'], 'measure_unit' => ['nullable', 'string', 'max:40'],
            'before_value' => self::NUMBER, 'expected_value' => self::NUMBER, 'higher_is_better' => ['nullable', 'boolean'],
            'tolerance' => ['nullable', 'numeric', 'min:0', 'max:100'], 'review_on' => ['nullable', 'date_format:Y-m-d', 'after:today']]);
        // ما لم يرسله النموذج يبقى، وما أُرسل فارغاً يُمحى إلا ما له قيمة ابتدائية
        $in = array_filter($in, fn ($v, $k) => $v !== null || ! in_array($k, ['tolerance', 'higher_is_better', 'currency'], true), ARRAY_FILTER_USE_BOTH);
        DecisionCase::draft($r->user(), $d, function ($round) use ($in, $d) {
            $round->update($in);
            hub_audit(DecisionCase::AUDIT_ACTION, 'decisions', $d->id, 'المتوقع: ' . $d->title, ['after' => $in]);
        });

        return 'حُفظ المتوقع';
    }

    private function choose(Request $r, Decision $d): string
    {
        $in = $this->read($r, ['option' => ['required', 'uuid'], 'why' => ['required', 'string', 'max:2000']]);
        DecisionCase::draft($r->user(), $d, function ($round) use ($in, $d) {
            $one = $round->options()->findOrFail($in['option']);
            $round->update(['chosen_option_id' => $one->id, 'chosen_why' => $in['why']]);
            hub_audit(DecisionCase::AUDIT_ACTION, 'decisions', $d->id, 'اختيار: ' . $one->name);
        });

        return 'سُجّل الاختيار';
    }

    private function agree(Request $r, Decision $d): string
    {
        DecisionCase::agree($r->user(), $d);

        return 'اعتُمد القرار، وتُراجَع نتيجته في يومها';
    }

    private function reopen(Request $r, Decision $d): string
    {
        DecisionCase::reopen($r->user(), $d, $this->read($r, ['why' => ['required', 'string', 'max:2000']])['why']);

        return 'فُتحت جولة جديدة، وبقيت السابقة كما اعتُمدت';
    }

    private function outcome(Request $r, Decision $d): string
    {
        $in = $this->read($r, ['actual' => ['required', 'string', self::NUMBER[2]], 'unit' => ['nullable', 'string', 'max:40'], 'note' => ['nullable', 'string', 'max:2000']]);
        $round = DecisionCase::outcome($r->user(), $d, $in['actual'], $in['unit'] ?? null, $in['note'] ?? null);

        return 'سُجّلت النتيجة: ' . DecisionCase::OUTCOMES[$round->outcome];
    }

    private function evidence(Request $r, Decision $d): string
    {
        $in = $this->read($r, ['option' => ['nullable', 'uuid'], 'role' => ['required', Rule::in(array_keys(Evidence::ROLES))],
            'kind' => ['required', Rule::in(array_keys(Evidence::KINDS))], 'link' => ['nullable', 'string', 'max:500'], 'field' => ['nullable', 'string', 'max:60'],
            'statement' => ['nullable', 'string', 'max:2000'], 'url' => ['nullable', 'url:http,https', 'max:500'],
            'seen_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'], 'valid_until' => ['nullable', 'date_format:Y-m-d']]);
        $option = $in['option'] ?? null;
        abort_if($option && ! DecisionCase::current($d->id)?->options()->whereKey($option)->exists(), 404);
        Evidence::attach($r->user(), 'decisions', $d, ['option_id' => $option] + $in);

        return 'أُسند الدليل';
    }

    private function withdraw(Request $r, Decision $d): string
    {
        Evidence::withdraw($r->user(), 'decisions', $d->id, hub_str($r->input('evidence')));

        return 'سُحب الدليل';
    }

    /** @param  array<string, mixed>  $rules */
    private function read(Request $r, array $rules): array
    {
        return $r->validate($rules, self::WORDS, self::NAMES);
    }
}
