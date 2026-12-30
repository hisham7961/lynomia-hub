@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'مركز السوشال ميديا')
@section('content')
@php
    $k = $st['kpi'];
    $num = fn ($v) => $v === null ? FieldMask::TEXT : number_format((float) $v, ((float) $v == (int) $v) ? 0 : 1);
    $see = $st['seen'];
    $rated = $see['inter'] && $see['pub'];
    // لم يظهر من التفاعل شيء: أمحجوبٌ أم لا يوجد؟
    $veil = $see['inter'] ? 'حالة المنشورات محجوبة عن دورك.' : 'أرقام التفاعل محجوبة عن دورك.';
    $ico = ['Instagram' => '📸', 'TikTok' => '🎵', 'X (Twitter)' => '𝕏', 'Snapchat' => '👻', 'YouTube' => '▶️',
            'Facebook' => '👍', 'LinkedIn' => '💼', 'Telegram' => '✈️', 'قناة WhatsApp' => '💬'];
@endphp
<div class="tk-top"><h2>مركز السوشال ميديا</h2><p>آخر {{ $days }} يوماً، والتفاعل محسوبٌ لا مُدخَل</p>
    <form class="filters" method="GET">
            <label class="vh" for="fd">المدى</label>
            <select class="inp" id="fd" name="d" data-submit-on-change>
                @foreach ([7 => 'أسبوع', 30 => 'شهر', 90 => '٣ أشهر', 365 => 'سنة'] as $dv => $dl)
                    <option value="{{ $dv }}" @selected($days === $dv)>{{ $dl }}</option>
                @endforeach
            </select>
        </form>
    <a class="btn ghost sm" href="{{ route('m.index', 'social') }}">الحسابات ←</a>
    <a class="btn ghost sm" href="{{ route('m.index', 'posts') }}">المنشورات ←</a>
</div>

<div class="so-crowd">
    <div><b>{{ $num($k['followers']) }}</b><span>إجمالي المتابعين · {{ $k['accounts'] }} حساباً</span></div>
    @if ($see['followers'])<p class="{{ $k['delta'] < 0 ? 'down' : '' }}"><b>{{ $k['delta'] >= 0 ? '↗ +' : '↘ ' }}{{ $num($k['delta']) }}</b> نمو {{ $days }} يوماً{{ $k['pct'] !== null ? ' · ' . ($k['pct'] >= 0 ? '+' : '') . $k['pct'] . '٪' : '' }}</p>@endif
    <dl>
        <div><dt>متوسط معدّل التفاعل</dt><dd>{{ $rated ? ($k['rate'] !== null ? $k['rate'] . '٪' : '—') : FieldMask::TEXT }}</dd></div>
        <div><dt>منشوراً خلال المدة</dt><dd>{{ $k['posts'] ?? FieldMask::TEXT }}</dd></div>
        <div><dt>وصول</dt><dd>{{ $num($k['reach']) }}</dd></div>
        @if ($k['spend'] > 0)<div><dt>إنفاق إعلاني مسجَّل</dt><dd>{{ $num($k['spend']) }}</dd></div>@endif
        @if ($k['unlinked'] || $k['stalled'])<div><dt>حساباً بلا تغذيةٍ آلية حيّة</dt><dd>{{ $k['unlinked'] + $k['stalled'] }}</dd></div>@endif
    </dl>
</div>

{{-- ═══ الحسابات: لكلِّ حسابٍ منحناه — المتابعون من آخر نقطةٍ في السلسلة لا من حقلٍ يُدهس ═══ --}}
<div class="so-acc">
@forelse ($st['accounts'] as $a)
    <article class="{{ 'h-' . (\App\Support\Platform\Modules\Face::hue($a['platform'])) }}">
        <h3><i aria-hidden="true">{{ $ico[$a['platform']] ?? '🌐' }}</i><a href="{{ route('m.show', ['social', $a['id']]) }}">{{ $a['handle'] }}</a><small>{{ FieldMask::text('social', 'platform', $a['platform']) }}@if ($see['link'] && $see['pub']) · {{ $a['published'] }} منشوراً@endif</small></h3>
        <p class="so-n"><b>{{ $num($a['followers']) }}</b> <span>المتابعون</span>
            @if (! $see['followers'])
            @elseif ($a['growth']['delta'] === null)<em>لا سلسلة بعد</em>
            @else<em class="{{ $a['growth']['tone'] }}">{{ $a['growth']['delta'] >= 0 ? '↗ +' : '↘ ' }}{{ $num($a['growth']['delta']) }} @if ($a['growth']['pct'] !== null)({{ $a['growth']['pct'] }}٪)@endif</em>@endif</p>
        @if (! $see['followers'])
        @elseif (count($a['spark']) > 1)
            <div class="so-hill">@foreach ($a['spark'] as $s)<i title="{{ $s['at']->format('Y-m-d') }} — {{ $num($s['value']) }}" style="--v:{{ max(8, $s['pct']) }}%"></i>@endforeach</div>
        @else
            <div class="so-hill none"><span>نقطة واحدة</span></div>
        @endif
        <dl>
            <div><dt>نحو الهدف</dt><dd>@if (! $see['goal']){{ FieldMask::TEXT }}@elseif ($a['goal'] > 0){{ min(100, (int) round($a['followers'] * 100 / $a['goal'])) }}٪ من {{ $num($a['goal']) }}@else بلا هدف @endif</dd></div>
            <div><dt>التفاعل</dt><dd>{{ $see['inter'] && $see['link'] ? ($a['rate'] !== null ? $a['rate'] . '٪' : '—') : FieldMask::TEXT }}</dd></div>
            <div><dt>التغذية الآلية</dt><dd><span class="bdg {{ $a['feed']['tone'] }}">{{ $a['feed']['label'] }}</span> <small>{{ $a['feed']['at'] ? 'آخر قياس ' . $a['feed']['at']->diffForHumans() : 'لا قياس' }}</small></dd></div>
        </dl>
    </article>
@empty
    @include('partials.empty', ['icon' => '📣', 'text' => 'لا حسابات بعد', 'cta' => route('m.create', 'social'), 'ctaLabel' => 'أضف أول حساب'])
@endforelse
</div>

@if ($k['unlinked'] || $k['stalled'])
    <div class="so-feed">
        <p>🔌 @if ($k['unlinked'])<b>{{ $k['unlinked'] }}</b> حساباً بلا أي قياسٍ مسجَّل. @endif @if ($k['stalled'])<b>{{ $k['stalled'] }}</b> حساباً كان آلياً وتوقّف مصدره.@endif</p>
        @if (hub_can(auth()->user(), 'social', 'e'))
            <form method="POST" action="{{ route('social.snapshot') }}"
                  data-confirm="تسجيل القيم الحالية كنقطة قياس الآن؟">
                @csrf<button class="btn p sm">📸 التقط لقطةً الآن</button>
            </form>
        @endif
        <details class="tk-more"><summary>كيف تصير آلية؟</summary>
            <p><b>الربط الآلي:</b> دع n8n (أو أي مصدر) يدفع الأرقام إلى <span class="mono ltr">POST /api/v1/metrics</span>؛ التفصيل في <a href="{{ route('integrations.guide') }}">دليل الربط</a>.</p>
            <p><b>لقطة الآن:</b> سجّل القيم الحالية نقطةً في السلسلة لتبدأ الذاكرة فوراً، وبعدها كل حفظٍ عادي يضيف نقطته تلقائياً.</p></details>
    </div>
@endif

@if ($canPosts)
<div class="so-posts">
    <section>
        <h3>أعلى المنشورات تفاعلاً</h3>
        @if (count($st['top']))
            <ol class="so-top">
                @foreach ($st['top'] as $p)
                    <li><a href="{{ route('m.show', ['posts', $p['id']]) }}">{{ \Illuminate\Support\Str::limit($p['title'], 60) }}</a>
                        <small>{{ $p['type'] ?: FieldMask::text('posts', 'type', '—') }}{{ $p['account'] ? ' · ' . $p['account'] : '' }}{{ $p['pub_at'] ? ' · ' . $p['pub_at']->format('Y-m-d') : '' }}</small>
                        <b>{{ $num($p['interactions']) }}</b><em>{{ $p['rate'] !== null ? $p['rate'] . '٪' : '—' }}</em></li>
                @endforeach
            </ol>
        @else
            <p class="tk-hint">{{ $rated ? 'لا منشورات منشورة بعد.' : $veil }}</p>
        @endif
    </section>
    <section>
        <h3>أداء أنواع المحتوى</h3>
        @if (count($st['byType']))
            @php $tyMax = max(0.01, (float) collect($st['byType'])->max('rate')); @endphp
            <ul class="so-type">
                @foreach ($st['byType'] as $t)
                    <li style="--w:{{ round((float) $t['rate'] / $tyMax * 100) }}%"><span>{{ $t['type'] }}</span><b>{{ $t['rate'] !== null ? round($t['rate'], 2) . '٪' : '—' }}</b><small>{{ $t['n'] }} منشوراً · {{ $num($t['inter']) }} تفاعلاً</small></li>
                @endforeach
            </ul>
        @else
            <p class="tk-hint">{{ $rated && $see['type'] ? 'لا بيانات كافية.' : 'محجوب عن دورك.' }}</p>
        @endif
        <h3>أفضل وقت للنشر</h3>
        @if (count($st['byHour']))
            {{-- يومٌ من ٢٤ ساعة: الساعةُ التي نشرتَ فيها تعلو بقدر تفاعلها --}}
            @php $hrs = collect($st['byHour'])->keyBy('hour'); $hMax = max(1, (float) $hrs->max('inter')); @endphp
            <div class="so-day" aria-hidden="true">@for ($x = 0; $x < 24; $x++)<i class="{{ isset($hrs[$x]) ? 'on' : '' }}" style="--v:{{ isset($hrs[$x]) ? max(14, round($hrs[$x]['inter'] / $hMax * 100)) : 6 }}%"></i>@endfor</div>
            <ul class="so-hr">@foreach ($st['byHour'] as $h)<li>الساعة {{ sprintf('%02d:00', $h['hour']) }} <b>{{ $num($h['inter']) }}</b><small>متوسط التفاعل، {{ $h['n'] }} منشوراً</small></li>@endforeach</ul>
        @else
            <p class="tk-hint">{{ $rated && $see['pubAt'] ? 'لا منشورات بتواريخ نشرٍ مسجّلة.' : 'محجوب عن دورك.' }}</p>
        @endif
    </section>
</div>
@endif
@endsection
