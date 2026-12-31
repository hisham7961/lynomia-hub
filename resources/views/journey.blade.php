@extends('layouts.app')
@use('App\Support\Finance\Currency')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'رحلة العميل — ' . $name)
@section('content')
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل">
            <a href="{{ route('m.show', ['clients', $client->id]) }}">ملف العميل</a>
            <span aria-hidden="true">‹</span><b>الرحلة</b>
        </nav>
        <h2>🧭 رحلة {{ $name }} {{ $client->vip ? '👑' : '' }}</h2>
        <div class="sub">
            @if ($client->vip)<span class="bdg wn">عميل VIP</span>@endif
            @if ($client->stage)<span class="bdg">{{ $client->stage }}</span>@endif
            @if ($client->value)<span class="bdg">فرصة {{ number_format((float) $client->value) }}</span>@endif
            @if ($client->prob !== null)<span class="bdg">إغلاق {{ (int) $client->prob }}٪</span>@endif
        </div>
    </div>
    <div class="spacer"></div>
    @include('partials.ask_about', ['module' => 'clients', 'id' => $client->id])
</div>

{{-- المالُ أولاً: ما حُصّل من مجموع فواتيره (كلُّ عملةٍ وحدَها)، ثم الطريقُ بشهوره ومحطاته --}}
@php
    // المجموعُ بلا عملته لا يُقال، والنسبةُ والمتبقّي يكشفان الحقلَ الآخر
    [$jSeeT, $jSeeP] = [! FieldMask::hidden('fin', ['total', 'currency']), ! FieldMask::hidden('fin', ['paid', 'currency'])];
    $jMoney = ! $fin['see'] || (! $jSeeT && ! $jSeeP) ? ['' => null] : ($fin['money'] ?: [Currency::canon(null) => ['total' => 0, 'paid' => 0]]);
    $jHue = ['عرض سعر' => 'azure', 'عقد' => 'amber', 'اجتماع' => 'aqua', 'قرار' => 'violet', 'تعليق' => 'graphite']; $jM = null;
@endphp
@foreach ($jMoney as $jC => $jV)
@php $jT = (float) ($jV['total'] ?? 0); $jP = (float) ($jV['paid'] ?? 0); $jL = $jT - $jP; $jPc = $jT > 0 ? max(0, min(100, $jP / $jT * 100)) : 0; @endphp
<section class="rz-pay">
    @if ($jV)
    <div><b>{{ $jSeeT ? number_format($jT, 1) : FieldMask::TEXT }}</b><span>إجمالي فواتيره، {{ $jC }}</span></div>
    <figure>@if ($jSeeT && $jSeeP)<span role="img" aria-label="حُصّل {{ round($jPc) }}٪"><i style="width:{{ $jPc }}%"></i></span>@endif
        <figcaption><span>@if ($jSeeP)<b>{{ number_format($jP, 1) }}</b> حصّلناه منه@else<b>{{ FieldMask::TEXT }}</b>، ما حصّلناه منه@endif</span>@if ($jSeeT && $jSeeP)<span class="{{ $jL > 0 ? 'late' : '' }}"><b>{{ number_format($jL, 1) }}</b> غير محصّل</span>@endif</figcaption></figure>
    @elseif ($fin['see'] !== false)
    <div><b>{{ FieldMask::TEXT }}</b><span>فواتيره وما حُصّل منها</span></div>
    @endif
    @if ($loop->last)
    @isset ($counts['quotes'])<div><b>{{ $counts['quotes'] }}</b><span>عروض سعر</span></div>@endisset
    @isset ($counts['contracts'])<div><b>{{ $counts['contracts'] }}</b><span>عقود</span></div>@endisset
    @endif
</section>
@endforeach
<ol class="rz-road">
    @forelse ($events as $e)
        @php $jd = substr($e['at'], 0, 10); $jk = substr($jd, 0, 7); @endphp
        @if ($jk !== $jM)<li class="mon"><bdi>{{ $jk }}</bdi></li>@php $jM = $jk; @endphp@endif
        <li class="{{ 'h-' . ($jHue[$e['label']] ?? 'teal') }}"><i aria-hidden="true">{{ $e['ico'] }}</i>
            <div><small>{{ $e['label'] }}@if ($e['status']) <span class="bdg {{ hub_tone($e['status']) }}">{{ $e['status'] }}</span>@endif</small>
                @if ($e['url'])<a href="{{ $e['url'] }}">{{ $e['title'] }}</a>@else<b>{{ $e['title'] }}</b>@endif</div>
            <time class="mono">{{ $jd }}</time></li>
    @empty
        <li class="nil">@include('partials.empty', ['icon' => '🧭', 'text' => 'لا أحداث بعد — العروض والعقود والاجتماعات والفواتير تظهر هنا تلقائياً'])</li>
    @endforelse
</ol>
<details class="rz-how"><summary>من أين تُبنى الرحلة؟</summary><div> العروض والعقود والاجتماعات والقرارات المرتبطة بالعميل مرجعياً، وتعليقات فريقك على ملفه.@if ($cut) يعرض الخيطُ أحدثَ {{ $cut }} من كلِّ صنف، والأعدادُ والمجاميعُ للكل.@endif<br>
        @if ($fin['see'])
        💵 <b>المستندات المالية:</b>
        {{ $fin['linked'] }} مرتبط بالعميل مرجعياً
        @if ($fin['byName'])
            و<b>{{ $fin['byName'] }} مطابَق باسم الطرف نصياً</b> — الربط النصي يكسره تغيير الاسم
            ويخلط عميلين متشابهي الاسم، فاختر العميل في حقل «العميل (مرتبط)» على تلك المستندات.
        @else
            — كلها مرتبطة مرجعياً.
        @endif
        <br>المجموعُ من فواتير مبيعاته القائمة: لا دفعاتٌ ولا مصروفاتٌ ولا مسودةٌ ولا ملغاة.
        @endif
</div></details>
@endsection
