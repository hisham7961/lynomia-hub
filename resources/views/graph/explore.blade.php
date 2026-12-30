@extends('layouts.app')
@section('title', 'مستكشف العلاقات — ' . ($def['label'] ?? $module))
@section('content')
{{-- ═ (الطور H · WP-H.2 · §33–36) مستكشفُ العلاقات ═
     إسقاطٌ فوق النماذج الحيّة مُرشَّحٌ خادميّاً بالكامل (RelationshipProjection):
     الشجرةُ `<ul>` الدلاليّةُ هي **الأصلُ** وتحمل الإسقاطَ كاملاً، والوضعُ البصريُّ
     عارضُ SVG محليٌّ ذاتيُّ التأليف (public/vendor/lynomia-graph) — لا مكتبةَ من
     شبكةِ توزيعٍ خارجية ولا خطوطَ ولا أيَّ طلبٍ خارجيّ من هذه الصفحة. --}}
@php $rootNode = $byKey[$p['root']] ?? null; @endphp

<div class="tk-top gx-top">
    <h2>{{ \Illuminate\Support\Str::limit($rootNode['label'] ?? $id, 44) }}</h2>
    <p>مستكشف العلاقات، {{ $def['label'] ?? $module }}. عُقد: {{ count($p['nodes']) }} · حوافّ: {{ count($p['edges']) }} · قفزات: {{ $p['hops'] }}</p>
    @if (! empty($focus))<span class="bdg g">{{ $focus }}</span>@endif
    @if (! empty($history))<span class="bdg wn">🕰️ يشمل التاريخ</span>@endif
    @if (! empty($directOnly))<span class="bdg">مباشرٌ فقط</span>@endif
    <div class="gx-tools">
        {{-- عمقُ القفزات — يقلّمه graph.max_hops صراحةً في الخدمة (يحفظ العدسات) --}}
        @php $lens = array_filter(['history' => $history ? 1 : null, 'direct' => $directOnly ? 1 : null]); @endphp
        @foreach (range(1, (int) $p['max_hops']) as $h)
            <a class="btn ghost sm {{ $h === (int) $p['hops'] ? 'p' : '' }}"
               href="{{ route('graph.explore', ['m' => $module, 'id' => $id, 'hops' => $h] + $lens) }}">{{ $h }} قفزة</a>
        @endforeach
        {{-- (§54) وضعُ التاريخ: يُدرِج الحوافَّ المُنهاةَ موسومةً «تاريخيّة» --}}
        <a class="btn ghost sm {{ $history ? 'p' : '' }}"
           href="{{ route('graph.explore', ['m' => $module, 'id' => $id, 'hops' => $p['hops']] + array_filter(['direct' => $directOnly ? 1 : null, 'history' => $history ? null : 1])) }}">🕰️ التاريخ</a>
        {{-- (§47/§49) مباشرٌ فقط: يُخفي الحوافَّ المشتقّة --}}
        <a class="btn ghost sm {{ $directOnly ? 'p' : '' }}"
           href="{{ route('graph.explore', ['m' => $module, 'id' => $id, 'hops' => $p['hops']] + array_filter(['history' => $history ? 1 : null, 'direct' => $directOnly ? null : 1])) }}">↳ مباشرٌ فقط</a>
        <a class="btn ghost sm" href="{{ route('graph.explore', ['m' => $module, 'id' => $id, 'hops' => $p['hops'], 'fresh' => 1] + $lens) }}">↻ تحديث</a>
        <a class="btn ghost sm" href="{{ route('m.show', [$module, $id]) }}">فتح السجل</a>
    </div>
</div>

{{-- السقفُ الصريح (نقدُ C4): بلوغُ graph.max_nodes يُعلَن — لا اقتطاعَ صامتاً --}}
@if ($p['capped'])
    <div class="note wn" role="status">
        ⚠️ <b>أُوقِف الإسقاطُ عند حدّ العُقد ({{ $p['max_nodes'] }})</b> — الجرافُ الكاملُ أوسعُ
        ممّا عُرض. ضيّق الجذرَ أو أنقص القفزات، أو ارفع «graph.max_nodes» من الإعدادات.
        العدّاداتُ على العُقد تبقى دقيقةً (مُرشَّحةً بنطاقك) ولو لم تُرسَم كلُّ الأبناء.
    </div>
@endif

@if ($p['unseen'])
    <div class="note" role="status">🔒 روابطُ حقولٍ محجوبةٍ عن دورك لا تُرسم ولا تُعدّ هنا ({{ $p['unseen'] }}).</div>
@endif

<div class="gx-canvas">
    <div class="gbar">
        <button class="btn sm p" type="button" id="gmode-tree">🌳 الشجرة</button>
        <button class="btn ghost sm" type="button" id="gmode-viz">🕸️ الجراف</button>
        <span class="spacer"></span>
        {{-- عروضُ المستكشف المحفوظة — SavedView القائم (module='graph')، لا جدولَ ثانياً --}}
        @foreach ($views as $v)
            <a class="bdg" href="{{ $v->url() }}">📌 {{ $v->name }}</a>
        @endforeach
        <form method="POST" action="{{ route('views.store') }}" class="inline gsave">
            @csrf
            <input type="hidden" name="module" value="graph">
            <input type="hidden" name="query" value="m={{ $module }}&id={{ $id }}&hops={{ $p['hops'] }}">
            <input class="inp" type="text" name="name" aria-label="اسمُ العرض" maxlength="60" required placeholder="احفظ هذا الإسقاط باسم…">
            <button class="btn ghost sm">💾 حفظ</button>
        </form>
    </div>

    {{-- ① الشجرةُ الدلاليّة — الأصلُ والبديلُ النصّيُّ معاً: الإسقاطُ المُرشَّحُ كاملاً --}}
    <div id="gtree">
        <ul class="gtree">
            @include('graph._node', ['key' => $p['root'], 'edge' => ''])
        </ul>
    </div>

    {{-- ② الوضعُ البصريّ — يُصيَّر محليّاً من الحمولة المضمَّنة نفسِها (لا طلبَ ثانياً) --}}
    <div id="gviz" hidden
         data-expand="{{ route('graph.expand') }}"
         data-explore="{{ route('graph.explore') }}"
         data-hops="{{ $p['hops'] }}">
        <p class="tk-hint">اضغط عقدةً لتوسيعها قفزةً (من الخادم، بترشيحه هو) — وضغطةٌ مزدوجة تجعلها جذراً.</p>
        <svg id="gsvg" role="img" aria-label="جراف العلاقات — البديل النصّيّ الكامل في الشجرة أعلاه"></svg>
    </div>
</div>

<script type="application/json" id="graph-data">@json($p)</script>
<script src="{{ asset('vendor/lynomia-graph/graph.js') }}" defer></script>

<script src="{{ asset('js/pages-talk.js') }}?v={{ config('hub.version') }}" defer></script>
@endsection
