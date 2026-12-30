{{-- ودجة: بطاقات العدّ العلوية — لكل وحدة لون هوية واتجاه أسبوعي --}}
@if (! empty($data))
    <div class="cards">
        @foreach ($data as $c)
            @php ['icon' => $ico, 'color' => $clr] = hub_mod_look($c['key']); @endphp
            <a class="stat" style="--st:{{ $clr }}" href="{{ route('m.index', $c['key']) }}">
                <span class="stico">{{ $ico }}</span>
                <b>{{ number_format($c['count']) }}</b><span>{{ $c['label'] }}</span>
                @if (($c['trend'] ?? null) !== null)
                    <span class="trend {{ $c['trend'] > 0 ? 'up' : ($c['trend'] < 0 ? 'dn' : '') }}">
                        {{ $c['trend'] > 0 ? '↑' : ($c['trend'] < 0 ? '↓' : '=') }} {{ abs($c['trend']) }}٪ عن الأسبوع الماضي
                    </span>
                @elseif (($c['fresh'] ?? 0) > 0)
                    <span class="trend up">+{{ number_format($c['fresh']) }} هذا الأسبوع</span>
                @endif
            </a>
        @endforeach
    </div>
@endif
