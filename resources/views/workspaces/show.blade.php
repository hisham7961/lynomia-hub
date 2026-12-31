@extends('layouts.app')
@section('title', $ws['label'])
@section('content')
{{-- صفحة مساحة العمل المركزية (CTO م2): المجال كله في شاشة واحدة --}}
@php
    $total = collect($cards)->sum('count');
    $week = collect($cards)->sum('week');
    $wHue = hub_mod_look(collect($ws['modules'])->first() ?? '')['hue'];
@endphp
<div class="ws-hall {{ 'h-' . ($wHue) }}">
    <i aria-hidden="true">{{ $ws['icon'] }}</i>
    <div><h2>{{ $ws['label'] }}</h2><p>{{ $ws['desc'] }}</p></div>
    <dl>
        <div><dt>سجلاً في المساحة</dt><dd>{{ number_format($total) }}</dd></div>
        <div><dt>أُضيف آخر ٧ أيام</dt><dd>{{ number_format($week) }}</dd></div>
        <div class="owe"><dd><b>{{ $expiryN ?: ($withheld ? 'محجوب' : 0) }}</b><span>يستحق أو ينتهي خلال {{ hub_radar_window() }} يوماً</span></dd></div>
        <div><dt>وحدة نشطة</dt><dd>{{ count($ws['modules']) }}</dd></div>
    </dl>
</div>

{{-- شريط تنقل بين المساحات — سياقٌ دائم بلا عودة للقائمة --}}
<nav class="ws-doors" aria-label="المساحات">
    @foreach ($all as $k => $w)
        <a class="{{ $k === $ws['key'] ? 'on' : '' }}" @if ($k === $ws['key']) aria-current="page" @endif href="{{ route('workspace', $k) }}">{{ $w['icon'] }} {{ $w['label'] }}</a>
    @endforeach
    {{-- (الطور H · WP-H.3 · §37–38) توسيعُ مساحة التقنية: بابُ مساحةِ العمل التقنية —
         الرابطُ يظهر لمن يبلغها فعلاً (داخليٌّ غيرُ معزولٍ بعملاءَ ولا بشركات، مالكٌ
         أو مراقب)، والحرسُ الحقيقيُّ في متحكّمها لا في إخفاء الرابط. --}}
    @if ($ws['key'] === 'digital'
         && ! hub_is_client(auth()->user()) && hub_client_ids() === null
         && (hub_is_owner(auth()->user()) || hub_monitor(auth()->user()))
         && hub_company_ids() === null)
        <a class="tech" href="{{ route('tech.workspace') }}">🛠️ مساحة العمل التقنية</a>
    @endif
</nav>

<div class="ws-page">
    {{-- الوحداتُ في أجنحتها حسب IA (P3): كلُّ جناحٍ بمكاتبه ومراكزه --}}
    <div class="ws-wings">
        <h3 class="vh">وحدات المساحة</h3>
        @foreach ($layout['sections'] as $sec)
            <section id="sec-{{ $sec['key'] }}">
                <h4>{{ $sec['label'] }}</h4>
                @if (count($sec['modules']))
                    <div class="ws-desks">
                        @foreach ($sec['modules'] as $mk)
                            @include('workspaces._modcard', ['mk' => $mk, 'cards' => $cards, 'attention' => $attention])
                        @endforeach
                    </div>
                @endif
                {{-- مراكزُ هذا القسم (مجموعةً تحت قسمها — WP-3.3) --}}
                @if (count($sec['centers']))
                    <p class="ws-cent">@foreach ($sec['centers'] as $c)<a href="{{ route($c['route']) }}">{{ $c['label'] }}</a>@endforeach</p>
                @endif
            </section>
        @endforeach

        {{-- وحداتٌ لم يُصنّفها IA في قسمٍ — تبقى معروضةً (صفر فقدان) --}}
        @if (count($layout['ungrouped_modules']))
            <section><h4>أخرى</h4>
                <div class="ws-desks">
                @foreach ($layout['ungrouped_modules'] as $mk)
                    @include('workspaces._modcard', ['mk' => $mk, 'cards' => $cards, 'attention' => $attention])
                @endforeach
                </div></section>
        @endif

        {{-- مراكزُ المساحة غيرُ المنتمية لقسمٍ (بيتُها مجالٌ آخر) — تبقى معروضةً هنا (صفر فقدان) --}}
        @if (count($layout['ungrouped_centers']))
            <section><h4>مراكز المساحة</h4>
                <p class="ws-cent">@foreach ($layout['ungrouped_centers'] as $c)<a href="{{ route($c['route']) }}">{{ $c['label'] }}</a>@endforeach</p></section>
        @endif
    </div>

    <aside class="ws-side">
        <details class="ws-new"><summary class="btn p">＋ سجلٌّ جديد</summary><div>
            @foreach ($ws['modules'] as $mk)
                @if (hub_can(auth()->user(), $mk, 'a'))<a href="{{ route('m.create', $mk) }}">＋ {{ hub_mod($mk)['label'] }}</a>@endif
            @endforeach
        </div></details>

        {{-- يستحق قريباً — من رادار الانتهاء الحقيقي.
             الشارةُ تقول **كم وقع** لا كم يسع الجدولُ (W-4)، والرابطُ يفتح الرادارَ
             كلَّه حين يُقصّ المسرود — فلا يُقرأ سقفُ العرضِ على أنّه الواقع. --}}
        <h3>يستحق أو ينتهي قريباً <span class="bdg">{{ $expiryN ?: ($withheld ? 'محجوب' : 0) }}</span>
            @if ($expiryN > $expiry->count())<a href="{{ route('alerts') }}">الكل ←</a>@endif</h3>
        <ul class="ws-due">
            @forelse ($expiry as $i)
                <li class="{{ $i['days'] <= 7 ? 'hot' : '' }}"><b>{{ abs($i['days']) }}</b><span><a href="{{ hub_expiry_url($i) }}">{{ \Illuminate\Support\Str::limit($i['name'], 34) }}</a>
                    <small>{{ $i['days'] < 0 ? 'متأخر ' . abs($i['days']) . ' يوم' : 'بعد ' . $i['days'] . ' يوم' }}، {{ $i['mlabel'] }} · {{ $i['flabel'] }}</small></span></li>
            @empty
                @if (! $withheld)<li class="tk-hint">لا شيء يستحق أو ينتهي خلال {{ hub_radar_window() }} يوماً في هذه المساحة</li>@endif
            @endforelse
            @if ($withheld)<li class="tk-hint">محجوب عن دورك: {{ implode(' · ', $withheld) }}</li>@endif
        </ul>

        <h3>آخر النشاط</h3>
        <ul class="ws-act">
            @forelse ($activity as $a)
                <li><time>{{ \Illuminate\Support\Carbon::parse($a->created_at)->format('m-d H:i') }}</time>
                    <span>{{ $actors[$a->user_id] ?? '—' }} <b>{{ $a->action }}</b>
                    <small>{{ hub_mod($a->module)['label'] ?? $a->module }}{{ $a->name ? ' — ' . $a->name : '' }}</small>
                    @if ($a->record_id && hub_mod($a->module))<a href="{{ route('m.show', [$a->module, $a->record_id]) }}">فتح</a>@endif</span></li>
            @empty
                <li class="tk-hint">لا نشاط مسجلاً بعد في وحدات هذه المساحة</li>
            @endforelse
        </ul>
    </aside>
</div>
@endsection
