<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\GovernanceAct;
use App\Models\User;
use App\Support\Law\ActDesk;
use App\Support\Law\Dividends;
use Illuminate\Http\Request;

/** ما يُفعل بالمحضر من صفحته: يُطلب اعتمادُه أو إلغاؤه ويُحسم، وتُكتب دفعاتُ أرباحه. والمحضرُ نفسُه وحدةُ سجلٍّ (`acts`)، والمنطقُ في `App\Support\Law` */
class LawActController extends Controller
{
    public function act(Request $r, string $id)
    {
        /** @var User $u */
        $u = $r->user();
        abort_unless(hub_can($u, 'acts', 'v'), 403, 'لا تملك صلاحية على هذه الوحدة');
        $a = hub_scope(GovernanceAct::where('id', $id), 'acts', $u)->firstOrFail();
        $s = fn (string $f) => hub_str($r->input($f));
        $do = $s('do');
        if ($stop = $this->confirms($u, $a, $do)) return $stop;
        $said = match ($do) {
            'ask' => $this->tell('طُلب الاعتماد. يحسمه من هذه الصفحة من لم يكتب المحضر.', fn () => ActDesk::ask($u, $a, GovernanceAct::APPROVED)),
            'cancel' => $this->tell('طُلب الإلغاء. يبقى المحضرُ معتمداً حتى يُحسم.', fn () => ActDesk::ask($u, $a, GovernanceAct::CANCELLED, $s('reason'))),
            'approve' => ActDesk::decide($u, $a, true, $s('seen')),
            'reject' => ActDesk::decide($u, $a, false, '', $s('note')),
            'pay' => $this->tell('كُتبت الدفعة', fn () => Dividends::pay($u, $a, $r->only(['owner', 'document', 'amount', 'paid_on', 'reference']))),
            'unpay' => $this->tell('أُزيلت الدفعة، وبقي سببُها في السجل', fn () => Dividends::remove($u, $a, $s('line'), $s('reason'))),
            default => abort(422),
        };

        return redirect()->to(route('m.show', ['acts', $a->id]) . (in_array($do, ['pay', 'unpay'], true) ? '#dividend' : '#state'))->with('ok', $said);
    }

    /**
     * الاعتمادُ يسبقه تأكيدُ الهوية: بعد الحقّ، وقبل الكتابة. ومن سيُردّ لا يُطلب منه رمز، والطلبُ والردُّ لا يسألان.
     *
     * @return \Symfony\Component\HttpFoundation\Response|null
     */
    private function confirms(User $u, GovernanceAct $a, string $do)
    {
        $now = $do === 'approve' ? ActDesk::pending($a) : null;
        if ($now === null) return null;
        $why = ActDesk::whyNotApprove($u, $a, $now['ap']);
        abort_if($why !== null, 403, (string) $why);

        return $now['stale'] ? null : hub_require_stepup(route('m.show', ['acts', $a->id], false));
    }

    private function tell(string $said, callable $do): string
    {
        $do();

        return $said;
    }
}
