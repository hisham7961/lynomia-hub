@extends('layouts.app')
@section('title', 'تحرير العقد')
@section('content')
<div class="modhero" style="--mh:{{ hub_mod_look('contracts')['color'] }}">
    <span class="mhico" aria-hidden="true">📝</span>
    <div><h2>{{ $req->title }}</h2>
        <div class="sub">تحرير النص، رمز التحقق <b class="mono ltr">{{ $req->verify_code }}</b></div></div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('esign.index') }}">→ المركز</a>
</div>

<div class="wq-write">
@if ($req->status === 'وُقّع')
    <article class="wq-sheet"><header><b>{{ $req->title }}</b></header><p>هذه الوثيقة موقعة — لا تُحرَّر. <a href="{{ route('esign.doc', $req->id) }}">افتح الوثيقة النهائية</a></p><span class="apstamp ok">موقّع</span></article>
@else
    <form method="POST" action="{{ route('esign.update', $req->id) }}" class="wq-sheet edit">
        @csrf @method('PUT')
        <label class="vh" for="wt">العنوان</label>
        <input class="wq-ttl" id="wt" name="title" required maxlength="200" value="{{ $req->title }}">
        <label class="vh" for="wb">نص العقد الكامل</label>
        <textarea class="wq-txt" id="wb" name="body" rows="24" required>{{ $req->body }}</textarea>
        <footer>
            <button class="btn p">حفظ النص</button>
            <a class="btn ghost" href="{{ route('esign.doc', $req->id) }}">معاينة A4</a>
            <button class="btn ghost" type="button" data-copy="{{ route('sign.show', $req->token) }}" data-copied="✓ نُسخ الرابط">نسخ رابط العميل</button>
            <small>كل حفظٍ يجدّد بصمة الوثيقة.</small>
        </footer>
    </form>
@endif
<aside>
    @if (session('sign_link') && $signers->isEmpty())
        {{-- المسار اليدويّ (موقّعٌ واحد بكلمة سر): رابطٌ واحد يُنقَل يدويّاً --}}
        <div class="wq-link"><b>الرابط الخاص</b><code class="mono ltr">{{ session('sign_link') }}</code><p>أرسله بعد اكتمال التحرير — وكلمة السر بقناة أخرى.</p></div>
    @endif
    {{-- الموقّعون المتعددون (م4): كلٌّ باسمه وحالته ورابطه الخاصّ --}}
    @if ($signers->isNotEmpty())
        <h3>الموقّعون <small>{{ $signers->count() }}، {{ $req->mode }}</small></h3>
        <ol class="wq-way">
            @foreach ($signers as $s)
                <li class="{{ $s->status === 'وُقّع' ? 'done' : ($s->status === 'رُفض' ? 'bad' : '') }}"><b>{{ $s->order }}. {{ $s->name }}</b>
                    <small>{{ $s->role }}، {{ $s->status }}</small><small>@if ($s->email)<bdi class="mono">{{ $s->email }}</bdi>@else يدوي@endif</small>
                    <code class="mono ltr">{{ route('sign.show', $s->token) }}</code>
                    <button class="btn ghost xs" type="button" data-copy="{{ route('sign.show', $s->token) }}" data-copied="✓ نُسخ">نسخ رابطه</button></li>
            @endforeach
        </ol>
        <p class="wq-nil">@if ($req->mode === 'متسلسل')متسلسل — يُرسَل الرابطُ لكلٍّ عند دوره.@else متوازٍ — الكلُّ يوقّع معاً.@endif البريديّون تسلّموا روابطهم آلياً؛ واليدويّون انسخ رابط كلٍّ وأرسله بقناتك.</p>
    @endif
</aside>
</div>
@endsection
