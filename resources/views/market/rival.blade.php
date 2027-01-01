@extends('layouts.app')
@section('title', $name)
@section('content')
@php
    $post = route('market.act');
@endphp
<div class="lx-head" style="--mh:var(--azure)"><span class="lx-ico" aria-hidden="true">🔭</span><div><h2>{{ $name }}</h2><p>أصنافُه وأسعارُها كما رآها زملاؤك{{ $rival->market ? '. ' . $rival->market : '' }}</p></div><div class="spacer"></div>
    <a class="btn" href="{{ route('market.index', ['company' => $company]) }}">كل المنافسين</a><a class="btn" href="{{ route('m.show', ['competitors', $rival->id]) }}">سجلُّه</a></div>
@include('strategy._company', ['to' => 'market.rival', 'with' => ['id' => $rival->id]])
@if (! $sees)<p class="wq-say wn">أسعارُ المنافسين محجوبةٌ عن دورك. ترى أصنافَه بلا أسعار.</p>@endif

@foreach ($rows as $r)@include('market._item', ['r' => $r])@endforeach
@if ($more)<p class="wq-nil">وبقي {{ \App\Support\Platform\Counted::of($more, 'item') }} غير معروض.</p>@endif

@if ($pages)<section class="sl-src" style="overflow-wrap:anywhere"><h3>صفحاتُه التي نراقبها</h3><ul class="wq-acted">@foreach ($pages as $p)<li><span><a href="{{ route('market.pages', ['company' => $company]) }}#p-{{ $p['id'] }}">{{ $p['name'] }}</a></span><small>{{ $p['waiting'] ? \App\Support\Platform\Counted::of($p['waiting'], 'change') . ' لم يُقرأ' : $p['said'] }}</small></li>@endforeach</ul></section>@endif

@if ($mayWrite)
<section class="sl-next" id="add"><h3>{{ $rows ? 'صنفٌ آخر' : 'ابدأ بأول صنفٍ له' }}</h3><p>اكتبه كما يسمّيه هو. والسعرُ بيوم رؤيته ورابطه.</p>
    @php $was = fn (string $f, $d = null) => old('do') === 'add' ? old($f) : $d; @endphp
    <form method="POST" action="{{ $post }}" class="sl-task">@csrf<input type="hidden" name="do" value="add"><input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="rival" value="{{ $rival->id }}">
        @include('market._item_fields', ['i' => null, 'was' => $was])
        @if ($mayPrice)@include('market._price_fields', ['was' => $was, 'need' => false])@endif
        @include('market._more_fields', ['was' => $was, 'i' => null, 'box' => 'sl-task', 'parts' => $mayPrice ? ['item', 'price'] : ['item']])
        <button class="btn p">أضف الصنف</button></form></section>
@endif

@if ($undated)<section class="sl-src"><h3>في سجله بلا تاريخ</h3><p class="sl-note">{{ $undated }}</p><p class="wq-nil">لا يومَ لهذا السعر ولا رابط، فلا يدخل مقارنة. من يفتح الصفحةَ اليوم يسجّل السعرَ بيومه أعلاه.</p></section>@endif
@endsection
