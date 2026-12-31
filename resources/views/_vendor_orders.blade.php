{{-- مشترياتُ أودو بمورّديها، بجانب مشتريات Hub لا فوقها --}}
@use('App\Support\Money\Money')
@php $o = $odoo; $cur = $o['currency'] ? \App\Support\Money\CurrencyCode::label($o['currency']) : ''; @endphp
<section class="sl-why" aria-labelledby="vo-h" id="odoo"><header><h3 id="vo-h">المورّدون في أودو</h3></header>
    @if (count($companies) > 1)<form method="GET" action="{{ route('supplierscores') }}#odoo" class="sl-ask"><label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $company)>{{ $n }}</option>@endforeach</select></label><button class="btn">عرض</button></form>
    @else<p class="sub">{{ $companies[$company] }}</p>@endif
    @if ($o['state'] !== 'ok')<p class="sl-note bad">غير متاح: {{ $o['reason'] }}.</p>
    @elseif (! $o['rows'])<p class="sub">لا أوامرَ شراءٍ مؤكّدة في آخر سنة.</p>
    @else<p class="sub">من {{ $o['period']['from'] }} إلى {{ $o['period']['to'] }}، قبل الضريبة.@if ($o['total'] !== null) المجموع <b><bdi dir="ltr">{{ Money::group($o['total']) }}</bdi></b> {{ $cur }}.@endif @if ($o['late']) تأخّر وصولُ {{ \App\Support\Platform\Counted::of($o['late'], 'sale') }}.@endif</p>
    <div class="tblwrap"><table class="tbl"><caption class="vh">المورّدون في أودو، المتأخّرُ أوّلاً ثم الأكبر</caption>
        <thead><tr><th scope="col">المورّد</th><th scope="col">اشترينا منه ({{ $cur }})</th><th scope="col">حصّته</th><th scope="col">متأخّر</th></tr></thead>
        <tbody>@foreach ($o['rows'] as $r)<tr><th scope="row">{{ $r['name'] }}</th><td class="mono">@if ($r['spend'] === null)<span class="nil">غير معلوم</span>@else<bdi dir="ltr">{{ Money::group($r['spend']) }}</bdi>@endif</td>
            <td class="mono">@if ($r['share'] === null)—@else<bdi dir="ltr">{{ $r['share'] }}%</bdi>@endif</td><td>@if ($r['late']){{ \App\Support\Platform\Counted::of($r['late'], 'sale') }}<small class="sub">أقدمها كان يصل {{ $r['oldest'] }}</small>@else—@endif</td></tr>@endforeach</tbody></table></div>
    @if ($o['vendors'] > count($o['rows']))<p class="sub">المعروض {{ count($o['rows']) }} من {{ $o['vendors'] }}.</p>@endif @endif
    <ul class="sl-notes">@foreach ($o['notes'] as $n)<li>{{ $n }}</li>@endforeach<li>هذه أوامر أودو وحدها. لا تُجمع إلى مشتريات Hub أعلاه، فقد يُكتب الأمر في الاثنين.</li></ul>
</section>
