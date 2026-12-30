@php $H = \App\Support\Ops\Health::class;
    $wlIc = ['db' => '🗄️', 'cache' => '⚡', 'storage' => '💽', 'migrations' => '🛢️', 'config' => '⚙️', 'scheduler' => '⏰', 'outbox' => '📨', 'webhooks' => '🪝', 'integrations' => '🔌', 'errors' => '🐞', 'security' => '🛡️', 'system' => '🖥️'];
    $wlRank = [$H::HEALTHY => 0, $H::UNKNOWN => 1, $H::MAINTENANCE => 2, $H::DEGRADED => 3, $H::UNAVAILABLE => 4]; @endphp
{{-- جدارُ الشاشات: خدمةٌ في كلِّ شاشة، والمتعطّلُ أوّلاً وأكبر --}}
<div class="tc-wall {{ 't-' . $H::TONE[$health['status']] }}" id="health">
    <header><h3>صحّة المنصة</h3><span class="tc-lamp">{{ $H::LABELS[$health['status']] }}</span>
        <small>حياة <span class="mono ltr">/healthz?probe=live</span> جاهزية <span class="mono ltr">/healthz?probe=ready</span> التفاصيل <a href="{{ route('ops.health') }}" class="mono ltr">/admin/ops/health</a></small></header>
    <ul>
        @foreach (collect($health['components'])->sortByDesc(fn ($c) => $wlRank[$c['status']] ?? 1) as $key => $c)
            <li class="{{ 't-' . $c['tone'] }} {{ ($wlRank[$c['status']] ?? 0) >= 3 ? 'big' : '' }}" title="{{ $key }}"><i aria-hidden="true">{{ $wlIc[$key] ?? '•' }}</i><b>{{ $c['label'] }}</b><span class="tc-lamp">{{ $H::LABELS[$c['status']] }}</span><small>{{ $c['why'] }}</small></li>
        @endforeach
    </ul>
    <details>
        <summary>خريطة الاعتماديات: أيُّ قدرةٍ تتأثّر بأيّ مكوّن</summary>
        <ul class="tc-chain">
            @foreach ($deps as $cap => $needs)
                @php $worst = collect($needs)->map(fn ($n) => $health['components'][$n]['status'] ?? $H::UNKNOWN)->sortByDesc(fn ($s) => $wlRank[$s])->first(); @endphp
                <li class="{{ 't-' . $H::TONE[$worst] }}"><b>{{ $cap }}</b><span>@foreach ($needs as $n)<em class="{{ 't-' . $H::TONE[$health['components'][$n]['status'] ?? $H::UNKNOWN] }}">{{ $health['components'][$n]['label'] ?? $n }}</em>@endforeach</span><span class="tc-lamp">{{ $H::LABELS[$worst] }}</span></li>
            @endforeach
        </ul>
    </details>
</div>
