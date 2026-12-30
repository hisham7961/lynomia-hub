{{-- ودجة: دورك الآن. $data = ['rows' => عناصرُ Inbox, 'total', 'late'] --}}
@if ($data)
<div class="card kid turn">
    <h3>📥 دورك الآن
        @if ($data['total'])<span class="bdg {{ $data['late'] ? 'bad' : 'wn' }}">{{ $data['total'] }}</span>@endif
        <a class="btn ghost xs msauto" href="{{ route('portal.me') }}">افتح بوابتي</a></h3>
    @forelse ($data['rows'] as $it)
        <div class="turn-row {{ $it['bucket'] === 0 ? 'late' : '' }}">
            <span class="turn-ico" title="{{ $it['label'] }}">{{ $it['icon'] }}</span>
            <div class="turn-body">
                <a href="{{ $it['url'] }}">{{ \Illuminate\Support\Str::limit($it['title'], 78) }}</a>
                <div class="sub">{{ $it['label'] }} · {{ $it['why'] }}</div>
            </div>
            @if ($it['days'] !== null)
                <span class="turn-when">{{ $it['days'] < 0 ? 'متأخر ' . abs($it['days']) . ' يوماً' : ($it['days'] === 0 ? 'اليوم' : 'بعد ' . $it['days'] . ' يوماً') }}</span>
            @endif
            @if ($it['act'])
                <div class="turn-act">
                    <form method="POST" action="{{ $it['act']['ok'] }}" data-confirm="اعتماد «{{ $it['title'] }}»؟">@csrf<input type="hidden" name="seen" value="{{ $it['act']['seen'] ?? '' }}"><input type="hidden" name="seen_digest" value="{{ $it['act']['digest'] ?? '' }}"><button class="btn ok xs">اعتماد</button></form>
                    <form method="POST" action="{{ $it['act']['no'] }}" data-confirm="رفض «{{ $it['title'] }}»؟">@csrf<input type="hidden" name="seen" value="{{ $it['act']['seen'] ?? '' }}"><input type="hidden" name="seen_digest" value="{{ $it['act']['digest'] ?? '' }}"><button class="btn ghost xs">رفض</button></form>
                </div>
            @endif
        </div>
    @empty
        @include('partials.empty', ['art' => 'clear', 'text' => 'لا شيء ينتظرك — لا موافقةَ معلّقة ولا التزامٌ متأخر.'])
    @endforelse
</div>
@endif
