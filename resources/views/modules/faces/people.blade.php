{{-- ملفاتُ الأشخاص: الوجهُ أولاً، ثم موقعُه ومديرُه، ثم سنواتُه خطّاً --}}
<div class="fc-people">
@foreach ($xs as $x)
    @php $g = $x->text('grp'); $since = $x->date('since'); $yrs = $since ? $since->diffInYears(now()) : null; $dl = $x->days('to'); @endphp
    <article class="fx {{ 'h-' . $x->tone('grp') }} {{ $x->off() ? 'dim' : '' }}">
        <a class="pp-face" hx-boost="false" href="{{ $x->url() }}" tabindex="-1" aria-hidden="true"><b>{{ $x->initials() }}</b>@if ($g)<em>{{ $g }}</em>@endif</a>
        <div class="pp-id">
            <h3><a hx-boost="false" href="{{ $x->url() }}">{{ $x->name() }}</a></h3>
            @if ($pw = array_filter([$x->text('sub'), $x->text('place')]))<p>{{ implode('، ', $pw) }}</p>@endif
            @include('modules.faces._status')
        </div>
        @if ($yrs !== null)
            <div class="pp-line" title="منذ {{ $since->format('Y-m-d') }}"><span>@for ($i = 0; $i < min(8, max(1, (int) ceil($yrs))); $i++)<i></i>@endfor</span><small>{{ $yrs < 1 ? 'أقل من سنة' : number_format($yrs, $yrs < 3 ? 1 : 0) . ' سنة' }} معنا</small></div>
        @endif
        @if ($x->text('boss'))<div class="pp-boss"><i>{{ $x->initials($x->text('boss')) }}</i><span><small>{{ $x->label('boss') }}</small>{{ $x->text('boss') }}</span></div>@endif
        @if ($x->text('mail'))<a class="pp-mail ltr" href="mailto:{{ $x->text('mail') }}">{{ $x->text('mail') }}</a>@endif
        @if ($dl !== null)<div class="fx-due {{ $dl < 0 ? 'late' : ($dl < 60 ? 'soon' : '') }}">{{ $x->label('to') }} <b>{{ $x->left('to') }}</b></div>@endif
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
