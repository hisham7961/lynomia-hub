@extends('layouts.app')
@section('title', 'رحلة العميل — ' . $client->name)
@section('content')
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل">
            <a href="{{ route('m.show', ['clients', $client->id]) }}">ملف العميل</a>
            <span aria-hidden="true">‹</span><b>الرحلة</b>
        </nav>
        <h2>🧭 رحلة {{ $client->name }} {{ $client->vip ? '👑' : '' }}</h2>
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

{{-- المالُ أولاً: ما حُصّل من مجموع فواتيره، ثم الطريقُ بشهوره ومحطاته --}}
@php $jT = (float) $fin['total']; $jP = (float) $fin['paid']; $jL = $jT - $jP; $jPc = $jT > 0 ? max(0, min(100, $jP / $jT * 100)) : 0; $jHue = ['عرض سعر' => 'azure', 'عقد' => 'amber', 'اجتماع' => 'aqua', 'قرار' => 'violet', 'تعليق' => 'graphite']; $jM = null; @endphp
<section class="rz-pay">
    <div><b>{{ number_format($jT, 1) }}</b><span>إجمالي فواتيره</span></div>
    <figure><span role="img" aria-label="حُصّل {{ round($jPc) }}٪"><i style="width:{{ $jPc }}%"></i></span>
        <figcaption><span><b>{{ number_format($jP, 1) }}</b> حصّلناه منه</span><span class="{{ $jL > 0 ? 'late' : '' }}"><b>{{ number_format($jL, 1) }}</b> غير محصّل</span></figcaption></figure>
    <div><b>{{ collect($events)->where('label', 'عرض سعر')->count() }}</b><span>عروض سعر</span></div>
    <div><b>{{ collect($events)->where('label', 'عقد')->count() }}</b><span>عقود</span></div>
</section>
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
<details class="rz-how"><summary>من أين تُبنى الرحلة؟</summary><div> العروض والعقود والاجتماعات والقرارات المرتبطة بالعميل مرجعياً، وتعليقات فريقك على ملفه.<br>
        💵 <b>المستندات المالية:</b>
        {{ $fin['linked'] }} مرتبط بالعميل مرجعياً
        @if ($fin['byName'])
            و<b>{{ $fin['byName'] }} مطابَق باسم الطرف نصياً</b> — الربط النصي يكسره تغيير الاسم
            ويخلط عميلين متشابهي الاسم، فاختر العميل في حقل «العميل (مرتبط)» على تلك المستندات.
        @else
            — كلها مرتبطة مرجعياً.
        @endif
</div></details>
@endsection
