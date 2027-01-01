<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Figures\StoreSales;
use App\Support\Money\Figure;
use App\Support\Sources\MirrorScope;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/** «المطلوب في المتاجر»: الرقمُ حيث يُجمع، وما قاله كلُّ متجرٍ وحدَه، والطلباتُ خلفه. الحسابُ في `Ordered` والقراءةُ في `StoreSales` */
class StoreSalesController extends Controller
{
    public function index(Request $r, StoreSales $sales)
    {
        abort_if(($why = FactScope::denied('selling', $r->user())) !== null, 403, (string) $why);
        $companies = StoreSales::companies($r->user());
        $pick = StoreSales::filters($r->query(), $companies, is_string($c = session('hub.company')) ? $c : null);
        abort_if($pick === null, 404);
        ['f' => $f, 'bad' => $bad] = $pick;
        if ($f['company'] === '') return view('storesales.index', ['companies' => [], 'f' => $f]);
        $told = $sales->of($r->user(), $f['company'], $f['from'], $f['to'], $f['source'], max(1, $r->integer('page', 1)));
        abort_if($told === null, 404);
        $keep = array_filter(['company' => $f['company'], 'period' => $f['period'], 'source' => $f['source']] + ($f['period'] === 'custom' ? ['from' => $f['from'], 'to' => $f['to']] : []));

        return view('storesales.index', [
            'companies' => $companies, 'f' => $f, 'bad' => $bad, 't' => $told, 'keep' => $keep, 'money' => Figure::digits(...),
            // المفوترُ والمؤكَّدُ من أودو في صفحتهما: لا يُجمعان مع هذا
            'hasBooks' => MirrorScope::sources($r->user(), [$f['company']])->isNotEmpty(), 'isOwner' => hub_is_owner($r->user()),
            'records' => (new LengthAwarePaginator($told['records'], $told['all'], StoreSales::PAGE, $told['page']))->withPath(route('storesales.index'))->appends($keep),
        ]);
    }
}
