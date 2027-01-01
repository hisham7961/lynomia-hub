<?php

namespace App\Http\Controllers\Web;

use App\Models\Strategy\CapitalOption;
use App\Models\User;
use App\Support\Group\Groups;
use App\Support\Insights\Strategy\Capital\CapitalBook;
use App\Support\Insights\Strategy\Capital\CapitalDesk;
use App\Support\Insights\Strategy\Capital\CapitalTies;
use App\Support\Insights\Strategy\SectionAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** أين نضع المال، وأيُّ شركاتنا أحسنُ حالاً. المنطقُ في `App\Support\Insights\Strategy\Capital` */
class CapitalController extends StrategySectionController
{
    protected const SECTION = SectionAccess::GROUP;

    public function index(Request $r)
    {
        $u = $this->ready($r);
        [$companies, $company] = $this->companies($r, $u);
        $names = Groups::names($u, array_keys($companies));
        $b = CapitalBook::of($u, hub_str($r->query('available')), hub_str($r->query('currency')));
        $writes = $company !== null && $b['money'] && SectionAccess::mayWrite(self::SECTION, $u, $company);
        $edit = $writes && CapitalTies::areReady() ? $b['open']->first(fn (CapitalOption $o) => (string) $o->id === hub_str($r->query('edit')) && (string) $o->made_by === (string) $u->id) : null;
        if ($edit !== null) $company = (string) $edit->company_id;

        return view('capital.index', ['companies' => $names, 'company' => $company, 'available' => hub_str($r->query('available')), 'people' => User::withTrashed()->whereIn('id', [...$b['all']->pluck('made_by')->all(), ...$b['all']->pluck('closed_by')->filter()->all()])->orderBy('id')->pluck('name', 'id')->all(),
            'links' => self::links($u, $b['all']), 'mayWrite' => $writes, 'records' => $writes ? CapitalDesk::records($u, (string) $company) : [], 'me' => $u, 'edit' => $edit, 'extras' => $b['money'] && CapitalTies::areReady(),
            'writable' => array_values(array_filter(array_keys($names), fn (string $id) => SectionAccess::mayWrite(self::SECTION, $u, $id)))] + $b);
    }

    public function store(Request $r)
    {
        $u = $this->ready($r);
        [, $company] = $this->companies($r, $u);
        abort_if($company === null, 404);
        $do = hub_str($r->input('do'));
        if ($do === 'tie') CapitalTies::tie($u, hub_str($r->input('first')), hub_str($r->input('second')), hub_str($r->input('kind')), hub_str($r->input('note')));
        elseif ($do === 'untie') CapitalTies::end($u, (int) hub_str($r->input('tie')));
        if (in_array($do, ['tie', 'untie'], true)) return redirect()->route('capital.index', ['company' => $company])->with('ok', $do === 'tie' ? 'كُتبت الصلة' : 'انتهت الصلة');
        if ($do === 'rewrite') {
            $o = CapitalDesk::rewrite($u, hub_str($r->input('option')), $r->all());

            return redirect()->route('capital.index', ['company' => $o->company_id])->with('ok', 'كُتب بدلَ السابق');
        }
        CapitalDesk::write($u, $company, $r->all());

        return redirect()->route('capital.index', ['company' => $company])->with('ok', 'كُتب الخيار');
    }

    public function close(Request $r, string $id)
    {
        $o = CapitalDesk::close($this->ready($r), $id, hub_str($r->input('to')), $r->input('reason'), hub_str($r->input('ties')));

        return redirect()->route('capital.index', ['company' => $o->company_id])->with('ok', CapitalDesk::STATES[$o->state]);
    }

    private function ready(Request $r): User
    {
        $u = $this->reader($r);
        abort_unless(CapitalDesk::areReady(), 404);

        return $u;
    }

    /** أسماءُ ما رُبطت به لمن يقرؤها @param Collection<int, CapitalOption> $all @return array<string, string> */
    private static function links(User $u, Collection $all): array
    {
        $out = [];
        foreach ($all->whereNotNull('module')->groupBy('module') as $m => $some) {
            $q = isset(CapitalDesk::RECORDS[$m]) && hub_field_mode($u, $m, (string) hub_mod($m)['display']) !== 'hide' ? hub_read($m, $u) : null;
            if ($q !== null) foreach ($q->whereIn('id', $some->pluck('record_id')->all())->orderBy('id')->pluck(hub_display_col($m), 'id') as $id => $n) $out["$m:$id"] = (string) $n;
        }

        return $out;
    }
}
