{{-- الرفّ: ارتفاعُ الصناديق كميّتُها إلى ثلاثة أضعاف حدّ الطلب، والخطُّ حدُّ الطلب نفسُه --}}
@php $gs = []; foreach ($xs as $x) $gs[$x->text('grp') ?? $x->nil('grp', 'بلا مستودع')][] = $x; @endphp
<div class="fc-shelf">
@foreach ($gs as $g => $list)
    <section><h3>{{ $g }} <small>{{ count($list) }} صنف</small></h3>
        <div class="sh-row">
        @foreach ($list as $x)
            @php $q = (float) $x->num('n'); $min = $x->num('min'); $top = max($min ? $min * 3 : $q, $q, 1); $h = round($q / $top * 100); $ml = $min ? round($min / $top * 100) : null; $noQ = $x->blind('n'); $low = $noQ ? '' : ($q <= 0 ? 'empty' : ($min && $q <= $min ? 'low' : '')); $dl = $x->days('to'); $box = $x->num('box'); @endphp
            <article class="fx {{ $low }}">
                <a class="sh-bin" hx-boost="false" href="{{ $x->url() }}" style="--h:{{ $h }}%;{{ $ml !== null ? "--m:{$ml}%" : '' }}" aria-label="{{ $x->name() }}: {{ $x->text('n') }}"><i></i>@if ($ml !== null)<em title="حد الطلب {{ $x->text('min') }}"></em>@endif<b>{{ $noQ ? '—' : ($x->text('n') ?? '٠') }}</b><small>{{ $x->text('unit') ?? 'وحدة' }}</small></a>
                <h4><a hx-boost="false" href="{{ $x->url() }}">{{ $x->name() }}</a></h4>
                <p><bdi class="mono">{{ $x->text('code') }}</bdi>@if ($box && ! $noQ) · {{ number_format($q / $box, 1) }} كرتون@endif</p>
                <p class="sh-say">{{ $noQ ? 'الكمية ' . $x->nil('n', '') : ($low === 'empty' ? 'نفد' : ($low === 'low' ? 'عند حد الطلب ' . $x->text('min') : ($min ? 'حد الطلب ' . $x->text('min') : ($x->blind('min') ? 'حد الطلب ' . $x->nil('min', '') : 'بلا حد طلب')))) }}</p>
                @if ($dl !== null)<div class="fx-due {{ $dl < 0 ? 'late' : ($dl < 60 ? 'soon' : '') }}">{{ $x->label('to') }} <b>{{ $x->left('to') }}</b></div>@endif
                @include('modules.faces._status')@include('modules.faces._rest')@include('modules.faces._acts')
            </article>
        @endforeach
        </div>
    </section>
@endforeach
</div>
