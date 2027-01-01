<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Access\OneCompany;
use App\Support\Group\ArrangementPage;
use App\Support\Group\Arrangements;
use App\Support\Group\Contacts;
use App\Support\Group\Groups;
use App\Support\Group\Statement;
use App\Support\Law\EntityScope;
use App\Support\Sources\MirrorScope;
use Illuminate\Http\Request;

/** اتفاقاتُ الشركات بينها، وما تقوله الدفاترُ عنها. البابُ والكتابةُ في `Arrangements` */
class IntercompanyController extends Controller
{
    public function index(Request $r)
    {
        [$u, $mine] = $this->reader($r);
        [$from, $to] = Statement::period(hub_str($r->query('from')), hub_str($r->query('to')));

        return view('intercompany.index', ArrangementPage::of($u, $mine, hub_str($r->query('company')), $from, $to, hub_str($r->query('q'))));
    }

    public function store(Request $r)
    {
        [$u] = $this->writer($r);
        $x = Arrangements::write($u, $r->all());

        return redirect()->route('intercompany.index', ['company' => $x->provider_id])->with('ok', 'كُتب الاتفاق');
    }

    public function act(Request $r, string $id)
    {
        [$u] = $this->writer($r);

        return back()->with('ok', Arrangements::act($u, $id, hub_str($r->input('do')), $r->all()));
    }

    /** أيُّ جهةٍ في الدفتر هي شركةٌ عندنا؟ يقوله من يحرّر القيود */
    public function contact(Request $r)
    {
        [$u, $mine] = $this->reader($r);
        [$company, $is] = [hub_str($r->input('company')), hub_str($r->input('of'))];
        abort_unless(ArrangementPage::saysContacts($u), 403, 'هذا لمن يحرّر القيود ويرى أسماءَ العملاء');
        [$connection, $partner] = explode(':', hub_str($r->input('partner')), 2) + [1 => ''];
        abort_unless($company !== $is && array_diff([$company, $is], $mine) === [] && ctype_digit($partner), 404, EntityScope::GONE);
        Contacts::say($u, MirrorScope::areaSources('books', $u, [$company]), $connection, (int) $partner, $is, hub_str($r->input('is_it')) === '1', hub_str($r->input('note')));

        return redirect()->route('intercompany.index', ['company' => $company])->with('ok', 'حُفظ');
    }

    /** @return array{0: User, 1: list<string>} */
    private function reader(Request $r): array
    {
        /** @var User $u */
        $u = $r->user();
        abort_unless(Arrangements::areReady(), 404);
        $no = EntityScope::byCompany($u) ? (OneCompany::combines($u) ? null : Groups::ONE) : (EntityScope::denied($u) ?? 'الاتفاقاتُ لمن يصل إلى الشركات نفسِها');
        abort_if($no !== null, 403, (string) $no);

        return [$u, Arrangements::reach($u)];
    }

    /** @return array{0: User, 1: list<string>} */
    private function writer(Request $r): array
    {
        $a = $this->reader($r);
        abort_unless(Arrangements::mayWrite($a[0], []), 403, 'يكتبها من يكتب الملفَّ القانونيّ');

        return $a;
    }
}
