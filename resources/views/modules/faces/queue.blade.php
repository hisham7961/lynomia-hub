{{-- الوارد: من طلب، بكلماته، ومنذ متى ينتظر --}}
<div class="fc-queue">
@foreach ($xs as $x)
    @php $pri = $x->text('pri'); $hot = in_array($pri, ['عاجلة', 'عاجلة جداً', 'عاجل', 'عالية'], true); $open = ! in_array(hub_tone((string) $x->status()), ['ok', 'bad'], true); $dl = $x->days('to'); @endphp
    <article class="fx {{ 'h-' . $x->hue() }} {{ $open ? 'open' : '' }} {{ $hot ? 'hot' : '' }}">
        <span class="qu-ava" aria-hidden="true">{{ $x->initials($x->text('by')) }}</span>
        <div class="qu-say">
            <p class="qu-by"><b>{{ $x->text('by') ?? $x->nil('by', 'غير معروف') }}</b>@if ($x->text('via'))<span>عبر {{ $x->text('via') }}</span>@endif<time title="{{ $x->row->created_at }}">{{ optional($x->row->created_at)->diffForHumans() }}</time></p>
            <h3><a hx-boost="false" href="{{ $x->url() }}">{{ $x->name() }}</a></h3>
            @if ($x->text('text'))<blockquote>{{ \Illuminate\Support\Str::limit($x->text('text'), 170) }}</blockquote>@endif
            <div class="dl-tags">@foreach (['kind', 'ref'] as $r)@if ($x->text($r))<span>{{ $x->text($r) }}</span>@endif @endforeach @if ($pri)<span class="{{ $hot ? 'hot' : '' }}">{{ $pri }}</span>@endif</div>
        </div>
        <div class="qu-end">@include('modules.faces._status')
            @if (($m = $x->money()) !== null)<b class="qu-amt">{{ $m }} <small>{{ $x->cur() }}</small></b>@endif
            @if ($dl !== null)<span class="fx-due {{ $dl < 0 && $open ? 'late' : ($dl < 3 && $open ? 'soon' : '') }}">{{ $x->label('to') }} <b>{{ $x->left('to') }}</b></span>@endif
            <small>{{ $x->text('who') ? 'عند ' . $x->text('who') : ($x->label('who') ? 'لم يُسنَد' : '') }}</small></div>
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
