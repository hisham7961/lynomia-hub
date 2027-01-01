<?php

namespace App\Http\Controllers\Web;

use App\Models\Strategy\CapitalOption;
use App\Models\User;
use App\Support\Group\Entries;
use App\Support\Group\Groups;
use App\Support\Insights\Strategy\Capital\CapitalDesk;
use App\Support\Insights\Strategy\Capital\CapitalOrder;
use App\Support\Insights\Strategy\Capital\GroupComparison;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Money\CurrencyCode;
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
        $money = PlanAccess::seesMoney($u);
        $all = CapitalOption::query()->whereIn('company_id', array_keys($companies))->orderByDesc('created_at')->orderBy('id')->limit(300)->get()->toBase();
        $open = $all->filter(fn (object $o) => $o instanceof CapitalOption && $o->state === CapitalOption::OPEN)->values();
        $currency = CurrencyCode::iso(hub_str($r->query('currency'))) ?? CurrencyCode::iso((string) $open->countBy('currency')->sortKeys()->sortDesc()->keys()->first()) ?? 'KWD';
        $available = $money && hub_str($r->query('available')) !== '' ? Entries::amount($r->query('available'), CurrencyCode::decimals($currency), 'available') : null;
        $writes = $company !== null && $money && SectionAccess::mayWrite(self::SECTION, $u, $company);

        return view('capital.index', ['companies' => $names, 'company' => $company, 'money' => $money, 'currency' => $currency, 'available' => hub_str($r->query('available')), 'order' => $money ? CapitalOrder::of($open, $currency, $available, now()->toDateString()) : null, 'open' => $open,
            'closed' => $all->filter(fn (object $o) => $o instanceof CapitalOption && $o->state !== CapitalOption::OPEN)->values(), 'people' => User::withTrashed()->whereIn('id', [...$all->pluck('made_by')->all(), ...$all->pluck('closed_by')->filter()->all()])->orderBy('id')->pluck('name', 'id')->all(),
            'links' => self::links($u, $all), 'comparisons' => GroupComparison::of($u), 'mayWrite' => $writes, 'records' => $writes ? CapitalDesk::records($u, (string) $company) : [], 'me' => $u]);
    }

    public function store(Request $r)
    {
        $u = $this->ready($r);
        [, $company] = $this->companies($r, $u);
        abort_if($company === null, 404);
        CapitalDesk::write($u, $company, $r->all());

        return redirect()->route('capital.index', ['company' => $company])->with('ok', 'كُتب الخيار');
    }

    public function close(Request $r, string $id)
    {
        $o = CapitalDesk::close($this->ready($r), $id, hub_str($r->input('to')), $r->input('reason'));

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
