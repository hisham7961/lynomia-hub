{{-- أوراقٌ بحجمها: الرقمُ في الزاوية، والطرفُ والقيمة، والمدةُ على الحافة، والحالةُ ختم --}}
<div class="fc-paper">
@foreach ($xs as $x)
    @php $el = $x->elapsed(); $dl = $x->days('to'); $ttl = $x->text('title') ?? $x->name(); @endphp
    <article class="fx {{ 'h-' . $x->hue() }}">
        <a class="pr-sheet" hx-boost="false" href="{{ $x->url() }}">
            <span class="pr-top"><small>{{ $x->text('kind') ?? $x->def['label'] }}</small>@if ($x->text('no'))<bdi class="mono">{{ $x->text('no') }}</bdi>@endif</span>
            <b class="pr-ttl">{{ $ttl }}</b>
            @if ($x->text('by'))<span class="pr-by"><small>{{ $x->label('by') }}</small>{{ $x->text('by') }}</span>@endif
            <span class="pr-lines" aria-hidden="true"><i></i><i></i><i></i></span>
            @if (($m = $x->money()) !== null)<span class="pr-amt"><b>{{ $m }}</b> {{ $x->cur() }}</span>@endif
            @if ($x->row->privileged_at ?? null)<span class="pr-seal">سرية مهنية</span>@elseif ($x->text('seal'))<span class="pr-seal">{{ $x->text('seal') }}</span>@endif
            @if ($x->status())<span class="pr-stamp">{{ $x->status() }}</span>@endif
        </a>
        @if ($dl !== null || $x->date('from'))
        <div class="pr-term {{ $dl !== null && $dl < 0 ? 'late' : ($dl !== null && $dl < 60 ? 'soon' : '') }}">
            <span class="pr-bar" style="--p:{{ $el ?? ($dl !== null && $dl < 0 ? 100 : 0) }}%"><i></i></span>
            <small>{{ $x->text('from') ?? $x->nil('from', '—') }}</small><b>{{ $dl === null ? $x->nil('to', 'بلا نهاية مسجَّلة') : $x->left('to') }}</b><small>{{ $x->text('to') ?? '' }}</small>
        </div>@endif
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
