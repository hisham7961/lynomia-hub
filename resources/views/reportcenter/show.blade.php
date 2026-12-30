@extends('layouts.app')
@section('title', $d->title)
@section('content')
@php
    $cur = $a['currency_label'] ?? ''; $h = $a['headline']; $company = $run->filters->company;
    $v = fn (?string $x, string $type, bool $sign = false) => $x === null ? '—' : match ($type) { 'money', 'number' => $money($x, $sign), 'percent' => $money($x, $sign) . '%', default => $x };
    $ltr = fn (string $type) => $type !== 'text';
@endphp
<div class="lx-head" style="--mh:var(--teal)">
    <span class="lx-ico" aria-hidden="true">📊</span><div><h2>{{ $d->title }}</h2><p>{{ $d->question }}</p></div>
    <div class="spacer"></div><a class="btn ghost sm" href="{{ route('reportcenter.index') }}">كلُّ التقارير</a>
</div>
<form method="GET" action="{{ $d->url() }}" class="sl-ask" aria-label="اختيارات التقرير">
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($run->filters->companies as $id => $n)<option value="{{ $id }}" @selected($id === $company)>{{ $n }}</option>@endforeach</select></label>
    @if ($d->takes('period'))<label>{{ $d->atDay ? 'في نهاية' : 'الفترة' }} <select class="inp" name="period" data-submit-on-change>@foreach (\App\Support\Insights\Sales\SalesScreen::PERIODS as $k => $n)<option value="{{ $k }}" @selected($k === $f['period'])>{{ $n }}</option>@endforeach</select></label>
    @if ($f['period'] === 'custom')<label>من <input class="inp" type="date" name="from" value="{{ $f['from'] }}" required></label><label>إلى <input class="inp" type="date" name="to" value="{{ $f['to'] }}" required></label>@endif @endif
    @if ($d->takes('compare'))<label>مقابل <select class="inp" name="compare" data-submit-on-change>@foreach (\App\Support\Metrics\DateRange::MODES as $k => $n)<option value="{{ $k }}" @selected($k === $f['compare'])>{{ $n }}</option>@endforeach</select></label>@endif
    @if ($d->takes('by'))<label>بحسب <select class="inp" name="by" data-submit-on-change>@foreach (\App\Support\Metrics\SalesQuestion::BY as $k => $n)<option value="{{ $k }}" @selected($k === $f['by'])>{{ $n }}</option>@endforeach</select></label>@endif
    @if ($d->takes('state'))<label>الحال <select class="inp" name="state" data-submit-on-change>@foreach (\App\Support\Insights\Commerce\StockScreen::filters() as $k => $n)<option value="{{ $k }}" @selected($k === $f['state'])>{{ $n }}</option>@endforeach</select></label>@endif
    <button class="btn">عرض</button>
</form>
@if ($run->filters->bad)<p class="sl-note bad" role="alert">تعذّرت قراءةُ الفترة: {{ $run->filters->bad }}. المعروضُ الشهرُ حتى أمس.</p>@endif

<section class="sl-change" aria-labelledby="rc-h1">
@if ($h === null)
    <h3 id="rc-h1">{{ $d->title }}: غيرُ متاح</h3><p class="sl-note bad">{{ $a['reason'] }}.</p>
@else
    <h3 id="rc-h1">{{ $h['label'] }} <small class="dfr-when"><bdi>{{ $run->when() }}</bdi></small></h3>
    <p class="sl-fig"><bdi dir="ltr">{{ $v($h['value'], $h['type']) }}</bdi>@if ($h['type'] === 'money') <small>{{ $cur }}</small>@endif
        @if ($h['previous'] !== null)<span><i aria-hidden="true">{{ ['down' => '▼', 'up' => '▲'][$h['direction']] ?? '=' }}</i> <bdi dir="ltr">{{ $money($h['delta'], true) }}</bdi>@if ($h['pct'] !== null) <bdi dir="ltr">({{ $money($h['pct'], true) }}%)</bdi>@endif، وكان <bdi dir="ltr">{{ $money($h['previous']) }}</bdi></span>
        @elseif ($a['comparison_reason'])<span class="nil">بلا مقارنة: {{ $a['comparison_reason'] }}</span>@endif</p>
    @if ($h['previous'] !== null)<p class="rc-ag">المقابلة: @include('reportcenter._against', ['against' => $run->against()])</p>@endif
    @unless ($a['complete'])<p class="sl-note bad">مصدرُ هذه الفترة لم يصل كاملاً بعد، فلا تعتمد الرقمَ نهائيّاً.</p>@endunless
    @foreach ($a['gaps'] as $g)<p class="sl-note bad">{{ $g }}</p>@endforeach
    @if ($a['measures'])<dl class="sl-counts">@foreach ($a['measures'] as $m)<div><dt>{{ $m['label'] }}</dt><dd><bdi dir="ltr">{{ $v($m['value'], $m['type']) }}</bdi></dd></div>@endforeach</dl>@endif
@endif
    @if ($a['notes'])<ul class="sl-notes">@foreach ($a['notes'] as $n)<li>{{ $n }}</li>@endforeach</ul>@endif
</section>

@foreach ($a['charts'] as $c)@include('partials.charts.' . $c['type'])@endforeach

@if ($h !== null)
<section class="sl-change dfr-doc" aria-labelledby="rc-h2"><header><h3 id="rc-h2">التفصيل</h3>
    <div class="rc-acts"><a class="btn ghost sm" href="{{ $a['source_url'] }}">افتح شاشتَه</a>
    @if ($export)<form method="POST" action="{{ route('reportcenter.export', $d->key) }}">@csrf @foreach ($keep as $k => $x)<input type="hidden" name="{{ $k }}" value="{{ $x }}">@endforeach<button class="btn ghost sm">نزّل CSV</button></form>@endif</div></header>
    @if ($rows->isEmpty())@include('partials.empty', ['text' => 'لا صفوفَ في هذه الاختيارات. هذا فراغٌ مقروءٌ من المصدر.'])
    @else
    <div class="tblwrap"><table class="tbl dfr-t rc-t"><caption class="vh">{{ $d->title }}</caption>
        <thead><tr>@foreach ($a['columns'] as $c)<th scope="col">{{ $c['label'] }}</th>@endforeach</tr></thead>
        <tbody>@foreach ($rows as $r)
            @if ($r['level'] === 'heading')<tr class="heading"><th scope="colgroup" colspan="{{ count($a['columns']) }}">{{ $r['cells']['label'] }}</th></tr>
            @else<tr @if ($r['level'] !== 'row') class="{{ $r['level'] }}"@endif>@foreach ($a['columns'] as $i => $c)@php $x = $r['cells'][$c['key']] ?? null; @endphp
                <td class="{{ $ltr($c['type']) ? 'mono' : '' }}">@if ($r['url'] && in_array($c['key'], ['label', 'name'], true))<a href="{{ $r['url'] }}">{{ $x }}</a>@elseif ($ltr($c['type']))<bdi dir="ltr">{{ $v($x, $c['type']) }}</bdi>@else{{ $x ?? '' }}@endif</td>@endforeach</tr>@endif
        @endforeach</tbody></table></div>
    @include('partials.pagination', ['paginator' => $rows])
    @endif
</section>
@endif

<section class="sl-next" aria-labelledby="rc-h3"><h3 id="rc-h3">احفظه باسم</h3>
    <p class="sub">يُحفظ السؤالُ لا الأرقام: {{ $run->filters->words() }}. {{ ($f['period'] ?? '') === 'custom' ? 'وفترتُه بتاريخين ثابتين، فلا يُجدول.' : 'ثم اختر متى يصل، ولمن.' }}</p>
    <form method="POST" action="{{ route('reportcenter.save', $d->key) }}" class="sl-task">@csrf @foreach ($keep as $k => $x)<input type="hidden" name="{{ $k }}" value="{{ $x }}">@endforeach
        <label class="wide">الاسم <input class="inp" name="name" maxlength="60" required value="{{ old('name', mb_substr($d->title . '، ' . $run->filters->name(), 0, 60)) }}"></label>
        @error('name')<p class="sl-note bad" role="alert">{{ $message }}</p>@enderror
        <button class="btn p">احفظ التقرير</button></form>
    @if ($boards)
    <p class="sub">أو ضع رقمَه الأوّل ومقارنتَه على لوحةٍ من لوحاتك. ومن يفتحها يراه بحقوقه هو.</p>
    <form method="POST" action="{{ route('reportcenter.pin', $d->key) }}" class="sl-task">@csrf @foreach ($keep as $k => $x)<input type="hidden" name="{{ $k }}" value="{{ $x }}">@endforeach
        <label>اللوحة <select class="inp" name="board">@foreach ($boards as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select></label>
        <button class="btn">أضفه إلى لوحة</button></form>
    @endif
</section>

<section class="sl-src" aria-labelledby="rc-h4"><h3 id="rc-h4">من أين هذه الأرقام</h3>
    <dl>@if ($a['definition'])<div><dt>التعريف</dt><dd>{{ $a['definition'] }}</dd></div>@endif<div><dt>المصدر</dt><dd>{{ $d->source }}، مستوردةً للقراءة. ولا تُجمع مع سجلّات Hub.</dd></div>
        <div><dt>اكتمل حتى</dt><dd>@if ($a['complete_through'])<bdi dir="ltr">{{ \Carbon\CarbonImmutable::parse($a['complete_through'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i') }}</bdi>@else لم يكتمل بعد @endif</dd></div></dl></section>
@endsection
