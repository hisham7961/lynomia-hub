@extends('layouts.portal')
@section('title', 'محادثة')
@section('content')

<div class="po-hi"><div><h2>{{ $conv->title ?: 'محادثة' }}</h2><p>{{ $conv->kind === 'dm' ? 'رسالة مباشرة' : 'قناة' }}</p></div>
    <a class="btn ghost sm" href="{{ route('portal.conversations') }}">→ كل المحادثات</a></div>

<ol class="po-msgs">
    @forelse ($messages as $m)
        <li id="c-{{ $m->id }}" class="{{ (string) $m->user_id === (string) auth()->id() ? 'me' : '' }}"><small><b>{{ $m->user?->name ?? 'مستخدم' }}</b> {{ $m->created_at ? \Illuminate\Support\Str::of((string) $m->created_at)->substr(0, 16) : '' }}</small><p>{{ $m->body }}</p></li>
    @empty
        <li class="wait"><p>لا رسائلَ بعد.</p></li>
    @endforelse
</ol>

{{-- (الجولة 1 · F24) حقلُ الإرسال — كانت الغرفةُ قراءةً صمّاء: عضوُ الغرفةِ العميلُ
     يقرأ ولا يجد أين يكتب. الكتابةُ لغرفته (channel) عبر مسار البوّابة المخصَّص،
     والخادمُ يحرسها بعضويّته وجمهورِ الغرفة ودورِه (الضيفُ يقرأ فقط). --}}
@if ($canPost ?? false)
    <form method="POST" action="{{ route('portal.conversation.send', $conv->id) }}" class="po-say">
        @csrf
        <label class="vh" for="po-body">رسالتك</label>
        <textarea class="inp @error('body') err @enderror" id="po-body" name="body" rows="2" required maxlength="4000"
            placeholder="اكتب رسالتك للفريق…">{{ old('body') }}</textarea>
        <button class="btn p" type="submit">إرسال</button>
        @error('body')<span class="ferr">{{ $message }}</span>@enderror
    </form>
@endif

@endsection
