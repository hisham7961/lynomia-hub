@extends('layouts.app')
@section('title', 'بحثُ الرسائل')
@section('content')

<form method="GET" action="{{ route('search.messages') }}" class="sx-ask {{ $q === '' ? 'big' : '' }}" role="search">
    <label for="msg-q">بحثُ الرسائل</label>
    <div><input class="inp" id="msg-q" type="search" name="q" value="{{ $q }}" placeholder="اكتب كلمةً من الرسالة…" autofocus>
    <button class="btn p" type="submit">بحث</button></div>
    <p class="tk-hint">في الخلاصة والقنوات والمحادثات، ما تراه أنت فقط</p>
</form>

@if ($q !== '' && mb_strlen($q) < 2)
    <div class="note wn">اكتب حرفين على الأقل.</div>
@elseif ($q !== '')
    <p class="tk-hint sx-n">{{ $resultsN }} نتيجة لِـ«{{ $q }}»{{ $resultsN > 50 ? ' — معروضٌ منها الأحدثُ' : '' }}</p>
    <div class="sx-said">
    @forelse ($results as $row)
        <a href="{{ $row['link'] }}">
            <span class="cv-ava {{ 'h-' . \App\Support\Platform\Modules\Face::hue($row['author'] ?? null) }}"><span>{{ mb_substr($row['author'] ?? '؟', 0, 1) }}</span></span>
            <div><b>{{ $row['author'] ?? 'غير معروف' }}</b><small>{{ $row['icon'] }} {{ $row['kind'] }}، {{ optional($row['when'])->diffForHumans() }}</small>
                <q>{{ $row['excerpt'] }}</q></div>
        </a>
    @empty
        @include('partials.empty', ['icon' => '🔎', 'text' => 'لا رسائل تطابق «' . $q . '» فيما تراه.'])
    @endforelse
    </div>
@endif

@endsection
