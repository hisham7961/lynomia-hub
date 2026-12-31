<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\User;
use App\Support\Documents\Privilege;
use App\Support\Law\LawActions;
use Illuminate\Http\Request;

/** السريةُ المهنية على وثيقةٍ أو مرفقٍ من صفحة سجلِّه: وضعُها ورفعُها. والمنطقُ في `App\Support\Documents\Privilege` */
class LawPaperController extends Controller
{
    public function act(Request $r, string $of, string $id)
    {
        /** @var User $u */
        $u = $r->user();
        $paper = Privilege::find($u, $of, $id);
        $back = fn (bool $full = true): string => route('m.show', Privilege::on($paper), $full) . ($paper instanceof Document ? '#privilege' : '#attachments');
        $do = hub_str($r->input('do'));
        if (LawActions::paperAsksWho($u, $paper, $do) && ($stop = hub_require_stepup($back(false)))) return $stop;

        return redirect()->to($back())->with('ok', LawActions::onPaper($u, $paper, $do, $r->all()));
    }
}
