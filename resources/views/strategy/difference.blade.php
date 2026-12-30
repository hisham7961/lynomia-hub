@extends('layouts.app')
@section('title', 'الفرق بين نسختين')
@section('content')
@php $how = ['added' => 'أُضيف', 'removed' => 'حُذف', 'changed' => 'تغيّر']; @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🧭</span><div><h2>النسخة {{ $from->version }} والنسخة {{ $to->version }}</h2><p><a href="{{ route('strategy.show', $p->id) }}">{{ $p->name }}</a></p></div></div>
@if ($all->count() > 2)<nav class="wq-vers" aria-label="النسخ">@foreach ($all->slice(1) as $x)<a class="{{ $x->version === $to->version ? 'on' : '' }}" href="{{ route('strategy.difference', [$p->id, 'to' => $x->version]) }}">النسخة {{ $x->version }}</a>@endforeach</nav>@endif
<section class="wq-box">
@if (filled($to->because))<p class="wq-say"><b>لماذا:</b> {{ $to->because }}</p>@endif
@if (filled($to->trade_off))<p class="wq-say"><b>ما نتركه لأجلها:</b> {{ $to->trade_off }}</p>@endif
@if ($d['eased'])<p class="wq-say wn"><b>صار أسهل:</b> {{ implode(' ', $d['eased']) }}</p>@endif
@if (! $d['rows'])<p class="wq-nil">لا فرقَ بينهما فيما يظهر لحسابك.</p>
@else<ul class="wq-diff">@foreach ($d['rows'] as $x)
    @if ($x['how'] !== 'changed')@php $side = $x['how'] === 'added' ? 'to' : 'from'; $tag = $x['how'] === 'added' ? 'ins' : 'del'; @endphp<li><h3>{{ $x['part'] }}: {{ $how[$x['how']] }}</h3><{{ $tag }}><b>{{ $x['name'] }}</b>@foreach ($x['fields'] as $f)<br>{{ $f['label'] }}: {{ $f[$side] }}@endforeach</{{ $tag }}></li>@continue @endif
    @foreach ($x['fields'] as $f)<li><h3>{{ $x['part'] }}: {{ $x['name'] }}@if ($f['label'] !== $x['name'])، {{ $f['label'] }}@endif</h3>@if ($f['from'] !== null)<del>{{ $f['from'] }}</del>@endif @if ($f['to'] !== null)<ins>{{ $f['to'] }}</ins>@endif</li>@endforeach
@endforeach</ul>@endif
</section>
@endsection
