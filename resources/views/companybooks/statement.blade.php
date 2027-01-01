@extends('layouts.app')
@php [$name, $asks] = $named; $atDay = $kind === 'balance'; @endphp
@section('title', $name)
@php $drawn = $kind === 'profit' || $sorts ? \App\Support\Reports\Charts\Walk::share(array_map(fn ($l) => $l['level'] === 'heading' ? null : ($l['amounts']['amount'] ?? null), $s['lines'])) : null; @endphp
@section('content')
@include('companybooks._head', ['title' => $name, 'sub' => $asks, 'back' => route('companybooks.index', $keep), 'compare' => $kind === 'profit' || $sorts])
<nav class="tabs" aria-label="القوائم">@foreach (\App\Support\Insights\Books\BooksScreen::statements($books) as $k => [$n])<a class="tab {{ $k === $kind ? 'on' : '' }}" @if ($k === $kind) aria-current="page" @endif href="{{ route('companybooks.statement', ['kind' => $k] + $keep) }}">{{ $n }}</a>@endforeach</nav>
<section class="sl-change dfr-doc" aria-labelledby="dfr-h1">
    <header><h3 id="dfr-h1">{{ $companies[$f['company']] }} <small class="dfr-when">{{ $atDay ? 'في نهاية' : 'من' }} @unless ($atDay)<bdi dir="ltr">{{ $s['period']['from'] }}</bdi> إلى @endunless<bdi dir="ltr">{{ $s['period']['to'] }}</bdi>@if ($cur)، بـ{{ $cur }}@endif</small></h3>
        @if ($export && $s['state'] === 'ok')<a class="btn ghost sm" href="{{ route('companybooks.export', ['what' => $kind] + $keep) }}">تنزيل CSV</a>@endif</header>
    @if ($sorts && $s['state'] === 'ok' && $s['figures']['accounts'])<p class="sl-note"><a href="{{ route('companybooks.kinds', ['company' => $f['company'], 'side' => $sorts]) }}">صنّف {{ \App\Support\Platform\Counted::after($s['figures']['accounts'], 'account') }}</a></p>@endif
    @if ($s['state'] !== 'ok')<p class="sl-note bad">{{ $s['reason'] }}.</p>
    @else
    @foreach ($s['gaps'] as $g)<p class="sl-note bad">{{ $g['text'] }}</p>@endforeach
    @if (($kind === 'profit' || $sorts) && $s['comparison_reason'])<p class="sl-note">بلا مقارنة: {{ $s['comparison_reason'] }}.</p>@endif
    @if ($kind === 'trial' && count($s['lines']) === 1)
        @include('partials.empty', ['text' => 'لا حسابَ عليه رصيدٌ أو حركةٌ حتى هذا اليوم.'])
    @else
    <div class="tblwrap"><table class="tbl dfr-t c{{ count($s['columns']) }}"><caption class="vh">{{ $name }}</caption>
        <thead><tr><th scope="col">البند</th>@foreach ($s['columns'] as $c)<th scope="col">{{ $c }}</th>@endforeach @if ($drawn)<th scope="col" class="draw" aria-hidden="true"></th>@endif</tr></thead>
        <tbody>@foreach ($s['lines'] as $i => $l)
            @if ($l['level'] === 'heading')<tr class="heading"><th scope="colgroup" colspan="{{ count($s['columns']) + ($drawn ? 2 : 1) }}">{{ $l['label'] }}</th></tr>
            @else
            @php $u = \App\Support\Insights\Books\BooksScreen::linesUrl($f['company'], $l['open']); @endphp
            <tr class="{{ $l['level'] }} {{ in_array($l['key'], ['net', 'total:claims', 'closing'], true) || ($sorts && str_starts_with($l['key'], 'total:')) ? 'grand' : '' }}"><th scope="row">@if ($l['code'])<span class="mono">{{ $l['code'] }}</span> @endif @if ($u)<a href="{{ $u }}">{{ $l['label'] }}</a>@else{{ $l['label'] }}@endif
                @if ($l['note'])<small>{{ $l['note'] }}</small>@endif</th>
                @foreach (array_keys($s['columns']) as $c)<td class="mono">@if ($l['amounts'] !== [])<bdi dir="ltr">{{ $money($l['amounts'][$c] ?? null) }}</bdi>@endif</td>@endforeach @if ($drawn)<td class="draw" aria-hidden="true"><svg focusable="false"><rect class="{{ str_starts_with((string) ($l['amounts']['amount'] ?? ''), '-') ? 'neg' : '' }}" width="{{ $drawn[$i] ?? 0 }}%" height="100%" rx="3"/></svg></td>@endif</tr>
            @endif
        @endforeach</tbody></table></div>
    @endif
    @endif
    @if ($s['notes'])<ul class="sl-notes">@foreach ($s['notes'] as $n)<li>{{ $n }}</li>@endforeach</ul>@endif
</section>
@foreach ($charts as $c)@include('partials.charts.' . $c['type'], ['company' => $f['company']])@endforeach
@if ($tiles)@include('partials.charts.tiles', ['c' => $tiles, 'question' => 'أيُّ الحسابات أخذ أكثرَ المصروف؟', 'url' => fn (?array $open) => \App\Support\Insights\Books\BooksScreen::linesUrl($f['company'], $open)])@endif
@include('companybooks._source', ['of' => [$s]])
@endsection
