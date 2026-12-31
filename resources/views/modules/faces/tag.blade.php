{{-- بطاقةُ العهدة المعلّقة: الرمزُ كبيراً لأنه ما يُقرأ على الجهاز --}}
<div class="fc-tag">
@foreach ($xs as $x)
    @php $dl = $x->days('to'); @endphp
    <article class="fx {{ 'h-' . $x->hue() }}">
        <a class="tg-code" hx-boost="false" href="{{ $x->url() }}"><i aria-hidden="true"></i><small>{{ $x->text('kind') ?? '—' }}</small><b class="ltr">{{ $x->text('code') ?? $x->nil('code', 'بلا رمز') }}</b></a>
        <div class="tg-body"><h3><a hx-boost="false" href="{{ $x->url() }}">{{ $x->name() }}</a></h3>
            <p>{{ implode(' · ', array_filter([$x->text('sub'), $x->text('ref')])) }}</p>
            @if ($module === 'assets')<div class="pp-boss">@if ($x->text('who'))<i>{{ $x->initials($x->text('who')) }}</i><span><small>في عهدة</small>{{ $x->text('who') }}</span>@else<i class="nil">—</i><span><small>في عهدة</small>{{ $x->nil('who', 'لا أحد') }}</span>@endif</div>@endif
            <div class="dl-tags">@include('modules.faces._status')</div>
            @if ($dl !== null)<div class="fx-due {{ $dl < 0 ? 'late' : ($dl < 60 ? 'soon' : '') }}">{{ $x->label('to') }} <b>{{ $x->left('to') }}</b></div>@endif</div>
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
