@extends('layouts.portal')
@section('title', $e->title)
@section('content')
<div class="hero"><div><h2>{{ $e->title }}</h2><div class="sub">{{ $company }}. مفتوحٌ لك إلى <bdi>{{ $e->ends_on->toDateString() }}</bdi></div></div></div>
@if ($errors->any())<p class="sl-note bad" role="alert">{{ $errors->first() }}</p>@endif
<section class="sl-src"><h3>الأوراق</h3>
    @if ($papers)<ul class="tr-l">@foreach ($papers as $p)<li><span><bdi>{{ $p['label'] }}</bdi></span><div class="wq-do av-b">@if ($p['may_read'])<a class="btn sm" href="{{ route('adviser.paper', [$e->id, $p['id']]) }}" target="_blank" rel="noopener">اقرأها</a>@endif @if ($p['may_download'])<a class="btn ghost sm" href="{{ route('adviser.download', [$e->id, $p['id']]) }}">نزّلها</a>@endif</div></li>@endforeach</ul>
        <p class="wq-nil">يُسجَّل كلُّ فتحٍ وتنزيل، وعلى ما تقرؤه بريدُك.</p>
    @else<p class="wq-nil">لا ورقةَ مفتوحةٌ لك الآن.</p>@endif</section>
@if ($questions->isNotEmpty())<section class="sl-src"><h3>أسئلةٌ لك</h3><ul class="lw-l">@foreach ($questions as $q)<li class="av-q"><b class="av-t">{{ $q->body }}</b>
    @if ($q->answered_at)<p class="av-t">{{ $q->answer }}</p><small><bdi>{{ $q->answered_at->format('Y-m-d H:i') }}</bdi></small>
    @else<form method="POST" action="{{ route('adviser.answer', [$e->id, $q->id]) }}" class="wq-invite">@csrf<input type="hidden" name="q" value="{{ $q->id }}"><label class="wide">جوابُك. لا يُعدَّل بعد إرساله<textarea class="inp" name="answer" rows="4" maxlength="8000" required>{{ old('q') === $q->id ? old('answer') : '' }}</textarea></label><button class="btn p">أرسل الجواب</button></form>@endif</li>@endforeach</ul></section>@endif
<section class="sl-src"><h3>رأيُك مكتوباً</h3>
    @if ($opinions->isNotEmpty())<ul class="lw-l">@foreach ($opinions as $o)<li class="lw-f"><div><b>رفعتَه <bdi>{{ $o->created_at->format('Y-m-d H:i') }}</bdi></b></div><small class="av-t">{{ $o->body }}</small></li>@endforeach</ul>@endif
    <form method="POST" action="{{ route('adviser.opinion', $e->id) }}" enctype="multipart/form-data" class="wq-invite">@csrf<label>الملف<input class="inp" type="file" name="file" required></label><label class="wide">ملاحظةٌ معه<textarea class="inp" name="note" rows="2" maxlength="4000">{{ old('note') }}</textarea></label><button class="btn p">ارفعه</button></form></section>
@endsection
