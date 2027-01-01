@extends('layouts.app')
@section('title', 'ربط عميلين')
@section('content')
<div class="lx-head" style="--mh:var(--petrol)"><span class="lx-ico" aria-hidden="true">🔗</span>
    <div><h2>ربط عميل متجر بعميل أودو</h2><p>{{ $companyName }}</p></div><span class="spacer"></span>
    <a class="btn ghost" href="{{ route('sourcereview.index', ['company' => $company, 'tab' => 'linked', 'kind' => 'customer']) }}">العملاء المربوطون</a></div>
@foreach (['why', 'seen'] as $k)@error($k)<p class="sl-note bad" role="alert">{{ $message }}</p>@enderror @endforeach
<p class="sl-note">لا يُقترح هنا أحد. تشابه الاسم أو الرقم لا يجعلهما واحداً، فقارن مستنداتهما ثم قرّر. المتجر لا يعطينا اسم عميله، فيُعرف بطلب له.</p>
<form method="GET" action="{{ route('sourcereview.join') }}" class="sl-ask" aria-label="اختيار الطرفين" role="search">
    <input type="hidden" name="company" value="{{ $company }}">
    @if ($pair === null && $order !== '')<input type="hidden" name="order" value="{{ $order }}">@endif
    @if ($pair === null && $partner !== '')<input type="hidden" name="partner" value="{{ $partner }}">@endif
    <label>رقم طلب له في المتجر <input class="inp" type="search" name="n" maxlength="60" value="{{ $n }}"></label>
    <label>اسمه في أودو، أو رقم أمره أو فاتورته <input class="inp" type="search" name="q" maxlength="100" value="{{ $q }}"></label>
    <button class="btn">ابحث</button>
</form>
@if ($pair === null)
<form method="GET" action="{{ route('sourcereview.join') }}" class="rv-do" aria-label="من وُجد">
    <input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="n" value="{{ $n }}"><input type="hidden" name="q" value="{{ $q }}">
    @if ($n !== '')<fieldset><legend>صاحب أي طلب؟</legend>
        @forelse ($orders as $x)<label class="chk"><input type="radio" name="order" value="{{ $x['pick'] }}" @checked($order === $x['pick'] || count($orders) === 1) required> <span>{{ $x['name'] }}، {{ $x['where'] }}@foreach ($x['values'] as $v)، <bdi>{{ $v['value'] }}</bdi>@endforeach</span></label>@empty<p class="wq-nil">لا طلب بهذا الرقم يُعرف صاحبه.</p>@endforelse</fieldset>@endif
    @if ($q !== '')<fieldset><legend>أي عميل في أودو؟</legend>
        @forelse ($partners as $x)<label class="chk"><input type="radio" name="partner" value="{{ $x['pick'] }}" @checked($partner === $x['pick']) required> <span><bdi>{{ $x['name'] }}</bdi>، {{ $x['where'] }}</span></label>@empty<p class="wq-nil">لا عميل بهذا له مستند في هذه الشركة.</p>@endforelse
        @if (count($partners) === \App\Support\Fabric\Identity\Meeting::MOST)<p class="sub">يظهر أول عشرة. اكتب اسماً أدق إن لم تجده.</p>@endif</fieldset>@endif
    @if ($orders && $partners)<button class="btn p">ضعهما جنباً إلى جنب</button>@endif
</form>
@else
<article class="rv-ask" aria-label="الطرفان">
    <div class="rv-pair">
        @foreach ($pair['sides'] as $i => $s)@if ($i === 1)<div class="rv-tie"></div>@endif
        <div class="rv-side">@include('sourcereview._part', ['p' => $s['part']])
            <small>آخر مستنداته</small>
            @foreach ($s['documents'] as $d)<p class="sub"><bdi>{{ $d['name'] }}</bdi>@if ($d['day'])، <bdi dir="ltr">{{ $d['day'] }}</bdi>@endif{{ $d['amount'] ? '، ' : '' }}<bdi>{{ $d['amount'] }}</bdi></p>@endforeach
            @if ($s['with'])<small>مربوط من قبل بـ</small>@foreach ($s['with'] as $w)@include('sourcereview._part', ['p' => $w])@endforeach @endif
        </div>@endforeach
    </div>
    @if ($pair['same'])<p class="sub">هما مربوطان أصلاً.</p>
    @elseif ($pair['no'])<p class="sub">{{ $pair['no'] }}</p>
    @else
    @if ($pair['warn'])<p class="sl-note bad">{{ $pair['warn'] }}</p>@endif
    <form method="POST" action="{{ route('sourcereview.join.save') }}" class="rv-do">@csrf
        <input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="order" value="{{ $order }}"><input type="hidden" name="partner" value="{{ $partner }}"><input type="hidden" name="seen" value="{{ $pair['seen'] }}">
        <label>كيف عرفت؟ يبقى مع القرار <input class="inp" name="why" maxlength="500" value="{{ old('why') }}" required></label>
        <button class="btn p">اربطهما: هما عميل واحد</button>
        <p class="sub">يُرجع عن الربط من «ما قُرّر».</p>
    </form>@endif
</article>
@endif
@endsection
