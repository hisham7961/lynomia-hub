{{--
    تذكرةُ العميل (الجولة 2 · G7/G5) — **الميلُ الأخير**: كانت التذكرةُ تُحلّ باعتذارٍ
    موجَّهٍ للعميلِ بالاسم وهو لا يرى حرفاً. هنا يرى حالتَها، وملخّصَ حلّها من
    **الردود العامّة وحدَها** (علمُ `internal` على التعليق محترَمٌ في القارئ نفسِه —
    فالملاحظةُ بين موظّفَين لا تصل هذه الشاشة أصلاً، لا تُخفى بـCSS).
--}}
@extends('layouts.portal')
@section('title', 'تذكرة')
@section('content')
@php $none = \App\Support\Collaboration\ClientPortalData::none(...); @endphp

<div class="po-hi"><div><h2>{{ $ticket->subject }}</h2>
        <p>فُتحت {{ $ticket->created_at ? \Illuminate\Support\Str::of((string) $ticket->created_at)->substr(0, 16) : '' }}@if ($projectName)، {{ $projectName }}@endif</p></div>
    <a class="btn ghost sm" href="{{ route('portal.tickets') }}">→ تذاكري</a></div>

<div class="po-room">
<div>
    @if ($done)
        <div class="tk-note"><b>✅ أُغلقت تذكرتُك بحالة «{{ $ticket->status }}».</b> إن بقي سؤالٌ فاكتبه أدناه على التذكرة نفسِها.</div>
    @endif
    <h3 class="vh">{{ $done ? 'ملخّصُ الحلّ والمحادثة' : 'المحادثة مع الفريق' }}</h3>
    <ol class="po-msgs">
        @if ($ticket->body)<li class="me"><small><b>بلاغُك</b> {{ $ticket->created_at ? \Illuminate\Support\Str::of((string) $ticket->created_at)->substr(0, 16) : '' }}</small><p>{{ $ticket->body }}</p></li>@endif
    @forelse ($replies as $c)
        @php $mine = (string) $c->user_id === (string) auth()->id(); @endphp
        <li id="c-{{ $c->id }}" class="{{ $mine ? 'me' : '' }}"><small><b>{{ $mine ? 'أنت' : ($c->user?->name ?? 'فريق الدعم') }}</b> {{ $c->created_at ? \Illuminate\Support\Str::of((string) $c->created_at)->substr(0, 16) : '' }}</small><p>{{ $c->body }}</p></li>
    @empty
        <li class="wait"><p>لا ردودَ بعد — بلاغُك وصل الفريقَ وسيصلك التحديثُ هنا.</p></li>
    @endforelse
    </ol>
    {{-- (الجولة 3 · V3) **بابُ الردّ** — كانت هذه الشاشةُ قراءةً صمّاء منذ v2.497.0:
         أربعةُ مساراتٍ للتذاكر بلا خامسٍ يردّ. فمن طال صمتُ تذكرتِه لم يبقَ بيده إلّا
         إعادةُ البلاغ، فتوالت التذاكرُ المتطابقة. الكتابةُ هنا على محرّكِ التعليقاتِ
         القائم، والخادمُ يحرسها بعملائه هو ويختم `internal` عامّاً دائماً. --}}
    <form method="POST" action="{{ route('portal.ticket.reply', $ticket->id) }}" class="po-say">
        @csrf
        <label class="vh" for="t-reply">أضِف ردّاً</label>
        <textarea class="inp @error('body') err @enderror" id="t-reply" name="body" rows="2" required maxlength="4000"
            placeholder="اكتب تحديثاً أو سؤالاً للفريق…">{{ old('body') }}</textarea>
        <button class="btn p" type="submit">إرسال الرد</button>
        @error('body')<span class="ferr">{{ $message }}</span>@enderror
    </form>
</div>
<dl class="po-facts">
    <div><dt>الحالة</dt><dd><span class="bdg {{ hub_tone((string) $ticket->status) }}">{{ $ticket->status ?: $none('tickets', 'status') }}</span></dd></div>
    <div><dt>الأولوية</dt><dd>{{ $ticket->priority ?: $none('tickets', 'priority') }}</dd></div>
    <div><dt>المشروع</dt><dd>{{ $projectName ?: $none('tickets', 'project_id') }}</dd></div>
    <div><dt>آخر تحديث</dt><dd>{{ $ticket->updated_at ? \Illuminate\Support\Str::of((string) $ticket->updated_at)->substr(0, 16) : '' }}</dd></div>
</dl>
</div>

@endsection
