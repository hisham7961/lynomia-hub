@extends('layouts.app')
@section('title', 'قوائم المجموعة')
@section('content')
@php use App\Support\Group\{Runs, Statement}; [$a, $b] = Statement::months($from, $to); $q = [$g->id, 'from' => $a, 'to' => $b]; @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🏢</span><div><h2>قوائمُ {{ $g->name }}</h2></div><div class="spacer"></div><a class="btn ghost sm" href="{{ route('companygroups.show', $g->id) }}">المجموعة</a></div>
<form method="GET" class="sl-ask"><label>من شهر <input class="inp" type="month" name="from" value="{{ $a }}"></label><label>إلى شهر <input class="inp" type="month" name="to" value="{{ $b }}"></label><button class="btn">اعرض</button></form>
<nav class="wq-do" aria-label="ما وراء القوائم"><a class="btn ghost" href="{{ route('companygroups.setup', $g->id) }}">الإعداد</a><a class="btn ghost" href="{{ route('companygroups.entries', $q) }}">قيودُ المجموعة</a></nav>
@if ($c === null)
    @include('partials.empty', ['art' => 'empty', 'text' => 'لم يُكتب إعدادُ القوائم بعد: عملتُها وأسعارُ ترجمتها.'])
@else
@if ($c['problems'])<section class="sl-next" aria-labelledby="cg-p"><h3 id="cg-p">القوائمُ ناقصة</h3><p>لا مجموعَ حتى يكتمل هذا:</p>
    <ul class="wq-acted">@foreach ($c['problems'] as $p)<li><span>@if ($p['company'])<b>{{ $names[$p['company']] }}:</b> @endif{{ $p['text'] }}@if ($whole && $p['private']). {{ $p['private'] }}@endif.</span></li>@endforeach</ul></section>
@elseif ($waiting)<p class="sl-note">لهذه الفترة <a href="{{ route('companygroups.run', $waiting->id) }}">قوائمُ تنتظر الاعتماد</a>. وما هنا دفاترُ الآن.</p>
@elseif ($mayPrepare)<section class="sl-next" aria-labelledby="cg-w"><h3 id="cg-w">أرسلها للاعتماد</h3><p>يعتمدها شخصٌ لم يُعدّها ولم يكتب شيئاً بُنيت عليه: لا قيداً فيها، ولا إعداداً أو جهةَ اتصالٍ أو عضويّةً أو حصّةً أو ربطاً أو سعراً من أيّامها أو كُتب بعد أوّلها. وتُحفظ كما هي أمامك.</p>
    @foreach ($errors->all() as $why)<p class="sl-note bad">{{ $why }}</p>@endforeach
    <form method="POST" action="{{ route('companygroups.submit', $g->id) }}" class="sl-task">@csrf<input type="hidden" name="from" value="{{ $a }}"><input type="hidden" name="to" value="{{ $b }}"><input type="hidden" name="seen" value="{{ $hash }}">
        <label class="wide">{{ Runs::hasUnmatched($c) ? 'لماذا لم يتطابق ما بين الشركات؟' : 'ملاحظة، إن شئت' }} <textarea class="inp" name="note" rows="2" maxlength="{{ Runs::TEXT_MAX }}" @required(Runs::hasUnmatched($c))>{{ old('note') }}</textarea></label><button class="btn p">أرسلها</button></form></section>
@endif
@include('companygroups._sheet')
@include('companygroups._beneath')
@endif
@endsection
