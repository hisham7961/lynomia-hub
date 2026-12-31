@extends('layouts.app')
@section('title', 'جودة المصادر')
@section('content')
<div class="lx-head" style="--mh:var(--petrol)">
    <span class="lx-ico" aria-hidden="true">🔎</span><div><h2>جودة المصادر</h2><p>ما اكتمل من أودو، وما ينقص، وهل يطابقه</p></div>
    @if (hub_is_owner())<div class="spacer"></div><a class="btn ghost sm" href="{{ route('integrations.odoo') }}#sources">الربط والتفعيل</a>@endif
</div>

@if (! $all)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لم تُربط شركةٌ من أودو بشركةٍ هنا بعد. ابدأ من شاشة خوادم أودو.' : 'لم يُفعَّل الاستيرادُ لأيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
@if (count($all) > 1)
<form method="GET" action="{{ route('sources.quality') }}" class="sl-ask" aria-label="اختيار الشركة">
    <label>الشركة <select class="inp" name="company" data-submit-on-change><option value="">{{ \App\Support\Access\OneCompany::all() }}</option>@foreach ($all as $id => $n)<option value="{{ $id }}" @selected($id === $pick)>{{ $n }}</option>@endforeach</select></label>
    <button class="btn">عرض</button>
</form>
@endif
@foreach ($rows as $id => $parts)
<section class="tc-form" aria-labelledby="q-{{ $loop->index }}">
    <h3 id="q-{{ $loop->index }}">{{ $all[$id] }}</h3>
    @foreach (array_filter($parts, fn ($p) => $p['on']) as $p)
    <div class="sq"><div class="tc-spec">
        <div><h3 class="lbl">{{ $p['label'] }}</h3><span class="bdg {{ $p['tone'] === 'g' ? '' : $p['tone'] }}">{{ $p['state'] }}</span></div>
        <dl>
            <div><dt>مكتملٌ حتى</dt><dd>@if ($p['through'])<bdi dir="ltr">{{ $p['through']->format('Y-m-d H:i') }}</bdi>@else لم يكتمل بعد @endif</dd></div>
            <div><dt>أوّلُ يومٍ فيه</dt><dd>@if ($p['since'])<bdi dir="ltr">{{ $p['since'] }}</bdi>@elseif ($p['key'] === 'stock')لقطةٌ حاليّة بلا تاريخ@else—@endif</dd></div>
            <div><dt>المطابقةُ مع أودو</dt><dd>
                @if (! in_array($p['key'], ['orders', 'invoices', 'ledger'], true))لا تُقارَن بعد
                @elseif (! $p['check'])لم تُقارَن بعد
                @else
                    @if ($p['check']['differs'])لا يطابق في {{ $months($p['check']['differs']) }}@elseif ($p['check']['agrees'] || $p['check']['moved'])لا فرقَ حقيقيّ@else تعذّرت المقارنة@endif
                    <small>@if ($p['check']['from'] === $p['check']['to'])شهر <bdi dir="ltr">{{ $p['check']['to'] }}</bdi>@else من <bdi dir="ltr">{{ $p['check']['from'] }}</bdi> إلى <bdi dir="ltr">{{ $p['check']['to'] }}</bdi>@endif</small>
                    <small>قورن <bdi dir="ltr">{{ $p['check']['at']->format('Y-m-d H:i') }}</bdi></small>
                @endif</dd></div>
        </dl>
    </div>
    @if ($p['gaps'] || ($p['check']['differs'] ?? 0) || ($p['check']['moved'] ?? 0) || ($p['check']['failed'] ?? 0))
    <ul class="sl-notes">
        @foreach ($p['gaps'] as $g)<li>{{ $g }}</li>@endforeach
        @foreach ($p['check']['months'] ?? [] as $m)
            <li><b><bdi dir="ltr">{{ $m['month'] }}</bdi></b>: {{ $m['words'] }}@if ($m['reason']) ({{ $m['reason'] }})@endif
                @foreach ($m['totals'] as $t)<br>{{ $name($t['key']) }}: في أودو <bdi dir="ltr">{{ $money($t['source']) }}</bdi>، وعندنا <bdi dir="ltr">{{ $money($t['mirror']) }}</bdi>@endforeach</li>
        @endforeach
        @if (($p['check']['differs'] ?? 0) > count($p['check']['months'] ?? []))<li>وقبلها {{ $months($p['check']['differs'] - count($p['check']['months'])) }}.</li>@endif
        @if ($p['check']['moved'] ?? 0)<li>تبدّل في أودو بعد آخر استيراد: {{ $months($p['check']['moved']) }}. ليس خطأً، ويلحقه الاستيرادُ التالي.</li>@endif
        @if ($p['check']['failed'] ?? 0)<li>رفض أودو جمعَ {{ $months($p['check']['failed']) }} فلم تُقارَن.</li>@endif
    </ul>
    @endif
    </div>
    @endforeach
    @foreach (collect($parts)->where('on', false)->groupBy('state') as $why => $off)<p class="sq"><span class="bdg">{{ $why }}</span> {{ $off->pluck('label')->implode('، ') }}</p>@endforeach
</section>
@endforeach
@if ($more > 0)<p class="sl-note">و{{ $more }} شركةٌ أخرى. اخترها من القائمة أعلاه.</p>@endif
<p class="tc-none">الأرقامُ من نسخةٍ للقراءة، لا يُكتب شيءٌ في أودو. وتُقارَن الشهورُ المغلقةُ من آخر سنتين مرّةً كلَّ يوم.</p>
@endif
@endsection
