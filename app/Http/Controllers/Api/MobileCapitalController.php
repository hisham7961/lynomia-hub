<?php

namespace App\Http\Controllers\Api;

use App\Models\Strategy\CapitalOption;
use App\Support\Group\Groups;
use App\Support\Insights\Strategy\Capital\CapitalBook;
use App\Support\Insights\Strategy\Capital\CapitalDesk;
use App\Support\Insights\Strategy\Capital\CapitalTies;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Money\CurrencyCode;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** «أين نضع المال» على الجوال: قراءةٌ بقارئ الشاشة نفسِه. والكتابةُ والقرارُ والصلاتُ من الويب */
class MobileCapitalController extends MobileSectionController
{
    protected const SECTION = SectionAccess::GROUP;

    /** `GET ops/strategy/capital?available=&currency=` */
    public function capital(Request $r): Response
    {
        $u = $this->reader($r);
        abort_unless(CapitalDesk::areReady(), 404, 'غير موجود أو خارج ما يظهر لحسابك');
        $b = CapitalBook::of($u, hub_str($r->query('available')), hub_str($r->query('currency')));
        $names = Groups::names($u, SectionAccess::companyIds(self::SECTION, $u));
        $rows = $b['order']['rows'] ?? $b['open']->map(fn (CapitalOption $o) => ['option' => $o, 'rank' => null, 'years' => null, 'need' => null, 'why' => null, 'fits' => null, 'ties' => CapitalTies::said($o, $b['ties'])])->all();

        return $this->ok(['money_hidden' => ! $b['money'], 'currency' => $b['currency'], 'currency_label' => CurrencyCode::label($b['currency']), 'total' => $b['order']['total'] ?? null, 'missing' => $b['order']['missing'] ?? [], 'left' => $b['order']['left'] ?? null,
            'options' => array_map(fn (array $x) => ['id' => (string) $x['option']->id, 'company' => $names[$x['option']->company_id] ?? '', 'act' => $x['option']->act, 'act_label' => CapitalDesk::ACTS[$x['option']->act] ?? $x['option']->act, 'title' => $x['option']->title, 'what' => $x['option']->what,
                'basis' => $x['option']->basis, 'basis_label' => CapitalDesk::BASES[$x['option']->basis] ?? $x['option']->basis, 'source' => $x['option']->source, 'need' => $b['money'] ? $x['option']->need : null, 'yearly_return' => $b['money'] ? $x['option']->yearly_return : null, 'currency' => $x['option']->currency,
                'rank' => $x['rank'], 'years' => $x['years'], 'need_shown' => $x['need'], 'why' => $x['why'], 'fits' => $x['fits'], 'ties' => array_map(fn (array $t) => self::only($t, 'kind', 'said', 'note'), $x['ties'])], array_values($rows)),
            'groups' => array_map(fn (array $g) => ['name' => $g['group'], 'run' => (string) $g['run']->id, 'from' => $g['run']->from(), 'to' => $g['run']->to(), 'currency' => $g['currency'], 'changed' => array_values($g['touched']),
                'rows' => array_map(fn (array $x) => self::only($x, 'name', 'margin', 'grew') + ['whole' => $x['key'] === 'total'] + $x['figures'] + ['options' => $x['options'] ?? null], $g['rows'])], $b['comparisons'])]);
    }
}
