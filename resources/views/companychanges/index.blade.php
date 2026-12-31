@extends('layouts.app')
@section('title', 'ما تغيّر')
@section('content')
@php
    $tone = ['high' => 'bad', 'medium' => 'wn', 'low' => ''];
    $word = ['high' => 'عاجلة', 'medium' => 'مهمّة', 'low' => 'للعلم'];
@endphp
<div class="lx-head" style="--mh:var(--azure)">
    <span class="lx-ico" aria-hidden="true">🔎</span><div><h2>ما تغيّر</h2><p>أرقامٌ خرجت عمّا اعتادته الشركة. كلُّ ملاحظةٍ برقمها وفترتها ومصدرها، والقرارُ لك</p></div>
</div>
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لا شركةَ مفعَّلٌ لها هذا الرصدُ بعد. فعّل «ما تغيّر» لها، ويلزمه «مبيعات أودو المستوردة».' : 'لم يُفعَّل هذا الرصدُ لأيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
@if (count($companies) > 1)
<form method="GET" action="{{ route('companychanges.index') }}" class="sl-ask" aria-label="اختيار الشركة">
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $company)>{{ $n }}</option>@endforeach</select></label><button class="btn">عرض</button></form>
@endif
<p class="sl-note">{{ $s['says'] }}</p>
@foreach ($s['groups'] as $g => $group)
@php $found = array_merge([], ...array_column($group['items'], 'changes')); $next = $follows[$g]; @endphp
@if ($found)
<section class="sl-change" aria-labelledby="cc-{{ $g }}"><h3 id="cc-{{ $g }}">{{ $group['label'] }}</h3>
    <ul class="dfr-top">@foreach ($found as $c)<li><a href="{{ $c['link'] }}">{{ $c['title'] }}</a>
        <span class="now">@include('companychanges._value', ['x' => $c['facts'][0]])<br><small>{{ $c['facts'][0]['label'] }}</small></span>
        <p class="dfr-was"><span class="bdg {{ $tone[$c['severity']] }}">{{ $word[$c['severity']] }}</span> @isset($c['facts'][1]){{ $c['facts'][1]['label'] }}: @include('companychanges._value', ['x' => $c['facts'][1]]). @endisset
            @include('companychanges._dates', ['d' => $c['period']]).@if ($c['alert'])@if ($c['alert']['by']) أقرّ بها {{ $c['alert']['by'] }} يوم <bdi dir="ltr">{{ $c['alert']['on'] }}</bdi>.@else نُبّه عليها يوم <bdi dir="ltr">{{ $c['alert']['since'] }}</bdi>.@endif @endif</p></li>@endforeach</ul>
    @if ($next['task'] && $next['task']['open'])<p class="sl-note">المتابعةُ جارية: <a href="{{ route('m.show', ['tasks', $next['task']['id']]) }}">{{ $next['task']['title'] }}</a></p>
    @elseif ($next['taken'])<p class="sl-note">المتابعةُ جاريةٌ عند زميلٍ لك.</p>
    @elseif ($next['proposal'])<p class="sl-note">مهمّةُ مراجعةٍ لهذه المجموعة تنتظر قرارك. <a href="{{ $found[0]['link'] }}#followup">انظر وقرّر</a></p>@endif
</section>
@endif
@endforeach

@if ($s['plan'])
<section class="sl-change" aria-labelledby="cc-plan"><h3 id="cc-plan">الخطة والموازنة</h3>
    <ul class="dfr-top">@foreach ($s['plan'] as $p)<li><a href="{{ $p['open'] }}">{{ $p['title'] }}</a>@isset($p['facts'][0]) <span class="now">@include('companychanges._value', ['x' => $p['facts'][0]])<br><small>{{ $p['facts'][0]['label'] }}</small></span>@endisset
        <p class="dfr-was">{{ $p['body'] }}@foreach (array_slice($p['facts'], 1) as $x) {{ $x['label'] }}: @include('companychanges._value').@endforeach</p></li>@endforeach</ul>
    <p class="sub">التنبيهُ عنهما من صفحتيهما، فلا يُعاد هنا.</p>
</section>
@endif

@if ($s['groups'])
<section class="sl-src" aria-labelledby="cc-looked"><h3 id="cc-looked">ما نُظر فيه</h3>
    <dl>@foreach ($s['groups'] as $group)@foreach ($group['items'] as $i)
        <div><dt>{{ $i['title'] }}</dt><dd class="dfr-was">
            {{ match (true) { $i['state'] === 'unknown' => 'لا يُعرف: ' . $i['reason'] . '.', $i['state'] === 'idle' => $i['reason'] . '.', $i['changes'] !== [] => \App\Support\Platform\Counted::of(count($i['changes']), 'note') . ' أعلاه.', default => 'لا شيءَ يُلاحظ.' } }}
            @if ($i['period'])@include('companychanges._dates', ['d' => $i['period']])@if ($i['against'])، مقابل @include('companychanges._dates', ['d' => $i['against']])@endif.@endif
            @if ($i['state'] === 'ok' && ! $i['judged']) لم يُنبَّه عليه، لأن في مصدره ما يُراجع أوّلاً.@endif
            @foreach ($i['notes'] as $n)<br>{{ $n }}@endforeach</dd></div>@endforeach @endforeach
        @if ($s['hidden'])<div><dt>محجوبٌ عن حسابك</dt><dd class="dfr-was">{{ implode('، ', $s['hidden']) }}.</dd></div>@endif</dl>
    <details class="sl-table"><summary>متى تُلاحظ كلُّ واحدة</summary>
        <dl>@foreach ($s['groups'] as $group)@foreach ($group['items'] as $i)<div><dt>{{ $i['title'] }}</dt><dd>{{ $i['rule'] }}</dd></div>@endforeach @endforeach</dl></details>
</section>
@endif

@if ($limit)
<section class="sl-next" id="limit" aria-labelledby="cc-limit"><h3 id="cc-limit">حدُّ الدفعة الكبيرة</h3>
    <p>@if ($limit['amount'] === null)لم يُكتب بعد، فلا يُنظر في الدفعات.@else {{ $fig($limit['amount'], $limit['currency']) }}. كلُّ دفعةٍ واردةٍ تبلغه تُلاحظ.@endif @unless ($limit['may'])يكتبه المالك.@endunless</p>
    @if ($limit['may'])
    <form method="POST" action="{{ route('companychanges.limit') }}" class="sl-task">@csrf<input type="hidden" name="company" value="{{ $company }}">
        <label>الحدُّ بعملة الدفاتر، واتركه فارغاً لرفعه <input class="inp" name="limit" inputmode="decimal" maxlength="24" value="{{ old('limit', $limit['amount']) }}"></label>
        @error('limit')<p class="sl-note bad" role="alert">{{ $message }}</p>@enderror
        <button class="btn">احفظ الحدّ</button></form>@endif
</section>
@endif
@endif
@endsection
