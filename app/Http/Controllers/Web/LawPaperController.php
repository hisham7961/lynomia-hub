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
        $back = route('m.show', Privilege::on($paper)) . ($paper instanceof Document ? '#privilege' : '#attachments');
        $do = hub_str($r->input('do'));

        return redirect()->to($back)->with('ok', LawActions::onPaper($u, $paper, $do, $r->all()));
    }
}
