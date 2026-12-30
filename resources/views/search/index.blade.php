@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'نتائج البحث')
@section('content')
@php $dests = $dests ?? []; $few = mb_strlen($q) < 2; @endphp
<form class="sx-ask {{ $few ? 'big' : '' }}" method="GET" action="{{ route('search') }}" role="search">
    <label for="sx-q">{{ $few ? 'عمَّ تبحث؟' : 'نتائج البحث الشامل' }}</label>
    <div><input class="inp" id="sx-q" type="search" name="q" value="{{ $q }}" placeholder="اسمٌ أو رقمٌ أو كلمة…" autofocus>
    <button class="btn p" type="submit">بحث</button></div>
    @if ($few)<p class="tk-hint">اكتب حرفين على الأقل للبحث في كل الوحدات</p>@endif
</form>

@if (count($dests))
    {{-- وجهات النظام المطابقة: البحث يوصلك لأي صفحة أو قسم بالاسم --}}
    <nav class="sx-go" aria-label="صفحات وأقسام"><span>صفحات وأقسام</span>
        @foreach (array_slice($dests, 0, 12) as $d)<a href="{{ $d['u'] }}">{{ $d['t'] }}</a>@endforeach
        @if (count($dests) > 12)<details class="tk-more"><summary>و{{ count($dests) - 12 }} صفحةً أخرى</summary>@foreach (array_slice($dests, 12) as $d)<a href="{{ $d['u'] }}">{{ $d['t'] }}</a> @endforeach</details>@endif
    </nav>
@endif
@if ($few)
@elseif (! count($groups))
    @unless (count($dests))
        @include('partials.empty', ['icon' => '🔎', 'text' => 'لا نتائج لـ«' . $q . '» في أي وحدة'])
    @endunless
@else
    <div class="sx-page">
        {{-- فهرسُ النتائج: أين وُجدت الكلمةُ وكم مرّة --}}
        <nav class="sx-toc" aria-label="الوحدات التي فيها نتائج">
            <p>{{ count($groups) }} وحدة فيها نتائج لـ«{{ $q }}»</p>
            @foreach ($groups as $g)<a href="#sx-{{ $g['module'] }}">{{ $g['label'] }}<b>{{ number_format($g['count']) }}</b></a>@endforeach
        </nav>
        <div class="sx-all">
        @foreach ($groups as $g)
            @php $look = hub_mod_look($g['module']); @endphp
            <section id="sx-{{ $g['module'] }}" class="{{ 'h-' . ($look['hue']) }}">
                <h3><i aria-hidden="true">{{ $look['icon'] }}</i>{{ $g['label'] }}
                    <a href="{{ route('m.index', [$g['module'], 'q' => $q]) }}">{{ $g['count'] > count($g['rows']) ? 'كل الـ' . number_format($g['count']) : 'داخل الوحدة' }} ←</a></h3>
                @foreach ($g['rows'] as $row)
                    <a class="sx-hit" title="{{ \Illuminate\Support\Str::limit(FieldMask::title($g['module'], $row), 70) }}" href="{{ route('m.show', [$g['module'], $row->id]) }}">
                        <span>{!! preg_replace('/(' . preg_quote(e($q), '/') . ')/iu', '<mark>$1</mark>', e(\Illuminate\Support\Str::limit(FieldMask::title($g['module'], $row), 70))) !!}</span>
                        @if ($g['status'] && $row->{$g['status']})<span class="bdg {{ hub_tone($row->{$g['status']}) }}">{{ $row->{$g['status']} }}</span>@endif
                    </a>
                @endforeach
            </section>
        @endforeach
        </div>
    </div>
@endif
@endsection
