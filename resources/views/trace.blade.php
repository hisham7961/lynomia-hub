@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'خيط التتبع')
@section('content')
<div class="hero">
    <div>
        <h2>🧵 خيط التتبع الكامل</h2>
        <div class="sub">من الفكرة إلى النشر، مروراً بالسجل الذي بدأت منه</div>
    </div>
</div>

@php
    // الخيط لا يقفز مرحلة — فالفراغ الوحيد الممكن هو انقطاعه عند طرفيه
    $spineKeys = ['requests', 'feats', 'tasks', 'changes', 'deploys'];
    $has = array_map(fn ($k) => $cols[$k] && $cols[$k]['rows']->count(), array_combine($spineKeys, $spineKeys));
    $cutOff    = collect($cols)->contains(fn ($c) => $c && $c['cut']);
    $upBreak   = ! $has['requests'] && ! ($cols['requests']['cut'] ?? false) && ($has['feats'] || $has['tasks'] || $has['changes'] || $has['deploys']);
    $downBreak = ! $has['deploys'] && ! ($cols['deploys']['cut'] ?? false) && ($has['requests'] || $has['feats'] || $has['tasks'] || $has['changes']);
@endphp
@if ($cutOff)<div class="flash" style="margin-bottom:12px">🔒 الخيط يقف عند رابطٍ محجوب عن دورك، وما بعده لا يُعرض.</div>@endif
@if ($upBreak || $downBreak)
    <div class="flash wn" style="margin-bottom:12px">
        @if ($upBreak)⚠️ الخيط <b>لا يصل لطلب أصلي</b> — لا نعرف لماذا وُلد هذا العمل. اربط المتطلب بطلبه من حقل «خيط التتبع».<br>@endif
        @if ($downBreak)⏳ الخيط <b>لم يبلغ النشر بعد</b> — إما العمل جارٍ فعلاً أو الرابط لم يُسجَّل.@endif
    </div>
@endif

<div class="rz-trace">
    @foreach ($order as $st)
        @php $c = $cols[$st]; $tn = $c ? $c['rows']->count() : 0; $here = $c && $c['rows']->contains('id', $id); @endphp
        <section class="{{ ! $c ? 'shut' : ($here ? 'here' : ($tn ? 'has' : 'none')) }}">
            <header><i aria-hidden="true">{{ $c ? $tn : '🔒' }}</i><h3>{{ $titles[$st] }}</h3><small>{{ $c ? $c['def']['label'] : 'محجوبة عن دورك' }}</small></header>
            @if (! $c)
                <p>لا تملك رؤية هذه الوحدة</p>
            @else
                <ul>
                @forelse ($c['rows'] as $r)
                    @php $sc = $c['def']['status'] ?? null; @endphp
                    <li class="{{ $r->id === $id ? 'me' : '' }}" @if ($r->id === $id) aria-current="true" @endif>
                        <a href="{{ route('m.show', [$st, $r->id]) }}">{{ \Illuminate\Support\Str::limit(FieldMask::title($st, $r) ?: $r->id, 60) }}</a>
                        <span>@if ($sc && $r->{$sc})<b>{{ $r->{$sc} }}</b>@endif
                            @if ($st === 'feats' && isset($r->test) && $r->test)<b class="bdg {{ $r->test === 'نجح' ? 'ok' : ($r->test === 'فشل' ? 'bad' : '') }}">اختبار: {{ $r->test }}</b>@endif
                            <time class="mono">{{ optional($r->created_at)->format('m-d') }}</time></span>
                    </li>
                @empty
                    <li class="nil">{{ $c['cut'] ? 'الرابط إليها محجوب عن دورك' : 'لا سجلات في هذه المرحلة' }}</li>
                @endforelse
                </ul>
                <a class="btn ghost xs" href="{{ route('m.index', $st) }}">فتح الوحدة</a>
            @endif
        </section>
    @endforeach
</div>
<details class="rz-how"><summary>كيف يُبنى الخيط؟</summary><div>
        الروابط صريحة لا تخمينية: المتطلب يشير لطلبه بحقل «الطلب الأصلي»، والمهمة لمتطلبها،
        والتغيير لمهمته، والنشر لتغييره وإصداره وحادثه إن وقع.<br>
        📍 السجل الذي بدأت منه مُعلَّم — والمرحلة الفارغة بين مرحلتين موصولتين تعني رابطاً لم يُسجَّل، لا عملاً لم يحدث.
</div></details>
@endsection
