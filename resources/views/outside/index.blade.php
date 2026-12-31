@extends('layouts.app')
@section('title', 'القراءة من الإنترنت')
@section('content')
<div class="lx-head" style="--mh:var(--petrol)">
    <span class="lx-ico" aria-hidden="true">🌐</span><div><h2>القراءة من الإنترنت</h2><p>ما يقرؤه Hub من مواقع الناس: إيقافه كله، وما يُمنع، وكم يُقرأ في اليوم</p></div>
</div>
@foreach (['why', 'host', 'standing', 'gap', 'a_day'] as $k)@error($k)<p class="sl-note bad" role="alert">{{ $message }}</p>@enderror @endforeach
@if ($off)<p class="sl-note">الاتصال بالخارج مطفأ في إعداد هذا الخادم نفسه، فلا يُقرأ شيء مهما كُتب هنا.</p>@endif

<section class="sl-next" aria-labelledby="or-stop"><h3 id="or-stop">{{ $stop ? 'القراءة متوقفة' : 'القراءة تعمل' }}</h3>
@if ($stop)
    <p>أوقفها {{ $by ?? 'حساب لم يعد موجوداً' }} في <bdi dir="ltr">{{ \Illuminate\Support\Str::substr((string) $stop->placed_at, 0, 16) }}</bdi>. السبب: {{ $stop->why }}</p>
    <form method="POST" action="{{ route('outside.go') }}" class="rv-do">@csrf<button class="btn p" data-confirm="تعود قراءة كل المواقع بحدودها. أتعيدها؟">أعد القراءة</button></form>
@else
    <p>الإيقاف يسري فوراً على كل صفحة وموقع، حتى ما بدأت قراءته. ولا يوقف مراقبة خوادمنا ولا أودو ولا الموصلات.</p>
    <form method="POST" action="{{ route('outside.stop') }}" class="rv-do">@csrf
        <label>سبب الإيقاف <input class="inp" name="why" maxlength="300" value="{{ old('standing') ? '' : old('why') }}" required></label><button class="btn">أوقف القراءة كلها</button></form>
@endif
</section>

<section class="sl-change" aria-labelledby="or-day"><h3 id="or-day">ما قُرئ اليوم</h3>
    <p class="sub">بين طلبين إلى الموقع الواحد <bdi>{{ $gap }}</bdi> ثوانٍ على الأقل، ولا يُطلب منه في اليوم أكثر من <bdi>{{ $of }}</bdi>. تُغيَّر من الإعدادات.</p>
    <dl class="sl-counts"><div><dt>كل الشركات</dt><dd><bdi>{{ $all[0] }}</bdi> من <bdi>{{ $all[1] }}</bdi></dd></div>
        @foreach ($companies as $c)<div><dt>{{ $c['name'] }}@if ($c['own'] !== null)<small>حد خاص بها</small>@endif</dt><dd><bdi>{{ $c['used'] }}</bdi> من <bdi>{{ $c['most'] }}</bdi></dd></div>@endforeach</dl>
    @if ($held)<ul class="sl-notes">@foreach ($held as $why => $n)<li>{{ $ours[$why] }}: {{ \App\Support\Platform\Counted::of((int) $n, 'time') }} اليوم</li>@endforeach</ul>@endif
    @if ($companies)
    <form method="POST" action="{{ route('outside.limit') }}" class="rv-do" aria-label="حد شركة">@csrf
        <label>الشركة <select class="inp" name="company">@foreach ($companies as $c)<option value="{{ $c['id'] }}" @selected($c['id'] === old('company'))>{{ $c['name'] }}</option>@endforeach</select></label>
        <label>حدها في اليوم، أو فارغاً للعام ({{ $usual }}) <input class="inp" type="number" name="a_day" min="0" max="100000" inputmode="numeric" value="{{ old('a_day') }}"></label><button class="btn">احفظ الحد</button></form>
    @endif
</section>

<section class="sl-change" aria-labelledby="or-sites"><h3 id="or-sites">المواقع</h3>
    <p class="sub">منع موقع يمنع كل ما تحته: منع example.com يمنع shop.example.com. والمأذون به بالاسم تحتاجه الإحصاءات الرسمية وحدها.</p>
    <form method="POST" action="{{ route('outside.site') }}" class="rv-do" aria-label="الحكم في موقع">@csrf
        <label>الموقع <input class="inp" name="host" dir="ltr" maxlength="300" placeholder="example.com" value="{{ old('host') }}" required></label>
        <label>الحكم <select class="inp" name="standing">@foreach ($standings as $k => $n)<option value="{{ $k }}" @selected($k === old('standing', 'closed'))>{{ $n }}</option>@endforeach</select></label>
        <label>ثوانٍ بين طلبين، أو فارغاً <input class="inp" type="number" name="gap" min="1" max="3600" inputmode="numeric" value="{{ old('gap') }}"></label>
        <label>السبب <input class="inp" name="why" maxlength="300" value="{{ old('standing') ? old('why') : '' }}" required></label><button class="btn p">احفظ الحكم</button></form>
    @forelse ($sites as $x)
    @if ($loop->first)<ul class="sl-notes">@endif
        <li><b><bdi dir="ltr">{{ $x['s']->host }}</bdi></b> {{ $standings[$x['s']->standing] ?? $x['s']->standing }}@if ($x['s']->why): {{ $x['s']->why }}@endif
            <br><small>@if ($x['used'])قُرئ منه اليوم {{ \App\Support\Platform\Counted::of($x['used'], 'time') }}. @endif @if ($x['rests'])تعثّر مراراً، ونعود إليه بعد <bdi dir="ltr">{{ \Illuminate\Support\Str::substr((string) $x['s']->rests_until, 0, 16) }}</bdi>. @endif @if ($x['s']->read_at)آخر قراءة <bdi dir="ltr">{{ \Illuminate\Support\Str::substr((string) $x['s']->read_at, 0, 16) }}</bdi>@else لم يُقرأ بعد@endif @if (max((int) $x['s']->gap_seconds, (int) $x['s']->robots_seconds) > $gap) · بين طلبين {{ \App\Support\Platform\Counted::of(max((int) $x['s']->gap_seconds, (int) $x['s']->robots_seconds), 'second') }}{{ (int) $x['s']->robots_seconds >= (int) $x['s']->gap_seconds ? ' كما طلب الموقع' : '' }}@endif</small></li>
    @if ($loop->last)</ul>@endif
    @empty<p class="wq-nil">لم يُقرأ موقع بعد، ولم يُحكم في موقع.</p>@endforelse
</section>
@endsection
