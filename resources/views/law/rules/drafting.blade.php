@extends('layouts.app')
@section('title', 'مساعدة الصياغة')
@section('content')
@php $post = route('law.rules.draft'); $v = fn (string $f) => old($f, $typed[$f] ?? ''); @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">✍️</span><div><h2>مساعدة الصياغة</h2><p>مسوداتٌ يكتبها الذكاءُ ويراجعها إنسان. لا توقّع قاعدةً ولا تعتمدها.</p></div><div class="spacer"></div><a class="btn ghost" href="{{ $source ? route('law.rules.pack', $source->pack_id) : route('law.rules.packs') }}">{{ $source ? 'قواعد ' . \App\Support\Law\Countries::name($source->pack->country) : 'كلُّ الدول' }}</a></div>

@if ($said)<section class="sl-src lw-c"><h3>ما تغيّر في «{{ $source->title }}»</h3><p class="wq-say wn">{{ $said['message'] }}</p>
    @if ($said['points'])<ul class="lw-l">@foreach ($said['points'] as $p)<li class="lw-f"><div><b>{{ $p['says'] }}</b><small>{{ $p['side'] }} في النصّ: «{{ $p['quote'] }}»</small></div></li>@endforeach</ul>@endif
    <a class="btn sm" href="{{ route('law.rules.pack', $source->pack_id) }}#c-{{ $change->id }}">اقرأ الأسطرَ نفسَها</a></section>
@elseif ($source)<section class="sl-src lw-c"><h3>مسوداتُ قواعدَ من «{{ $source->title }}»</h3>
    @if ($text['why'])<p class="wq-nil">{{ $text['why'] }}</p>
    @else<p class="wq-nil">تُكتب خمسُ مسوداتٍ على الأكثر، كلُّ واحدةٍ بمقطعها من الصفحة. ويبقى عليك متى تنطبق وأمثلتُها ويومُ سريانها إن لم يُكتب في المقطع.</p>
    <form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="rules"><input type="hidden" name="source" value="{{ $source->id }}">
        <label class="wide">الموضوع<input class="inp" name="about" maxlength="120" value="{{ $v('about') }}" placeholder="مثل: مواعيد الإقرار" required></label>
        @if (count($text['parts']) > 1)<label>أيُّ جزءٍ من النصّ<select class="inp" name="part">@foreach ($text['parts'] as $i => $t)<option value="{{ $i }}" @selected((string) $i === $v('part'))>{{ $i + 1 }} من {{ count($text['parts']) }}: {{ Str::limit($t, 50) }}</option>@endforeach</select></label>@endif
        <button class="btn p">اقترح المسودات</button></form>
    @error('about')<p class="wq-say wn">{{ $message }}</p>@enderror @endif</section>@endif

<section class="sl-src lw-c" id="clause"><h3>بندُ عقد</h3>
    @if ($clause)<p class="wq-say {{ $clause['ok'] ? '' : 'wn' }}">{{ $clause['message'] }}</p>@if ($clause['text'])<p dir="auto" style="white-space:pre-line">{{ $clause['text'] }}</p>@endif @endif
    <p class="wq-nil">لا تكتب أسماءً ولا مبالغ: يترك لها النصُّ أماكنَ بين أقواس.</p>
    <form method="POST" action="{{ $post }}#clause" class="wq-invite">@csrf<input type="hidden" name="do" value="clause">
        <label>نوعُ العقد<input class="inp" name="contract" maxlength="80" value="{{ $v('contract') }}" required></label>
        <label>عنوانُ البند<input class="inp" name="heading" maxlength="120" value="{{ $v('heading') }}" required></label>
        <label class="wide">ما الذي يقوله<textarea class="inp" name="says" rows="3" minlength="10" maxlength="1000" required>{{ $v('says') }}</textarea></label>
        <button class="btn">اكتب البند</button></form></section>
@endsection
