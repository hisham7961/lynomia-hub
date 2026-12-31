<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Group\CompanyGroup;
use App\Models\User;
use App\Support\Group\Contacts;
use App\Support\Group\Entries;
use App\Support\Group\GroupPage;
use App\Support\Group\Groups;
use App\Support\Group\Runs;
use App\Support\Group\Setups;
use App\Support\Group\Statement;
use App\Support\Group\StatementPage;
use App\Support\Sources\MirrorScope;
use Illuminate\Http\Request;

/** قوائمُ مجموعة: كما هي الآن، وإعدادُها وقيودُها، وما أُرسل منها واعتُمد. الحكمُ في `App\Support\Group` */
class GroupStatementController extends Controller
{
    public function live(Request $r, string $id)
    {
        [$u, $from, $to] = [$this->user($r), ...self::period($r)];

        return view('companygroups.statement', StatementPage::live($u, $this->open($u, $id, $from, $to), $from, $to));
    }

    public function submit(Request $r, string $id)
    {
        [$u, $from, $to] = [$this->user($r), ...self::period($r)];
        $g = $this->open($u, $id, $from, $to);
        if ($stop = hub_require_stepup(keepForm: true)) return $stop;
        $run = Runs::submit($u, $g, $from, $to, hub_str($r->input('seen')), $r->input('note'));

        return redirect()->route('companygroups.run', $run->id)->with('ok', 'أُرسلت القوائم، وتنتظر شخصاً ثانياً');
    }

    public function run(Request $r, string $run)
    {
        return view('companygroups.run', StatementPage::run($u = $this->user($r), Runs::find($u, $run)));
    }

    public function decide(Request $r, string $run)
    {
        $u = $this->user($r);
        Runs::find($u, $run);
        $do = hub_str($r->input('do'));
        abort_unless(in_array($do, ['approve', 'refuse', 'withdraw'], true), 404);
        if ($do === 'approve' && ($stop = hub_require_stepup(keepForm: true))) return $stop;
        Runs::decide($u, $run, $do, hub_str($r->input('seen')), $r->input('reason'));

        return redirect()->route('companygroups.run', $run)->with('ok', ['approve' => 'اعتُمدت القوائم', 'refuse' => 'رُدّت القوائم', 'withdraw' => 'سُحبت القوائم'][$do]);
    }

    public function setup(Request $r, string $id)
    {
        $u = $this->user($r);

        return view('companygroups.setup', StatementPage::setup($u, $this->beneath($u, $this->today($u, $id)), hub_str($r->query('company')), $r->boolean('all'), hub_str($r->query('q'))));
    }

    public function saveSetup(Request $r, string $id)
    {
        $u = $this->user($r);
        $g = $this->today($u, $id);
        abort_unless(StatementPage::mayWrite($u, $g), 403, 'يكتب إعدادَ القوائم من يُعدّها');
        $everyone = StatementPage::everyone($g);
        $company = in_array($c = hub_str($r->input('company')), $everyone, true) ? $c : $everyone[0];
        if ($r->input('do') === 'contact') {
            [$connection, $partner] = explode(':', hub_str($r->input('partner')), 2) + [1 => ''];
            $is = hub_str($r->input('of'));
            abort_unless(in_array($is, $everyone, true) && $is !== $company && ctype_digit($partner), 404);
            Contacts::say($u, MirrorScope::areaSources('books', $u, [$company]), $connection, (int) $partner, $is, hub_str($r->input('is_it')) === '1', hub_str($r->input('note')));
        } else {
            Setups::save($u, $g, $r->all(), StatementPage::kinds($company), array_slice($everyone, 1));
        }

        return redirect()->route('companygroups.setup', [$id, 'company' => $company])->with('ok', 'حُفظ');
    }

    public function entries(Request $r, string $id)
    {
        [$u, $from, $to] = [$this->user($r), ...self::period($r)];

        return view('companygroups.entries', StatementPage::entries($u, $this->beneath($u, $this->open($u, $id, $from, $to)), $from, $to));
    }

    public function writeEntry(Request $r, string $id)
    {
        [$u, $from, $to] = [$this->user($r), ...self::period($r)];
        $g = $this->open($u, $id, $from, $to);
        abort_unless(StatementPage::mayWrite($u, $g), 403, 'يكتب قيودَ المجموعة من يُعدّ قوائمَها');
        if ($r->input('do') === 'withdraw') Entries::withdraw($u, $g, hub_str($r->input('entry')), $r->input('reason'));
        else Entries::write($u, $g, $r->all(), StatementPage::everyone($g), [$from, $to]);

        return redirect()->route('companygroups.entries', [$id, 'from' => substr($from, 0, 7), 'to' => substr($to, 0, 7)])->with('ok', $r->input('do') === 'withdraw' ? 'سُحب القيد' : 'كُتب القيد');
    }

    private function user(Request $r): User
    {
        /** @var User $u */
        $u = $r->user();
        abort_unless(Runs::areReady(), 404);
        // كلُّ كتابةٍ هنا لمن يحرّر القيود: يُردّ غيرُه قبل أن يُنظر أللمجموعة وجود
        abort_if($r->isMethod('POST') && ! hub_can($u, 'entries', 'e'), 403, 'هذا لمن يحرّر القيود');

        return $u;
    }

    /** المجموعةُ أوّلاً ثم الأرقام: من لا يصلها لا يُقال له لماذا */
    private function open(User $u, string $id, string $from, string $to): CompanyGroup
    {
        $g = Groups::find($u, $id, $from, $to);
        $no = Statement::denied($u);
        abort_if($no !== null, 403, (string) $no);

        return $g;
    }

    /** الإعدادُ والقيودُ يقولان ما يملكه كلٌّ في الآخر وأسماءَ جهات الاتصال */
    private function beneath(User $u, CompanyGroup $g): CompanyGroup
    {
        abort_unless(GroupPage::seesOwners($u, StatementPage::everyone($g)) && MirrorScope::seesCustomers($u), 403, 'لمن يرى الملّاكَ وأسماءَ العملاء في شركات المجموعة كلِّها');

        return $g;
    }

    private function today(User $u, string $id): CompanyGroup
    {
        return $this->open($u, $id, $t = now()->toDateString(), $t);
    }

    /** @return array{0: string, 1: string} */
    private static function period(Request $r): array
    {
        return Statement::period(hub_str($r->input('from')), hub_str($r->input('to')));
    }
}
