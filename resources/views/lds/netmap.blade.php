{{-- LDS · شبكةُ التكاملات من `Integrations::installed()` نفسِها: الخطُّ لونُه الصحّةُ المقيسة، واتجاهُه اتجاهُ البيانات،
     والنبضةُ لا تسير إلا على خطٍّ متّصل. $installed --}}
@php $nmIn = collect($installed)->whereIn('dir', ['in', 'both']); $nmOut = collect($installed)->where('dir', 'out'); @endphp
<div class="netmap">
    <svg aria-hidden="true"></svg>
    @foreach (['in' => $nmIn, 'mid' => null, 'out' => $nmOut] as $nmSide => $nmItems)
        @if ($nmSide === 'mid')<div class="nethub">{{ setting('app.name', 'Lynomia Hub') }}</div>@continue @endif
        <div class="netcol {{ $nmSide }}">
            @foreach ($nmItems as $i)
                @php $nmT = \App\Support\Ops\Integrations::HEALTH_TONE[$i['health'] ?? ''] ?? 'g'; @endphp
                <a class="netnode {{ 'nt-' . ($nmT) }}" data-tone="{{ $nmT }}" data-dir="{{ $i['dir'] }}" href="{{ route($i['route']) }}">
                    <span class="i" aria-hidden="true">{{ $i['icon'] }}</span>
                    <span><b>{{ \Illuminate\Support\Str::before($i['name'], ' —') }}</b><small>{{ \App\Support\Ops\Integrations::HEALTH_LABELS[$i['health'] ?? ''] ?? 'لم يُقَس بعد' }} · {{ $i['state'] }}</small></span>
                </a>
            @endforeach
        </div>
    @endforeach
</div>
