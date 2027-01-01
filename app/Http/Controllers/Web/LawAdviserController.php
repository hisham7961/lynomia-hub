<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Law\Advisers\AdviserDesk;
use App\Support\Law\Advisers\AdviserPage;
use App\Support\Law\Advisers\AdviserScope;
use Illuminate\Http\Request;

/** المستشارون من خارج المنشأة كما يديرهم الفريق. المنطقُ في `App\Support\Law\Advisers`، وصفحاتُ المستشار نفسِه في `AdviserController` */
class LawAdviserController extends Controller
{
    private const SAID = ['add' => 'كُتبت الأوراق. لا تصله حتى يعتمدها غيرُك.', 'approve' => 'اعتُمد، ووصله بريد.', 'refuse' => 'رُدّ، وبقي سببُه في السجل.', 'take' => 'سُحبت الورقة، فلا يفتحها من الآن.', 'end' => 'انتهى ارتباطُه، فلا يفتح شيئاً من الآن.',
        'ask' => 'وُجِّه السؤال، ووصله بريد.', 'unask' => 'سُحب السؤال.', 'resend' => 'أُرسل إليه رابطٌ جديد.'];

    public function index(Request $r)
    {
        return view('law.advisers.index', AdviserPage::index($this->reader($r)));
    }

    public function create(Request $r)
    {
        return view('law.advisers.form', AdviserPage::form($this->reader($r), hub_str($r->query('of')), hub_str($r->query('id'))));
    }

    public function store(Request $r)
    {
        $e = AdviserDesk::invite($this->reader($r), hub_str($r->input('of')), hub_str($r->input('id')), $r->all());

        return redirect()->route('law.advisers.show', $e->id)->with('ok', 'كُتب الطلب. لا يصله شيءٌ حتى يعتمده غيرُك.');
    }

    public function show(Request $r, string $id)
    {
        $u = $this->reader($r);

        return view('law.advisers.show', AdviserPage::show($u, AdviserScope::find($u, $id)));
    }

    public function act(Request $r, string $id)
    {
        $u = $this->reader($r);
        $e = AdviserScope::find($u, $id);
        $s = fn (string $k) => hub_str($r->input($k));
        $do = $s('do');
        match ($do) {
            'add' => AdviserDesk::add($u, $e, (array) $r->input('papers', [])),
            'approve' => AdviserDesk::approve($u, $e, $s('seal')),
            'refuse' => AdviserDesk::refuseAsk($u, $e, $s('reason')),
            'take' => AdviserDesk::take($u, $e, $s('share'), $s('reason')),
            'end' => AdviserDesk::end($u, $e, $s('reason')),
            'ask' => AdviserDesk::ask($u, $e, $s('question')),
            'unask' => AdviserDesk::unask($u, $e, $s('on')),
            'resend' => AdviserDesk::resend($u, $e),
            default => abort(404),
        };

        return redirect()->route('law.advisers.show', $id)->with('ok', self::SAID[$do]);
    }

    private function reader(Request $r): User
    {
        /** @var User $u */
        $u = $r->user();
        abort_unless(AdviserScope::isOn(), 404);
        $no = AdviserScope::denied($u);
        abort_if($no !== null, 403, (string) $no);

        return $u;
    }
}
