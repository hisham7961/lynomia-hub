@extends('layouts.app')
@section('title', 'بنود العقود')
@section('content')
@php use App\Support\Platform\Counted; @endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('contracts')['color'] }}"><span class="lx-ico">📑</span><div><h2>بنود العقود</h2></div><div class="spacer"></div><a class="btn ghost sm" href="{{ route('m.index', 'contracts') }}">العقود</a></div>
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لم تُفعَّل بنودُ العقود لشركةٍ بعد. فعّل «بنود العقود» للشركة من لوح القدرات.' : 'لم تُفعَّل بنودُ العقود لأيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
@if (count($companies) > 1)<form method="GET" action="{{ route('terms.index') }}" class="sl-ask" aria-label="اختيار الشركة"><label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $company)>{{ $n }}</option>@endforeach</select></label><button class="btn">عرض</button></form>@endif
@if (! $s['rows'])
    @include('partials.empty', ['art' => 'docs', 'text' => 'لا بنودَ مكتوبةً لعقود ' . $companies[$company] . '. افتح عقداً ثم «بنود العقد».'])
@else
<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">عقودٌ كُتبت بنودُها</caption><thead><tr><th scope="col">العقد</th><th scope="col">بنودُه</th><th scope="col">ما وُجد</th></tr></thead>
    <tbody>@foreach ($s['rows'] as $x)<tr><th scope="row"><a href="{{ route('terms.show', $x['id']) }}">{{ $x['title'] }}</a>@if ($x['party'])<small class="sub">{{ $x['party'] }}</small>@endif</th>
        <td><div>{{ $x['terms'] ? Counted::of($x['terms'], 'entry_line') : 'لا شيءَ تُحقِّق منه' }}@if ($x['waiting'])<small class="sub">ينتظر التحقّق: {{ Counted::of($x['waiting'], 'entry_line') }}</small>@endif</div></td>
        <td><div>@forelse ($x['findings'] as $f)<div>{{ $f['say'] }}@if ($f['difference_text'])<small class="sub">{{ $f['key'] === 'unpaid' ? 'بقي' : 'الفرق' }} <bdi dir="ltr">{{ $f['difference_text'] }}</bdi></small>@endif</div>@empty<span class="sub">{{ $x['terms'] ? 'لا فرقَ فيما يُعرف' : '' }}</span>@endforelse
            @if ($x['gaps'])<small class="sub">لا يُعرف: {{ Counted::of($x['gaps'], 'matter') }}</small>@endif</div></td></tr>@endforeach</tbody></table></div>
@if ($s['pages'] > 1)<nav class="sl-pages" aria-label="الصفحات">@if ($s['page'] > 1)<a class="btn ghost sm" href="{{ route('terms.index', ['company' => $company, 'page' => $s['page'] - 1]) }}">السابقة</a>@endif <span>{{ $s['page'] }} من {{ $s['pages'] }}</span> @if ($s['page'] < $s['pages'])<a class="btn ghost sm" href="{{ route('terms.index', ['company' => $company, 'page' => $s['page'] + 1]) }}">التالية</a>@endif</nav>@endif
@endif
@endif
@endsection
