@extends('layouts.app')
@section('title', 'جلساتُ الجرد')
@section('content')
<div class="lx-head" style="--mh:{{ hub_mod_look('assets')['color'] }}">
    <span class="lx-ico">📋</span><div><h2>جلساتُ الجرد</h2></div><div class="spacer"></div>
    @if (hub_can(auth()->user(), 'assets', 'e'))
        <form method="POST" action="{{ route('inventory.freeze') }}">@csrf<button class="btn p" type="submit">جمّد لقطةً جديدة</button></form>
    @endif
</div>
@if (session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if (session('err'))<div class="flash bad">{{ session('err') }}</div>@endif
@if ($sessions->isEmpty())
    <div class="wq-first"><span class="wq-rack" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></span><p><b>لا جلساتِ جردٍ بعد</b>ابدأ بتجميدِ لقطة: تُحفظ أصولُ نطاقك كما هي الآن، ثم تُطابَق بالمسح.</p></div>
@else
    <ul class="wq-sess">
    @foreach ($sessions as $s)
        @php $open = (string) $s->status === \App\Models\InventorySession::OPEN; $pc = $s->items_count ? min(100, round($s->scans_count / $s->items_count * 100)) : 0; @endphp
        <li class="{{ $open ? 'on' : '' }}"><a href="{{ route('inventory.show', $s->id) }}">
            <span class="wq-rack" aria-hidden="true">@for ($i = 1; $i <= 12; $i++)<i class="{{ $s->scans_count && $i <= max(1, round($pc * 12 / 100)) ? 'f' : '' }}"></i>@endfor</span>
            <b><bdi class="mono">{{ \Illuminate\Support\Str::limit($s->id, 8, '') }}</bdi> <span class="bdg {{ $open ? 'wn' : 'g' }}">{{ $s->status }}</span></b>
            <span>{{ $s->scans_count }} مسحة على {{ $s->items_count }} صنفاً مجمَّداً</span>
            <small class="mono">{{ optional($s->created_at)->format('Y-m-d H:i') }}</small></a></li>
    @endforeach
    </ul>
@endif
<details class="wq-panel"><summary>ما الذي تحفظه الجلسة؟</summary><div class="wq-pb"><p class="wq-nil">لقطةٌ مجمَّدةٌ لأصولِ نطاقك لا تتحرّك بتغيّرِ الأصل بعدها. كلُّ مسحٍ مختومٌ بمن مسح ومتى، والإغلاقُ خلفَ تصعيدِ المصادقة.</p></div></details>
@endsection
