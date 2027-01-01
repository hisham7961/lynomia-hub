<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AiDeployment;
use App\Models\AiVoice;
use App\Models\User;
use App\Support\Ai\Workforce\Mandates;
use App\Support\Ai\Workforce\Staff;
use App\Support\Ai\Workforce\Voices;
use App\Support\Platform\Counted;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** **رأيُ الموظفين الرقميين في قرار، وورقتُهم لاجتماع، وتفويضُ المالك.** كلُّ قرارٍ في `Support\Ai\Workforce`، وهنا البابُ والردّ */
class AiWorkforceVoiceController extends Controller
{
    private function user(): User
    {
        $u = auth()->user();
        abort_unless($u instanceof User && ! hub_is_client($u), 403);

        return $u;
    }

    /** @param array{ok:bool, why?:string} $r */
    private function said(array $r, string $ok): RedirectResponse
    {
        return $r['ok'] ? back()->with('ok', $ok) : back()->withInput()->with('err', $r['why'] ?? 'تعذّر ذلك');
    }

    public function ask(Request $r, string $module, string $record)
    {
        $u = $this->user();
        abort_unless(hub_can($u, 'tasks', 'a'), 403, 'لا تملك إنشاء المهام مباشرة');   // الحقُّ قبل البحث: السؤالُ مهمّةٌ تُنشأ
        $row = Voices::record($u, $module, $record);
        abort_if($row === null, 404);
        $res = Voices::ask($u, $module, $row, $r->only(['employees', 'cap', 'question', 'project']));

        return $this->said($res, 'سُئل ' . Counted::of((int) ($res['asked'] ?? 0), 'digital') . '. يظهر ما يكتبه كل واحد هنا حين يفرغ منه.');
    }

    public function adopt(Request $r, string $voice)
    {
        $u = $this->user();
        abort_unless(hub_can($u, 'meetings', 'e') && hub_can($u, 'decisions', 'a'), 403, 'يقرّه من يعدّل الاجتماعات وينشئ القرارات');
        $v = Voices::ready() ? AiVoice::query()->find($voice) : null;
        abort_if($v === null || Voices::record($u, $v->module, $v->record_id) === null, 404);

        return $this->said(Voices::adopt($u, $v, is_string($r->input('key')) ? $r->input('key') : ''), 'أصبح قراراً باسمك في سجل القرارات.');
    }

    private function employee(User $u, string $id): AiDeployment
    {
        $d = Staff::find($u, $id);
        abort_if($d === null, 404);

        return $d;
    }

    /** الحقُّ قبل البحث: من لا يكتب تفويضاً لا يعرف من الردّ أن المعرّف صحيح */
    private function writer(): User
    {
        $u = $this->user();
        abort_if(($no = Mandates::mayNotWrite($u)) !== null, 403, (string) $no);

        return $u;
    }

    public function mandate(Request $r, string $deployment)
    {
        $u = $this->writer();
        $d = $this->employee($u, $deployment);
        if ($resp = hub_require_stepup()) return $resp;

        return $this->said(Mandates::write($u, $d, $r->only(['goal', 'until', 'rounds', 'version'])), 'كُتب التفويض، ويعمل به من الآن.');
    }

    public function withdraw(Request $r, string $deployment)
    {
        $u = $this->writer();

        return $this->said(Mandates::withdraw($u, $this->employee($u, $deployment), is_string($r->input('why')) ? $r->input('why') : ''), 'سُحب التفويض. لا يعمل من الآن.');
    }
}
