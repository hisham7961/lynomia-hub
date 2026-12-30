@extends('layouts.app')
@section('title', 'القنوات')
@section('content')

<div class="tk-top"><h2>القنوات</h2><p>{{ $channels->count() ? 'لكلِّ موضوعٍ قناتُه وأهلُها' : 'لا قنواتٍ بعد' }}</p>
    <a class="btn ghost sm" href="{{ route('conversations.directory') }}">🧭 دليلُ القنوات</a>
    <a class="btn p sm" href="#new-ch">＋ قناةٌ جديدة</a></div>
@if (session('ok'))<div class="note ok">{{ session('ok') }}</div>@endif

<div class="ch-wall">
    @forelse ($channels as $ch)
        @php $fav = in_array($ch->id, $favIds ?? [], true); $u = ($unread ?? [])[$ch->id] ?? 0; $cl = in_array($ch->audience, ['client', 'both'], true); @endphp
        <article class="ch-tile {{ $cl ? 'h-amber' : 'h-' . \App\Support\Platform\Modules\Face::HUES[crc32((string) $ch->id) % 8] }} {{ $u ? 'new' : '' }}">
            <a href="{{ route('conversations.show', $ch->id) }}"><i aria-hidden="true">#</i><b>{{ $ch->title ?: 'قناةٌ بلا اسم' }}</b>
                <span>{{ $cl ? '👥 يبلغها العميل' : '🔒 داخليّة' }}</span></a>
            @if ($u > 0)<em title="رسائلُ غير مقروءة">{{ $u > 99 ? '99+' : $u }}</em>@endif
            <form method="POST" action="{{ route('conversations.favorite', $ch->id) }}" class="inline">
                @csrf<button class="cv-star" type="submit" aria-pressed="{{ $fav ? 'true' : 'false' }}" title="{{ $fav ? 'إزالةٌ من المفضّلة' : 'إضافةٌ للمفضّلة' }}">{{ $fav ? '⭐' : '☆' }}</button>
            </form>
        </article>
    @empty
        <p class="tk-hint">لا قنواتٍ بعد — أنشئ قناةً أو تصفّح الدليل.</p>
    @endforelse
</div>

@if (! empty($archived) && count($archived))
    <details class="ch-old">
        <summary>🗄️ الأرشيف <span class="bdg">{{ count($archived) }}</span></summary>
        <div>
        @foreach ($archived as $ch)
            <span class="ch-arch"><b># {{ $ch->title ?: 'قناةٌ بلا اسم' }}</b>
                @if (($myRoles[$ch->id] ?? null) === 'owner')
                    <form method="POST" action="{{ route('conversations.archive', $ch->id) }}" class="inline">
                        @csrf<button class="btn xs" type="submit">↩ إعادة</button>
                    </form>
                @else
                    <small>مؤرشفة</small>
                @endif
            </span>
        @endforeach
        </div>
    </details>
@endif

{{-- الإنشاءُ جملةٌ تُكمَل: اسمٌ، ثم من يقرأ، ثم من يجدها --}}
<form method="POST" action="{{ route('conversations.store') }}" class="tk-make" id="new-ch">
    @csrf
    <h3>قناةٌ جديدة</h3>
    <div class="fld"><label for="ch-t">اسمُ القناة</label>
        <input class="inp" id="ch-t" name="title" required maxlength="200" placeholder="مثال: هندسة المنصّة">
        @error('title')<div class="err">{{ $message }}</div>@enderror</div>
    <div class="fld"><label for="ch-a">الجمهور</label>
        <select class="inp" id="ch-a" name="audience">
            <option value="internal">🔒 داخليّة (الفريق فقط)</option>
            <option value="client">👥 يبلغها العميل</option>
        </select></div>
    <div class="fld"><label for="ch-v">مدى الظهور</label>
        <select class="inp" id="ch-v" name="visibility">
            <option value="private">🔒 مغلقة (بالدعوة فقط)</option>
            <option value="company">🏢 الشركة (تظهر في الدليل لأهل الشركة)</option>
            <option value="public">🌐 عامّة (تظهر في الدليل للجميع)</option>
        </select></div>
    <button class="btn p" type="submit">إنشاء</button>
</form>

@endsection
