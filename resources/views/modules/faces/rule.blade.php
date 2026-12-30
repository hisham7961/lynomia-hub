{{-- القاعدةُ جملةٌ تُقرأ: إذا كان… فافعل… --}}
@php $mods = hub_modules(); @endphp
<div class="fc-rule">
@foreach ($xs as $x)
    @php $m = $x->raw('mod'); $md = $m ? ($mods[$m] ?? null) : null; $fl = $x->raw('field'); $fd = $md ? collect($md['fields'])->first(fn ($f) => $f['key'] === $fl || $f['col'] === $fl) : null; $on = ! in_array($x->status(), ['متوقفة', 'متوقف', 'موقوفة'], true); @endphp
    <article class="fx {{ $on ? 'on' : 'off' }}">
        <span class="ru-sw" title="{{ $x->status() }}" aria-hidden="true"><i></i></span>
        <div>
            <h3><a hx-boost="false" href="{{ $x->url() }}">{{ $x->name() }}</a></h3>
            <p class="ru-say">
            @if ($module === 'autos')<em>عند</em> <b class="if">{{ $x->text('trigger') ?? '؟' }}</b>@foreach (['then', 'then2', 'then3'] as $r)@if ($x->text($r) && $x->text($r) !== '—') <em>ثم</em> <b class="do">{{ $x->text($r) }}</b>@endif @endforeach
            @else<em>إذا كان</em> <b class="if">{{ $fd['label'] ?? $fl ?? '؟' }}</b> <em>في</em> <b class="if">{{ $md['label'] ?? $m ?? '؟' }}</b> <em>{{ $x->text('op') }}</em> <b class="vl">{{ $x->text('val') ?? '؟' }}</b> <em>نبِّه</em> <b class="do">{{ $x->text('then') ?? 'من يعنيه الأمر' }}</b>@endif</p>
        </div>
        <div class="dl-tags">@if ($x->text('mark'))<span class="{{ in_array($x->text('mark'), ['حرج', 'عالي']) ? 'hot' : '' }}">{{ $x->text('mark') }}</span>@endif @include('modules.faces._status')</div>
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
