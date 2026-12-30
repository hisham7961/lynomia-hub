{{-- لافتاتُ الجهات: الاسمُ كما يُكتب على الباب --}}
<div class="fc-sign">
@foreach ($xs as $x)
    @php $mark = $x->text('mark'); $stars = $mark ? mb_substr_count($mark, '⭐') : 0; $dl = $x->days('to'); @endphp
    <article class="fx {{ 'h-' . ($x->text('kind') ? $x->tone('kind') : $F::hue($x->name())) }}">
        <a class="sg-board" hx-boost="false" href="{{ $x->url() }}">
            @if ($x->raw('logo'))<img src="{{ route('file.show', $x->raw('logo')) }}" alt="">@else<i aria-hidden="true">{{ $x->initials() }}</i>@endif
            <span><b>{{ $x->name() }}</b>@if ($x->text('sub'))<em>{{ $x->text('sub') }}</em>@endif</span>
        </a>
        <div class="sg-foot">
            @if ($x->text('kind'))<span class="sg-kind">{{ $x->text('kind') }}</span>@endif
            @if ($x->text('place'))<span>{{ $x->text('place') }}</span>@endif
            @if ($x->text('tel'))<a class="ltr" href="tel:{{ preg_replace('/[^\d+]/', '', $x->text('tel')) }}">{{ $x->text('tel') }}</a>@endif
            @include('modules.faces._status')
        </div>
        @if ($stars)<div class="sg-stars" role="img" aria-label="{{ $mark }}">@for ($i = 1; $i <= 5; $i++)<i class="{{ $i <= $stars ? 'on' : '' }}"></i>@endfor<small>{{ trim(str_replace('⭐', '', $mark)) }}</small></div>
        @elseif ($mark)<div class="sg-threat {{ ['مرتفع' => 't3', 'متوسط' => 't2'][$mark] ?? 't1' }}"><i></i><i></i><i></i><small>{{ $x->label('mark') }}: {{ $mark }}</small></div>@endif
        @if ($dl !== null)<div class="fx-due {{ $dl < 0 ? 'late' : ($dl < 60 ? 'soon' : '') }}">{{ $x->label('to') }} <b>{{ $x->left('to') }}</b></div>@endif
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
