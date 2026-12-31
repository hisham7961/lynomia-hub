@extends('layouts.app')
@section('title', 'ملفُّ الشركة')
@section('content')
@php
    use App\Support\Law\Facts\FactKey;
    $may = $mayWrite && ! $isPast; $id = $c->id;
    $to = fn ($f) => $may ? route('law.fact', ['of' => 'company', 'id' => $id, 'fact' => $f->id]) : null;
    $write = fn (string $k) => $may ? route('law.fact', ['of' => 'company', 'id' => $id, 'key' => $k]) : null;
@endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🏛️</span><div><h2>{{ $name }}</h2><p>كيف تربح، وأين ولمن تبيع، وما حدودُها. لكلِّ سطرٍ تاريخُه ومن أين عُرف.</p></div><div class="spacer"></div><a class="btn ghost" href="{{ route('m.show', ['companies', $id]) }}">صفحةُ الشركة</a></div>
@if ($isPast)<p class="wq-say wn"><b>هكذا كان في <bdi>{{ $day }}</bdi></b> بما هو مكتوبٌ اليوم. <a href="{{ route('law.company', $id) }}">عُد إلى اليوم</a></p>@endif
<section class="sl-src">@foreach (['model', 'market', 'position', 'limits'] as $in)
    @if ($keys = array_values(array_filter(FactKey::of('company'), fn ($k) => FactKey::KEYS[$k]['in'] === $in && ($private || ! FactKey::isPrivate($k)))))<h3>{{ FactKey::SECTIONS[$in] }}</h3>
    <dl class="lw-d">@include('law._facts', ['rows' => array_merge(array_fill_keys($keys, []), $facts->only($keys)->all())])</dl>@endif
@endforeach</section>
@if ($after->isNotEmpty() && ! $isPast)<section class="sl-src"><h3>يبدأ لاحقاً</h3><ul class="lw-l">@foreach ($after as $f)@include('law._fact', ['f' => $f, 'src' => ['label' => null, 'url' => null, 'note' => FactKey::label($f->fact_key), 'hidden' => false], 'to' => $to($f)])@endforeach</ul></section>@endif
<form method="GET" action="{{ route('law.company', $id) }}" class="sl-ask" aria-label="الملفُّ في يومٍ مضى"><label>كيف كان في يومٍ مضى؟<input class="inp mono" type="date" name="on" max="{{ today()->subDay()->toDateString() }}" value="{{ $isPast ? $day : '' }}" required></label><button class="btn">اعرضه</button></form>
@if ($log !== null)@include('law._log')@else<p><a class="btn ghost sm" href="{{ route('law.company', [$id, 'log' => 1]) }}">ما كُتب فيه ومن كتبه</a></p>@endif
@endsection
