{{-- مسارُ المشروع: القطارُ عند ما أُنجز، والعلامةُ أين يقف التقويم --}}
<div class="fc-route">
@foreach ($xs as $x)
    @php $pc = (float) $x->num('pct'); $el = $x->elapsed(); $dl = $x->days('to'); $noPc = $x->blind('pct'); $slow = ! $noPc && $el !== null && $pc + 10 < $el && ! $x->done(); @endphp
    <article class="fx {{ 'h-' . $F::hue($x->name()) }}">
        <a class="rt-mark" hx-boost="false" href="{{ $x->url() }}" tabindex="-1" aria-hidden="true">@if ($x->raw('logo'))<img src="{{ route('file.show', $x->raw('logo')) }}" alt="">@else{{ $x->initials() }}@endif</a>
        <div class="rt-id"><h3><a hx-boost="false" href="{{ $x->url() }}">{{ $x->name() }}</a></h3><p>{{ implode(' · ', array_filter([$x->text('ref'), $x->text('who')])) ?: '—' }}</p></div>
        <div class="rt-tags">@include('modules.faces._status')@if ($x->text('pri'))<span class="wk-pri {{ in_array($x->text('pri'), ['عاجلة', 'عالية']) ? 'hot' : '' }}">{{ $x->text('pri') }}</span>@endif</div>
        <div class="rt-line" style="--p:{{ min(100, $pc) }}%" role="img" aria-label="{{ $noPc ? 'الإنجاز ' . $x->nil('pct', '') : 'أُنجز ' . round($pc) . '٪' }}{{ $el !== null ? ' ومضى من الوقت ' . $el . '٪' : '' }}">
            <span class="rt-rail"><i></i></span><b class="rt-train{{ $noPc ? ' nil' : '' }}">{{ $noPc ? $x->nil('pct', '') : round($pc) . '٪' }}</b>@if ($el !== null)<em style="--e:{{ $el }}%">اليوم</em>@endif
            <small class="s">{{ $x->text('from') ?? $x->nil('from', 'بلا بداية') }}</small><small class="e">{{ $x->text('to') ? $x->label('to') . ' ' . $x->text('to') : $x->nil('to', 'بلا موعد إطلاق') }}</small></div>
        @if ($slow || $dl !== null)<div class="rt-say {{ $slow || ($dl < 0 && ! $x->done()) ? 'late' : '' }}">{{ $slow ? 'الإنجاز خلف الوقت بـ' . round($el - $pc) . ' نقطة' : ($dl !== null ? 'الإطلاق ' . $x->left('to') : '') }}</div>@endif
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
