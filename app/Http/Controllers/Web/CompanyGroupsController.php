<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Group\CompanyGroup;
use App\Models\User;
use App\Support\Group\GroupDesk;
use App\Support\Group\GroupPage;
use App\Support\Group\Groups;
use Illuminate\Http\Request;

/** مجموعاتُ الشركات وأعضاؤها. البابُ `Groups`، والكتابةُ في `GroupDesk` */
class CompanyGroupsController extends Controller
{
    public function index(Request $r)
    {
        return view('companygroups.index', GroupPage::index($this->reader($r)));
    }

    public function store(Request $r)
    {
        $g = GroupDesk::start($this->reader($r), $r->validate(['name' => 'nullable|string|max:120', 'head' => 'nullable|string|max:36', 'members' => 'nullable|array|max:60', 'members.*' => 'string|max:36', 'from' => 'nullable|string|max:10', 'basis' => 'nullable|string|max:300']));

        return redirect()->route('companygroups.show', [$g->id, 'day' => $g->began()])->with('ok', 'أُنشئت المجموعة');
    }

    public function show(Request $r, string $id)
    {
        return view('companygroups.show', GroupPage::show($this->reader($r), $id, hub_str($r->query('day'))));
    }

    public function act(Request $r, string $id)
    {
        $u = $this->reader($r);
        $said = GroupDesk::act($u, $id, hub_str($r->input('do')), $r->all());
        $g = CompanyGroup::query()->findOrFail($id);

        return ($g->archived_at === null && Groups::query($u, $t = now()->toDateString(), $t)->whereKey($id)->exists() ? redirect()->route('companygroups.show', $id) : redirect()->route('companygroups.index'))->with('ok', $said);
    }

    private function reader(Request $r): User
    {
        /** @var User $u */
        $u = $r->user();
        $no = Groups::denied($u);
        abort_if($no !== null, 403, (string) $no);
        abort_unless(Groups::areReady(), 404);

        return $u;
    }
}
