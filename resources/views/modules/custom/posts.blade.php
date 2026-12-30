@use('App\Support\Platform\Modules\FieldMask')
@php
    $pe = hub_social_engagement($row);
    $pNum = fn ($v) => number_format((float) $v, ((float) $v == (int) $v) ? 0 : 1);
    $pMetrics = ['likes' => 'إعجابات', 'comments' => 'تعليقات', 'shares' => 'مشاركات',
                 'saves' => 'حفظ', 'views' => 'مشاهدات', 'reach' => 'وصول', 'clicks' => 'نقرات'];
    $pSeries = [];
    foreach ($pMetrics as $mk => $ml) {
        if (FieldMask::hidden('posts', $mk === 'comments' ? 'comments2' : $mk)) continue;
        $s = hub_metric_series('posts', $row->id, $mk, 90);
        if (count($s) > 1) $pSeries[$ml] = hub_metric_spark($s, 30);
    }
    $pFeed = hub_social_feed_state('posts', $row->id, 'likes');
@endphp
<section class="wq-post2"><h3>أداء المنشور <small>محسوباً لا مُدخَلاً</small></h3>
    <div class="wq-rate"><b>{{ $pe['hidden'] ? FieldMask::TEXT : ($pe['rate'] !== null ? $pe['rate'] . '٪' : '—') }}</b><span>معدّل التفاعل{{ $pe['baseLabel'] ? ' من ' . $pe['baseLabel'] : '' }}</span></div>
    <dl class="wq-facts"><div><dt>تفاعلاً (إعجاب وتعليق ومشاركة وحفظ)</dt><dd class="mono">{{ $pe['hidden'] ? FieldMask::TEXT : $pNum($pe['interactions']) }}</dd></div>
        @if ($pe['base'])<div><dt>قاعدة الحساب: {{ $pe['baseLabel'] }}</dt><dd class="mono">{{ $pNum($pe['base']) }}</dd></div>@endif
        @if ($pe['cpe'] !== null)<div><dt>كلفة التفاعل الواحد</dt><dd class="mono">{{ $pNum($pe['cpe']) }}</dd></div>@endif
        <div class="{{ $pFeed['tone'] === 'bad' ? 'late' : '' }}"><dt>{{ $pFeed['at'] ? 'آخر قياس ' . $pFeed['at']->diffForHumans() : 'لا قياس مسجّل' }}</dt><dd>{{ $pFeed['label'] }}</dd></div></dl>
    @if ($pe['rate'] === null && ! $pe['hidden'])<p class="wq-nil">املأ الوصول أو الظهور أو المشاهدات، أو اربط الحساب بمتابعين، ليُحسب المعدّل. والأرقام تصل آلياً عبر <span class="mono ltr">POST /api/v1/metrics</span> (<a href="{{ route('integrations.guide') }}">دليل الربط</a>).</p>@endif
    @if ($pSeries)<ul class="wq-spk">@foreach ($pSeries as $label => $sp)<li><span>{{ $label }}</span><i aria-hidden="true">@foreach ($sp as $s)<u title="{{ $s['at']->format('Y-m-d') }} — {{ $pNum($s['value']) }}" style="--v:{{ max(8, $s['pct']) }}%"></u>@endforeach</i><b class="mono">{{ $pNum(end($sp)['value']) }}</b></li>@endforeach</ul>@endif
    <p class="wq-nil"><a href="{{ route('social.index') }}">مركز السوشال ميديا</a></p></section>
