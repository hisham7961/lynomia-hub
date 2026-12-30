<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\SourceQuality;
use Illuminate\Http\Request;

/** جودةُ المصادر: ما اكتمل من أودو وما ينقص وهل يطابقه. قراءةٌ فقط، والتفعيلُ والربطُ في شاشة خوادم أودو */
class SourceQualityController extends Controller
{
    private const TYPES = ['out_invoice' => 'فواتير البيع', 'out_refund' => 'مرتجعات البيع', 'in_invoice' => 'فواتير الموردين', 'in_refund' => 'مرتجعات الموردين', '؟' => 'بلا عملة', 'debit' => 'المدين', 'credit' => 'الدائن'];

    public function index(Request $r)
    {
        abort_if(($no = MirrorScope::denied($r->user())) !== null, 403, $no ?? '');
        $all = SourceQuality::companies($r->user());
        $pick = is_string($c = $r->query('company')) ? $c : '';
        abort_if($pick !== '' && ! isset($all[$pick]), 404);
        $show = $pick !== '' ? [$pick => $all[$pick]] : array_slice($all, 0, 20, true);

        return view('sources.quality', ['all' => $all, 'pick' => $pick, 'more' => count($all) - count($show),
            'rows' => array_map(fn (string $id) => SourceQuality::rows($r->user(), $id), array_combine(array_keys($show), array_map('strval', array_keys($show)))),
            'months' => fn (int $n) => match (true) { $n === 1 => 'شهرٍ واحد', $n === 2 => 'شهرين', $n <= 10 => $n . ' أشهر', default => $n . ' شهراً' },
            'money' => fn (string $v) => Money::group($v),
            'name' => fn (string $key) => implode('، ', array_map(fn (string $p) => self::TYPES[$p] ?? CurrencyCode::label($p), explode('|', $key)))]);
    }
}
