@extends('layouts.app')
@section('title', 'المجموعات')
@section('content')

<div class="tk-top"><h2>مجموعاتُ الرسائل</h2><p>خاصّةٌ بأهلها، ولا تظهر في دليل القنوات</p></div>

@if (session('ok'))<div class="note ok">{{ session('ok') }}</div>@endif
@if ($errors->any())<div class="note wn">{{ $errors->first() }}</div>@endif

<div class="gr-page">
    <div class="gr-tables">
        @forelse ($groups as $g)
            @php
                $u = ($unread ?? [])[$g->id] ?? 0;
                $names = collect($memberNames[$g->id] ?? [])->values();
                $label = $g->title ?: ($names->count() ? $names->take(4)->implode('، ') : 'مجموعة');
            @endphp
            {{-- مائدةٌ مستديرة: من فيها حولها، والاسمُ في وسطها --}}
            <a href="{{ route('conversations.show', $g->id) }}" class="gr-round">
                <span class="gr-ring" aria-hidden="true">@foreach ($names->take(8) as $i => $nm)<i class="{{ 'h-' . \App\Support\Platform\Modules\Face::HUES[crc32((string) $nm) % 8] }}" style="--a:{{ round($i / max(1, min(8, $names->count())) * 360) }}deg"><s>{{ mb_substr($nm, 0, 1) }}</s></i>@endforeach<u>{{ $g->members_count }}</u></span>
                <b>{{ $label }}</b><small>{{ $g->members_count }} أعضاء</small>
                @if ($u > 0)<em title="رسائلُ غير مقروءة">{{ $u > 99 ? '99+' : $u }}</em>@endif
            </a>
        @empty
            @include('partials.empty', ['icon' => '👥', 'text' => 'لا مجموعات بعد — أنشئ مجموعةً من الجانب.'])
        @endforelse
    </div>

    <form method="POST" action="{{ route('groups.store') }}" class="tk-make tall">
        @csrf
        <h3>مجموعةٌ جديدة</h3>
        {{-- منتقي المشاركين — الجميعُ غيرُ محدَّدٍ ابتداءً، اختيارٌ صريحٌ بالبحث والمربّعات (DEFECT B) --}}
        @include('partials.participant_picker', [
            'candidates' => $candidates,
            'pickerId'   => 'grp-new',
            'label'      => 'المشاركون — اختر زملاءك',
            'emptyHint'  => 'لا زملاءَ داخليّين متاحين للإضافة ضمن نطاقك.',
        ])
        <p class="tk-hint">زملاءُ الفريق الداخليُّون فقط، ومن لا تختاره يبقى خارجَ المجموعة.</p>
        <div class="fld"><label for="gr-t">اسمٌ (اختياريّ)</label>
            <input class="inp" id="gr-t" name="title" maxlength="200" placeholder="مثال: تنسيق الإطلاق"></div>
        <div class="fld"><label for="gr-b">رسالةُ افتتاحٍ (اختياريّة)</label>
            <textarea class="inp" id="gr-b" name="body" rows="2" maxlength="4000" placeholder="ابدأ الحديث…"></textarea></div>
        <button class="btn p" type="submit">إنشاءُ المجموعة</button>
    </form>
</div>

@endsection
