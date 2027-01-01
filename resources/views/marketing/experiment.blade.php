@extends('layouts.app')
@section('title', $e['title'])
@section('content')
@php $x = $e['reading']; $n = $e['counts']; $act = route('marketing.act'); $company = $e['company']; @endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('posts')['color'] }}"><span class="lx-ico">🧪</span><div><h2>{{ $e['title'] }}</h2><p class="sub">{{ $e['state_label'] }}، من <bdi dir="ltr">{{ $e['starts_on'] }}</bdi> إلى <bdi dir="ltr">{{ $e['ends_on'] }}</bdi></p></div><div class="spacer"></div>@if ($e['campaign'])<a class="btn ghost sm" href="{{ route('marketing.campaign', $e['campaign']['id']) }}">الحملة</a>@endif<a class="btn ghost sm" href="{{ route('marketing.index', ['company' => $company]) }}">كلُّ التجارب</a></div>
@if ($errors->any())<p class="sl-note bad" role="alert">{{ $errors->first() }}</p>@endif
<section class="sl-next" aria-labelledby="mk-v"><h3 id="mk-v">{{ $x['label'] }}@if (in_array($x['verdict'], ['more', 'less'], true)) من {{ $e['measure_label'] }}@endif</h3>
    @if ($x['why'])<p>{{ $x['why'] }}.</p>@endif
    @if ($x['rates'])
    <ul class="tr-l"><li><span>وصلتهم</span><b>{{ $x['rates']['shown'] }} من كلِّ مئة</b></li><li><span>تُركوا</span><b>{{ $x['rates']['out'] }} من كلِّ مئة</b></li>
        <li><span>الفرق<small>الأرجحُ بين <bdi dir="ltr">{{ $x['rates']['from'] }}</bdi> و<bdi dir="ltr">{{ $x['rates']['to'] }}</bdi></small></span><b><bdi dir="ltr">{{ $x['rates']['difference'] }}</bdi></b></li></ul>
    @if (! $x['by_chance'])<p class="sl-note">هذا ما لوحظ، ولا يثبت أنّ ما تغيّر هو السبب: {{ $x['why_not_chance'] }}.</p>@endif
    @endif
    @if ($e['ended_early'] || $e['ended_late'])<p class="sl-note">انتهت {{ $e['ended_early'] ? 'قبل' : 'بعد' }} موعدها المكتوب في <bdi dir="ltr">{{ $e['planned_until'] }}</bdi>.</p>@endif
    @if ($e['conclusion'])<p>{{ $e['conclusion'] }}<br><small class="sub">استنتجه {{ $e['read_by'] ?? 'غيرُ معروف' }}.</small></p>@endif
    @if ($e['may'] && $e['state'] === 'draft')<div class="wq-do"><form method="POST" action="{{ $act }}">@csrf<input type="hidden" name="id" value="{{ $e['id'] }}"><input type="hidden" name="seen" value="{{ $e['seen'] }}"><button class="btn p" name="do" value="begin">ابدأ التجربة</button></form></div><p class="sl-note">بعد البدء لا تتغيّر خطّتُها.</p>@endif
</section>
<section class="wq-box" aria-labelledby="mk-q"><h4 id="mk-q">خطّتُها</h4>
<ul class="tr-l"><li><span>ما نريد أن نعرفه<small>{{ $e['question'] }}</small></span></li><li><span>ما يتغيّر<small>{{ $e['changed'] }}</small></span></li><li><span>ما يُعدّ</span><b>{{ $e['measure_label'] }}</b></li><li><span>أقلُّ عددٍ في كلِّ مجموعة</span><b>{{ $e['least_people'] }}</b></li>
    <li><span>من يُترك<small>{{ $e['control_how'] }}</small></span><b>{{ $e['control_label'] }}@if ($e['left_out_percent']) {{ $e['left_out_percent'] }}٪@endif</b></li></ul></section>
@if (in_array($e['state'], ['running', 'ended'], true) || $n['shown_people'] !== null)
<section class="wq-box" aria-labelledby="mk-n"><h4 id="mk-n">ما عُدّ</h4>
@if ($e['may'] && $e['state'] !== 'read')
<form method="POST" action="{{ $act }}" class="wq-invite">@csrf<input type="hidden" name="id" value="{{ $e['id'] }}"><input type="hidden" name="seen" value="{{ $e['seen'] }}">
    @foreach (['shown_people' => 'من وصلتهم', 'shown_results' => 'من فعل منهم', 'out_people' => 'من تُركوا', 'out_results' => 'من فعل منهم'] as $k => $label)<label>{{ $label }}<input class="inp" name="{{ $k }}" inputmode="numeric" maxlength="9" required value="{{ old('do') === 'count' && ! $errors->has('seen') ? hub_str(old($k)) : $n[$k] }}"></label>@endforeach
    <button class="btn" name="do" value="count">احفظ العدد</button></form>
@else<ul class="tr-l"><li><span>من وصلتهم</span><b>{{ $n['shown_people'] ?? '—' }}، فعل منهم {{ $n['shown_results'] ?? '—' }}</b></li><li><span>من تُركوا</span><b>{{ $n['out_people'] ?? '—' }}، فعل منهم {{ $n['out_results'] ?? '—' }}</b></li></ul>@endif
</section>
@endif
@if ($e['may'] && $e['state'] === 'running')<details class="wq-more" @if (old('do') === 'end') open @endif><summary>أنهِ التجربة</summary><form method="POST" action="{{ $act }}" class="sl-task">@csrf<input type="hidden" name="id" value="{{ $e['id'] }}"><input type="hidden" name="seen" value="{{ $e['seen'] }}"><label>آخرُ يومٍ جرت فيه <input class="inp" type="date" name="ends_on" required value="{{ old('do') === 'end' ? hub_str(old('ends_on')) : '' }}"></label><button class="btn p" name="do" value="end">أنهِها</button></form></details>@endif
@if ($e['may'] && $e['state'] === 'ended')<details class="wq-more" @if (old('do') === 'read') open @endif><summary>اكتب ما استنتجتَه</summary><form method="POST" action="{{ $act }}" class="sl-task">@csrf<input type="hidden" name="id" value="{{ $e['id'] }}"><input type="hidden" name="seen" value="{{ $e['seen'] }}"><label class="wide">ما تستنتجه وما لا تقوله الأرقام <textarea class="inp" name="conclusion" rows="3" maxlength="1000" required>{{ hub_str(old('conclusion')) }}</textarea></label><button class="btn p" name="do" value="read">أغلق التجربة</button></form></details>@endif
@if ($e['may'] && $e['state'] === 'draft')<details class="wq-more" @if (old('do') === 'plan') open @endif><summary>عدّل الخطّة</summary>@include('marketing._plan_form')</details>@endif
@endsection
