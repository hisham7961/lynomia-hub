@extends('layouts.app')
@section('title', 'نشاط الموظفين')
@section('content')
@php $onlineNow = collect($rows)->where('online', true)->count(); @endphp
@include('partials.pagehead', ['icon' => '🕵️', 'title' => 'نشاط الموظفين', 'crumb' => 'النظام',
    'sub' => 'من نشاط النظام نفسه وداخله فقط: من متصلٌ الآن، وامتدادُ يومه من أول فتحٍ إلى آخر ظهور'])
<p class="se-sum"><b>{{ $onlineNow }}</b> متصل الآن من {{ count($rows) }}</p>
{{-- كلُّ شخصٍ مسارُ يومٍ من ٢٤ ساعة: يبدأ عند أول فتحٍ وينتهي عند آخر ظهور --}}
<ul class="au-pres">
    <li class="au-hrs" aria-hidden="true"><span></span><i>@foreach ([0, 6, 12, 18, 24] as $h)<s>{{ $h }}:00</s>@endforeach</i></li>
    @foreach ($rows as $r)
        @php
            $last = $r->last ? \Illuminate\Support\Carbon::parse($r->last) : null;
            $first = $r->first ? \Illuminate\Support\Carbon::parse($r->first) : null;
            $pct = fn ($c) => round(($c->hour * 60 + $c->minute) / 14.4, 2);
            $f = $first ? $pct($first) : null;
            $t = $first && $last && $last->isSameDay($first) ? max($f + .8, $pct($last)) : ($f !== null ? $f + .8 : null);
        @endphp
        <li class="{{ $r->online ? 'on' : '' }}">
            <span><b>{{ $r->u->name }}</b>@if (hub_is_owner($r->u)) <em>مالك</em>@endif
                <small>@if ($r->online)متصل الآن@elseif ($last)<span title="{{ $r->last }}">آخر ظهور منذ {{ $last->diffForHumans(null, true) }}</span>@else لم يدخل بعد@endif</small></span>
            <i class="au-day24">@if ($f !== null)<s style="inset-inline-start:{{ $f }}%;width:{{ min(100 - $f, $t - $f) }}%"></s><span class="vh">أول فتح {{ $first->format('H:i') }}</span>@else<small>لم يفتح النظام اليوم</small>@endif</i>
            <p>@if ($first)<bdi class="mono ltr">{{ $first->format('H:i') }}</bdi> ← <bdi class="mono ltr">{{ $last?->format('H:i') }}</bdi>@elseif ($last)<bdi class="mono ltr">{{ $last->format('Y-m-d H:i') }}</bdi>@endif
                <small>{{ (int) $r->visits }} زيارة، {{ (int) $r->actions }} فعل اليوم</small></p>
            <a class="btn ghost xs" href="{{ route('activity.show', $r->u->id) }}">التفاصيل<span class="vh"> {{ $r->u->name }}</span></a>
        </li>
    @endforeach
</ul>
@endsection
