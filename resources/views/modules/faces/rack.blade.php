{{-- خزانةُ الأجهزة: كلُّ وحدةٍ في موضعها، ضوؤها حالتُها --}}
<div class="fc-rack">
@foreach ($xs as $x)
    @php $dl = $x->days('to'); $ld = $x->date('last'); $host = $x->raw('host'); $isUrl = is_string($host) && preg_match('#^https?://#', $host); @endphp
    <article class="fx {{ 'h-' . $x->hue() }} {{ $x->hue() === 'teal' ? 'live' : '' }}">
        <span class="rk-ear" aria-hidden="true"></span>
        <span class="rk-led" title="{{ $x->status() }}"><i></i></span>
        <div class="rk-id"><h3><a hx-boost="false" href="{{ $x->url() }}">{{ $x->name() }}</a></h3>
            <p>@if ($isUrl)<a class="ltr" href="{{ hub_safe_url($host) }}" target="_blank" rel="noopener">{{ \Illuminate\Support\Str::limit(preg_replace('#^https?://#', '', $host), 40) }}</a>@else<bdi>{{ $x->text('host') ?? '—' }}</bdi>@endif</p></div>
        <div class="rk-spec">
            @foreach (['a' => 'نواة', 'b' => 'GB ذاكرة', 'c' => 'GB قرص'] as $r => $u)@if ($x->text($r))<span><b>{{ $x->text($r) }}</b>{{ $u }}</span>@endif @endforeach
            @foreach (['by', 'ref'] as $r)@if ($x->text($r))<span class="w"><small>{{ $x->label($r) }}</small>{{ $x->text($r) }}</span>@endif @endforeach
        </div>
        <span class="rk-vent" aria-hidden="true"></span>
        <div class="rk-end">@include('modules.faces._status')
            @if ($dl !== null)<span class="fx-due {{ $dl < 0 ? 'late' : ($dl < 45 ? 'soon' : '') }}">{{ $x->label('to') }} <b>{{ $x->left('to') }}</b></span>@endif
            @if ($ld)<span class="fx-due">{{ $x->label('last') }} <b>{{ $ld->diffForHumans() }}</b></span>@endif</div>
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
