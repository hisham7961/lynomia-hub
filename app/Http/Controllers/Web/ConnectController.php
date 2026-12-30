<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Concerns\AsksTheEngine;
use App\Models\Company;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Shown\Catalogue;
use App\Support\Connect\Shown\Connected;
use App\Support\Connect\Shown\StandingStops;
use App\Support\Connect\Shown\WaitingHosts;
use App\Support\Connect\Shown\WhatIsConnected;
use Illuminate\Http\Request;

/** «الموصلات»: ما يُقرأ لشركات القارئ وحالُه، ودليلُ ما يمكن ربطُه. وأودو في شاشته «جودة المصادر» */
class ConnectController extends Controller
{
    use AsksTheEngine;

    public function index(Request $r, WhatIsConnected $connected, StandingStops $stops)
    {
        $user = $this->reader($r);
        $readable = Keepers::readers($user);
        $names = $readable === [] ? [] : Company::query()->whereIn('id', $readable)->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->all();
        $pick = hub_str($r->query('company'));
        abort_if($pick !== '' && ! isset($names[$pick]), 404);
        $shown = $pick === '' ? array_map(strval(...), array_keys($names)) : [$pick];
        $all = $connected->of($shown);
        $keeps = array_intersect_key(self::keeps($user), array_flip($shown));

        return view('connect.index', [
            'names' => $names, 'pick' => $pick, 'keeps' => $keeps, 'isOwner' => hub_is_owner($user),
            'waiting' => array_values(array_filter($all, static fn (Connected $one): bool => $one->needsSomebody())),
            'rest' => collect($all)->reject(static fn (Connected $one): bool => $one->needsSomebody() || $one->state === Connected::ENDED)->groupBy('area')->all(),
            'ended' => array_values(array_filter($all, static fn (Connected $one): bool => $one->state === Connected::ENDED)),
            'stops' => $stops->of($shown, $user), 'hosts' => array_values(array_filter(WaitingHosts::of($shown, $user), static fn (array $one): bool => $one['may_refuse'])),
            // ما يُوقَف من هنا: حسابٌ يُقرأ، أو مزوّدُه، أو مجالُه
            'stoppable' => array_values(array_filter($all, static fn (Connected $one): bool => $one->isOurs && isset($keeps[$one->company]) && ! in_array($one->state, [Connected::ENDED, Connected::BY_FILE], true))),
        ]);
    }

    public function catalogue(Request $r, Catalogue $catalogue)
    {
        $user = $this->reader($r);

        return view('connect.catalogue', ['areas' => $catalogue->of($user), 'mayConnect' => Keepers::companies($user) !== []]);
    }

    public function provider(Request $r, Catalogue $catalogue, string $provider)
    {
        $user = $this->reader($r);
        $its = $catalogue->one($provider, $user) ?? abort(404);

        return view('connect.provider', ['p' => $its, 'keeps' => $its['can_be_connected'] ? self::keeps($user) : []]);
    }
}
