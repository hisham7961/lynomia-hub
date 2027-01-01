@extends('layouts.app')
@section('title', $e['name'])
@section('content')
@php $post = route('law.advisers.act', $e['id']); $was = fn (string $do, string $k) => old('do') === $do ? old($k) : ''; $there = array_values(array_filter($shares, fn ($s) => $s['state'] === 'standing')); $asked = array_values(array_filter($shares, fn ($s) => $s['state'] === 'asked')); $gone = array_values(array_filter($shares, fn ($s) => in_array($s['state'], ['taken', 'refused'], true))); @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🏛️</span><div><h2><bdi>{{ $e['name'] }}</bdi></h2><p>{{ $e['discipline'] }}، {{ $e['company'] }}. {{ $e['state'] }}</p></div><div class="spacer"></div>@if ($subject)<a class="btn ghost" href="{{ $subject['url'] }}">{{ $e['kind'] }}</a>@endif<a class="btn ghost" href="{{ route('law.advisers.index') }}">كلُّ المستشارين</a></div>
@if ($errors->any())<p class="sl-note bad" role="alert">{{ $errors->first() }}</p>@endif
<section class="sl-src"><dl class="lw-d">
    <div><dt>العنوانُ الذي يراه</dt><dd>{{ $e['title'] }}</dd></div><div><dt>الغرض</dt><dd>{{ $e['purpose'] }}</dd></div><div><dt>البريد</dt><dd><bdi dir="ltr">{{ $e['email'] }}</bdi></dd></div>
    <div><dt>المدّة</dt><dd>من <bdi>{{ $e['from'] }}</bdi> إلى <bdi>{{ $e['until'] }}</bdi></dd></div><div><dt>طلبه</dt><dd>{{ $e['asked_by'] ?? 'غيرُ معروف' }}</dd></div>@if ($e['decided_by'])<div><dt>اعتمده</dt><dd>{{ $e['decided_by'] }}</dd></div>@endif
    @if ($e['ended_reason'])<div><dt>أنهاه</dt><dd>{{ $e['ended_by'] ?? 'غيرُ معروف' }}: {{ $e['ended_reason'] }}</dd></div>@endif</dl>
    @if ($mail)<form method="POST" action="{{ $post }}" class="wq-do">@csrf<span class="sub">لم يدخل حسابَه بعد.</span><button class="btn" name="do" value="resend">أرسل الرابطَ ثانيةً</button></form>@endif</section>

@if ($waits)<section class="sl-next"><h3>ينتظر الاعتماد</h3>
    @if ($asked)<ul class="lw-l">@foreach ($asked as $s)@include('law.advisers._paper')@endforeach</ul>@else<p>بلا أوراقٍ يراها حسابُك.</p>@endif
    @if ($why)<p class="sl-note">{{ $why }}</p>@endif
    <div class="wq-do">@if (! $why)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="seal" value="{{ $seal }}"><button class="btn p" name="do" value="approve">اعتمد وسلّمها إليه</button></form>@endif
        <details class="wq-more" @if (old('do') === 'refuse') open @endif><summary>رُدّه</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<label>لماذا؟<input class="inp" name="reason" maxlength="300" value="{{ $was('refuse', 'reason') }}" required></label><button class="btn" name="do" value="refuse">رُدّ الطلب</button></form></details></div></section>@endif

<section class="sl-src"><h3>{{ $over ? 'كانت عنده' : 'عنده الآن' }}</h3>
    @if ($there)<ul class="lw-l">@foreach ($there as $s)@include('law.advisers._paper')@endforeach</ul>@else<p class="wq-nil">لا ورقة.</p>@endif
    @unless ($over)<details class="wq-more" @if (old('do') === 'add') open @endif><summary>سلّمه أوراقاً أخرى</summary><form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="add">@include('law.advisers._pick')@if ($papers)<p class="wq-do"><button class="btn p">اطلب الاعتماد</button></p>@endif</form></details>@endunless</section>

@if ($questions || $open)<section class="sl-src"><h3>أسئلتُكم له</h3>
    @if ($questions)<ul class="lw-l">@foreach ($questions as $q)<li class="lw-f"><div><b>{{ $q['body'] }}</b><small>{{ $q['by'] ?? 'غيرُ معروف' }}</small></div><small>@if ($q['at'])<span class="av-t">{{ $q['answer'] }}</span><bdi>{{ $q['at'] }}</bdi>@else لم يجب بعد.<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="on" value="{{ $q['id'] }}"><button class="btn ghost sm" name="do" value="unask">اسحب السؤال</button></form>@endif</small></li>@endforeach</ul>@endif
    @if ($open)<form method="POST" action="{{ $post }}" class="wq-invite">@csrf<label class="wide">سؤالٌ جديد<textarea class="inp" name="question" rows="3" maxlength="4000" required>{{ $was('ask', 'question') }}</textarea></label><button class="btn" name="do" value="ask">أرسله</button></form>@endif</section>@endif
@if ($opinions)<section class="sl-src"><h3>آراؤه</h3><ul class="lw-l">@foreach ($opinions as $o)<li class="lw-f"><div>@if ($o['url'])<a href="{{ $o['url'] }}">الملف</a>@else<b>{{ $o['gone'] ? 'حُذف الملف' : 'لا تفتحه بحسابك' }}</b>@endif<small><bdi>{{ $o['at'] }}</bdi></small></div><small>{{ $o['note'] }}</small></li>@endforeach</ul></section>@endif

<section class="sl-src"><h3>ما فتحه</h3>@if ($opened)<ul class="lw-l">@foreach ($opened as $o)<li class="lw-f"><div><b>{{ $o['label'] }}</b></div><small>{{ $o['how'] }} <bdi>{{ $o['at'] }}</bdi>@if ($o['ip'])، من <bdi dir="ltr">{{ $o['ip'] }}</bdi>@endif</small></li>@endforeach</ul>@else<p class="wq-nil">لم يفتح شيئاً.</p>@endif</section>
@if ($gone)<section class="sl-src"><h3>سُحبت أو رُدّت</h3><ul class="lw-l">@foreach ($gone as $s)@include('law.advisers._paper')@endforeach</ul></section>@endif
@if ($standing)<section class="sl-src"><h3>إنهاءُ الارتباط</h3><p class="wq-nil">لا يفتح بعده شيئاً، ولا يعود إلا بطلبٍ جديد.</p>
    <form method="POST" action="{{ $post }}" class="wq-invite">@csrf<label>لماذا؟<input class="inp" name="reason" maxlength="300" value="{{ $was('end', 'reason') }}" required></label><button class="btn dn" name="do" value="end">أنهِ ارتباطَه</button></form></section>@endif
@endsection
