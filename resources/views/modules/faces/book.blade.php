{{-- رفُّ المكتبة: كعبُ الكتاب لونُ صنفه، وغلافُه عنوانُه --}}
<div class="fc-book">
@foreach ($xs as $x)
    @php $dl = $x->days('to'); @endphp
    <article class="fx {{ 'h-' . $x->tone('kind') }}">
        <a class="bk-cover" hx-boost="false" href="{{ $x->url() }}">
            <small>{{ $x->text('kind') ?? $x->nil('kind', 'بلا تصنيف') }}</small><b>{{ $x->name() }}</b>
            <span>{{ $x->text('ver') ? 'إصدار ' . $x->text('ver') : $x->nil('ver', 'بلا رقم إصدار') }}</span>
            @if ($x->raw('seal'))<em>{{ $x->label('seal') }}</em>@endif
        </a>
        <div class="bk-foot">@include('modules.faces._status')
            @if ($dl !== null)<span class="fx-due {{ $dl < 0 ? 'late' : ($dl < 45 ? 'soon' : '') }}">{{ $x->label('to') }} <b>{{ $x->left('to') }}</b></span>@endif</div>
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
