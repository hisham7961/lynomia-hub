@use('App\Support\Platform\Modules\FieldMask')
@include('partials.livemon', ['module' => 'websites', 'row' => $row])

{{-- حركة الموقع: خانة GA كانت تُملأ فلا يصل زائرٌ واحد --}}
@php
    $wMetrics = ['visitors' => 'الزوّار', 'sessions' => 'الجلسات', 'pageviews' => 'مشاهدات الصفحات',
                 'conversions' => 'التحويلات', 'bounce' => 'الارتداد ٪', 'signups' => 'التسجيلات'];
    $wHas = [];
    foreach ($wMetrics as $mk => $ml) {
        $s = hub_metric_series('websites', $row->id, $mk, 90);
        if ($s) $wHas[$mk] = ['label' => $ml, 'series' => $s, 'spark' => hub_metric_spark($s, 40),
                              'now' => (float) end($s)['value'],
                              'growth' => hub_metric_growth('websites', $row->id, $mk, 30)];
    }
    $wNum = fn ($v) => number_format((float) $v, ((float) $v == (int) $v) ? 0 : 1);
@endphp
<section class="tc-traffic">
    <h3>حركة الموقع
        @if ($row->ga4_id)<span class="bdg g mono ltr">{{ $row->ga4_id }}</span>@endif
    </h3>

    @if ($wHas)
        @php $wLead = collect($wHas)->first(fn ($w) => count($w['spark']) > 1); @endphp
        @if ($wLead)
            <div class="wave"><span>{{ $wLead['label'] }}، آخر ٩٠ يوماً</span>
                <div role="img" aria-label="منحنى {{ $wLead['label'] }}">@foreach ($wLead['spark'] as $s)<i title="{{ $s['at']->format('Y-m-d') }} — {{ $wNum($s['value']) }}" style="--v:{{ max(6, $s['pct']) }}%"></i>@endforeach</div></div>
        @endif
        <dl>
            @foreach ($wHas as $mk => $w)
                <div><dt>{{ $w['label'] }}</dt><dd>{{ $wNum($w['now']) }}</dd>
                    @if ($w['growth']['delta'] !== null)<small><b class="{{ $w['growth']['delta'] < 0 ? 'txt-bad' : '' }}">{{ $w['growth']['delta'] >= 0 ? '+' : '' }}{{ $wNum($w['growth']['delta']) }}</b> خلال ٣٠ يوماً</small>@endif</div>
            @endforeach
        </dl>
    @else
        {{-- أنبوبُ القياس مقطوعٌ عند أوّله: خانةُ GA وحدَها لا تجلب زائراً --}}
        <p class="tc-none">لا أرقام حركةٍ بعد — حقل «Google Analytics» وحده لا يجلب زائراً، يحتاج من يقرأ GA4 ويدفع الأرقام إلينا.</p>
        <ol class="pipe">
            <li><b>GA4</b><span class="mono ltr">{{ $row->ga4_id ?: FieldMask::text('websites', 'ga4Id', 'G-XXXXXXX') }}</span></li>
            <li><b>n8n: عقدة Google Analytics</b><span>تقرير GA4 يومي</span></li>
            <li><b>n8n: عقدة HTTP Request</b><span class="mono ltr">POST /api/v1/metrics</span><span class="mono ltr">visitors, sessions, pageviews, conversions</span></li>
            <li><b>هذا الموقع</b><span class="mono ltr">record_id = {{ $row->id }}</span></li>
        </ol>
        <p class="sub">التفصيل الكامل في <a href="{{ route('integrations.guide') }}">دليل الربط</a>.</p>
    @endif

    @php
        $wLinks = array_filter([
            'admin_url' => '🛠 لوحة الإدارة', 'staging' => '🧪 نسخة الاختبار', 'git' => '🌿 المستودع',
            'sitemap' => '🗺️ خريطة الموقع', 'gsc' => '🔎 Search Console',
        ], fn ($l, $c) => ! empty($row->{$c}), ARRAY_FILTER_USE_BOTH);
    @endphp
    @if ($wLinks || $row->lighthouse)
        <div class="crow">
            @if ($row->lighthouse)
                <span class="speed {{ $row->lighthouse < 50 ? 't-bad' : ($row->lighthouse < 90 ? 't-wn' : 't-ok') }}" style="--v:{{ (int) $row->lighthouse }}"><b>{{ $row->lighthouse }}/100</b> أداء Lighthouse</span>
            @endif
            @foreach ($wLinks as $col => $label)
                @if (str_starts_with((string) $row->{$col}, 'http'))
                    <a class="btn ghost xs" href="{{ hub_safe_url($row->{$col}) }}" target="_blank" rel="noopener">{{ $label }}</a>
                @else
                    <span class="chip">{{ $label }}: {{ \Illuminate\Support\Str::limit($row->{$col}, 30) }}</span>
                @endif
            @endforeach
        </div>
    @endif
</section>
