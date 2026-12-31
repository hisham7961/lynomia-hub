<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AiOffice;
use App\Models\AiRun;
use App\Models\User;
use App\Support\Ai\Center\AiAccess;
use App\Support\Ai\Workforce\Door;
use App\Support\Ai\Workforce\OfficeKnowledge;
use App\Support\Ai\Workforce\Offices;
use App\Support\Ai\Workforce\Reviews;
use App\Support\Ai\Workforce\SkillBook;
use App\Support\Ai\Workforce\Staff;
use App\Support\Ai\Workforce\TrialDesk;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** **مهاراتُ الموظفين الرقميين ومعرفتُهم وتجربتُهم ومراجعةُ عملهم.** كلُّ قرارٍ في `Support\Ai\Workforce`، وهنا البابُ والردّ */
class AiWorkforceLearningController extends Controller
{
    private function user(): User
    {
        $u = auth()->user();
        abort_unless($u instanceof User && Door::open($u), 403, 'هذا القسم لمن يطّلع على مركز الذكاء أو يُسأل عن موظف رقمي');

        return $u;
    }

    /** @param array{ok:bool, why?:string} $r */
    private function said(array $r, string $ok): RedirectResponse
    {
        return $r['ok'] ? back()->with('ok', $ok) : back()->withInput()->with('err', $r['why'] ?? 'تعذّر ذلك');
    }

    /** الشركةُ المختارة ممّا له فيه شأن @param array<string, string> $companies */
    private function company(array $companies): string
    {
        $asked = request()->query('company');

        return is_string($asked) && isset($companies[$asked]) ? $asked : (string) array_key_first($companies);
    }

    public function skills()
    {
        $u = $this->user();
        $seen = Staff::visible($u);
        $companies = SkillBook::companies($u, $seen);
        $co = $this->company($companies);

        return view('ai.workforce_skills', ['sections' => AiAccess::sections($u), 'section' => 'workforce', 'companies' => $companies, 'co' => $co, 'skills' => $co === '' ? [] : SkillBook::of($u, $co, $seen),
            'missing' => SkillBook::missing(), 'decides' => $co !== '' && SkillBook::mayNotDecide($u, $co) === null]);
    }

    public function skillStop(Request $r, string $company, string $skill)
    {
        $u = $this->user();

        return $this->said(SkillBook::stop($u, $company, $skill, (string) $r->input('why')), 'أُوقفت. لا يقرأ بها أحد منهم في هذه الشركة من الآن.');
    }

    public function skillLift(Request $r, string $company, string $skill)
    {
        $u = $this->user();
        if (($no = SkillBook::mayNotDecide($u, $company)) !== null) return $this->said(['ok' => false, 'why' => $no], '');
        if ($resp = hub_require_stepup()) return $resp;

        return $this->said(SkillBook::lift($u, $company, $skill, (string) $r->input('why')), 'عادت المهارة لمن هي في شروطه.');
    }

    public function knowledge()
    {
        $u = $this->user();
        $companies = SkillBook::companies($u, Staff::visible($u));
        $co = $this->company($companies);
        $offices = Offices::visible($u)->where('company_id', $co);
        $all = $co !== '' && OfficeKnowledge::mayNotDecide($u, $co, null) === null;
        $mine = $offices->filter(fn (AiOffice $o) => OfficeKnowledge::mayNotDecide($u, $co, $o) === null);
        $asked = request()->query('article');
        $may = $all || $mine->isNotEmpty();

        return view('ai.workforce_knowledge', ['sections' => AiAccess::sections($u), 'section' => 'workforce', 'companies' => $companies, 'co' => $co, 'rows' => $co === '' ? [] : OfficeKnowledge::of($u, $co), 'may' => $may, 'wide' => $all,
            'offices' => $mine->pluck('name', 'id')->all(), 'choices' => $may ? OfficeKnowledge::choices($u, $co) : [], 'chosen' => $may && is_string($asked) ? OfficeKnowledge::preview($u, $co, $asked) : null]);
    }

    public function knowledgeApprove(Request $r)
    {
        $u = $this->user();
        $in = fn (string $k): string => is_string($r->input($k)) ? $r->input($k) : '';
        $o = $in('office') === '' ? null : Offices::find($u, $in('office')) ?? abort(404);
        if (($no = OfficeKnowledge::mayNotDecide($u, $in('company'), $o)) !== null) return $this->said(['ok' => false, 'why' => $no], '');
        if ($resp = hub_require_stepup()) return $resp;
        $res = OfficeKnowledge::approve($u, $in('company'), $o, $in('article'), $in('seal'), $in('until'));

        return $res['ok'] ? redirect()->route('ai.workforce.knowledge', ['company' => $in('company')])->with('ok', 'اعتُمدت. يقرؤها من في شروطه «معرفة المكتب المعتمدة».') : $this->said($res, '');
    }

    public function knowledgeWithdraw(Request $r, string $knowledge)
    {
        $u = $this->user();

        return $this->said(OfficeKnowledge::withdraw($u, OfficeKnowledge::find($u, $knowledge) ?? abort(404), (string) $r->input('why')), 'سُحبت. لا يقرؤها أحد منهم من الآن.');
    }

    public function tryOut(string $deployment)
    {
        $u = $this->user();
        $res = TrialDesk::run($u, Staff::find($u, $deployment) ?? abort(404));

        return $this->said($res, isset($res['trial']) ? 'انتهت التجربة: نجح ' . $res['trial']->passed . ' من ' . $res['trial']->total . '.' : '');
    }

    /** بابُها المهمّةُ لا القسم: المراجعُ زميلٌ يراها، وقد لا يكون له في مركز الذكاء شيء */
    public function review(Request $r, string $run)
    {
        $u = $r->user();
        abort_if(! $u instanceof User || hub_is_client($u), 404);

        return $this->said(Reviews::write($u, AiRun::query()->with('deployment')->findOrFail($run), (string) $r->input('verdict'), is_string($r->input('fault')) ? $r->input('fault') : null, (string) $r->input('note')), 'حُفظت مراجعتك، ويراها من يقرر.');
    }
}
