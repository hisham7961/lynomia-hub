<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\SourceMonths;
use App\Support\Sources\SourceQuality;
use Illuminate\Http\Request;

/** جودةُ المصادر: ما اكتمل من أودو وما ينقص وهل يطابقه. قراءةٌ فقط، والتفعيلُ والربطُ في شاشة خوادم أودو */
class SourceQualityController extends Controller
{
    private const TYPES = ['out_invoice' => 'فواتير البيع', 'out_refund' => 'مرتجعات البيع', 'out_receipt' => 'إيصالات البيع', 'in_invoice' => 'فواتير الموردين', 'in_refund' => 'مرتجعات الموردين', 'in_receipt' => 'إيصالات الشراء',
        '؟' => 'بلا عملة', 'debit' => 'المدين', 'credit' => 'الدائن', 'amount_untaxed' => 'قبل الضريبة', 'amount_tax' => 'الضريبة', 'inbound' => 'داخلة', 'outbound' => 'خارجة', 'quantity' => 'الكميّة'];

    public function index(Request $r)
    {
        abort_if(($no = MirrorScope::denied($r->user())) !== null, 403, $no ?? '');
        $all = SourceQuality::companies($r->user());
        $pick = is_string($c = $r->query('company')) ? $c : '';
        abort_if($pick !== '' && ! isset($all[$pick]), 404);
        $show = $pick !== '' ? [$pick => $all[$pick]] : array_slice($all, 0, 20, true);

        return view('sources.quality', ['all' => $all, 'pick' => $pick, 'more' => count($all) - count($show),
            'rows' => array_map(fn (string $id) => SourceQuality::rows($r->user(), $id), array_combine(array_keys($show), array_map('strval', array_keys($show)))),
            'months' => self::inMonths(...),
            'money' => fn (string $v) => Money::group($v),
            'name' => fn (string $key) => implode('، ', array_map(fn (string $p) => self::TYPES[$p] ?? CurrencyCode::label($p), explode('|', $key)))]);
    }

    /** رقمٌ واحدٌ لشركةٍ واحدة، شهراً شهراً: ما قاله أودو وما عندنا والفرق */
    public function months(Request $r)
    {
        abort_if(($no = MirrorScope::denied($r->user())) !== null, 403, $no ?? '');
        $companies = array_filter(SourceQuality::companies($r->user()), fn (string $id) => SourceMonths::figures($r->user(), $id) !== [], ARRAY_FILTER_USE_KEY);
        $pick = is_string($c = $r->query('company')) && $c !== '' ? $c : (string) array_key_first($companies);
        abort_if($companies !== [] && ! isset($companies[$pick]), 404);
        $figures = $companies === [] ? [] : SourceMonths::figures($r->user(), $pick);
        $figure = is_string($f = $r->query('figure')) && $f !== '' ? $f : (string) array_key_first($figures);
        abort_if($figures !== [] && ! isset($figures[$figure]), 404);

        return view('sources.months', ['companies' => $companies, 'pick' => $pick, 'figures' => $figures, 'figure' => $figure,
            'm' => $figures === [] ? null : SourceMonths::of($r->user(), $pick, $figure), 'months' => self::inMonths(...),
            'money' => fn (?string $v, bool $sign = false) => $v === null ? '—' : Money::group($v, $sign)]);
    }

    /** بعد «في» */
    private static function inMonths(int $n): string
    {
        return match (true) { $n === 1 => 'شهرٍ واحد', $n === 2 => 'شهرين', $n <= 10 => $n . ' أشهر', default => $n . ' شهراً' };
    }
}
