@extends('layouts.app')
@section('title', 'دليلُ القنوات')
@section('content')

<div class="tk-top"><h2>دليلُ القنوات</h2><p>{{ $channels->count() }} قناة يمكنك الانضمامُ إليها، والمغلقةُ بالدعوة</p>
    <a class="btn ghost sm" href="{{ route('conversations.index') }}">قنواتي</a></div>

@if (session('ok'))<div class="note ok">{{ session('ok') }}</div>@endif

<div class="ch-dir">
    @forelse ($channels as $ch)
        <article class="{{ 'h-' . \App\Support\Platform\Modules\Face::HUES[crc32((string) $ch->id) % 8] }}">
            <h3># {{ $ch->title ?: 'قناةٌ بلا اسم' }}</h3>
            {{-- الكراسي: أهلُ القناة الآن، والمقعدُ الخالي لك --}}
            <div class="ch-seats" aria-hidden="true">@for ($i = 0; $i < min(7, (int) $ch->members_count); $i++)<i></i>@endfor<i class="you"></i></div>
            <p>{{ $ch->members_count }} عضواً، {{ $ch->visibility === 'public' ? '🌐 عامّة' : '🏢 الشركة' }}</p>
            <form method="POST" action="{{ route('conversations.join', $ch->id) }}" class="inline">
                @csrf<button class="btn p" type="submit">انضمام</button>
            </form>
        </article>
    @empty
        @include('partials.empty', ['icon' => '🧭', 'text' => 'لا قنواتٍ مفتوحةً للانضمام الآن — القنواتُ الخاصّةُ بالدعوة.'])
    @endforelse
</div>

@endsection
