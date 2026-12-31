@use('App\Support\Platform\Modules\FieldMask')
{{--
    تحليلُ صنف العهدة — الحقائقُ الحتميّةُ أوّلاً (بنطاق القارئ وحقوله · CustodyFacts)،
    ثم تحليلُ الذكاء (CustodyInsights) لمن يرى الصنفَ كلَّه، موسوماً بأنّه مولَّدٌ آليّاً مع وقته ونموذجه.
    لا معالجَ مضمَّناً ولا سكربت: نموذجُ POST عاديّ (CSP).
--}}
@php
    $f = $facts;
    $pct = fn ($n, $d) => $d > 0 ? round($n * 100 / $d) : 0;
    $live = $f['active'] ?? $f['total'];   // حالاتٌ محجوبة: النسبةُ من الصنف كلِّه
    $gone = array_keys(array_filter(['الحالة' => ! $f['can']['status'], 'الحائز' => ! $f['can']['holder'], 'المحطة' => ! $f['can']['station'],
        'تاريخ الشراء' => ! $f['can']['buy'], 'الضمان' => ! $f['can']['warranty']]));
@endphp
<section class="wq-lab2" aria-labelledby="ci-h">
    <h3 id="ci-h">تحليل الذكاء الاصطناعي — {{ $cat['name'] }}</h3>
    <p class="wq-nil">الحقائق محسوبةٌ مباشرةً من السجلّ، بلا ذكاء.</p>
    <dl class="wq-gauge">
        <div><dt>في الصنف</dt><dd>{{ number_format($f['total']) }}</dd></div>
        @if ($f['active'] !== null)<div><dt>في الخدمة</dt><dd>{{ number_format($f['active']) }}</dd></div>@endif
        @isset($f['holders'])<div><dt>بيد موظفين</dt><dd>{{ number_format($f['holders']['held']) }}</dd></div><div><dt>بلا حائز</dt><dd>{{ number_format($f['holders']['unheld']) }}</dd></div>@endisset
        @isset($f['repair'])<div class="{{ $f['repair']['n'] ? 'soon' : '' }}"><dt>في الإصلاح أو معطوبة</dt><dd>{{ number_format($f['repair']['n']) }}</dd></div>@endisset
        @isset($f['warranty'])<div class="{{ $f['warranty']['expiring'] ? 'soon' : '' }}"><dt>ضمانٌ ينتهي خلال {{ $f['warranty']['days'] }} يوماً</dt><dd>{{ number_format($f['warranty']['expiring']) }}</dd></div><div><dt>ضمانٌ منتهٍ</dt><dd>{{ number_format($f['warranty']['expired']) }}</dd></div>@endisset
    </dl>
    @if ($gone)<p class="wq-nil">لا يشمل المحجوبَ عن دورك: {{ implode('، ', $gone) }}.</p>@endif
    @if ($f['truncated'])<p class="wq-nil">حُسبت الحقائقُ على أوّل {{ number_format(\App\Support\Assets\CustodyFacts::ROW_CAP) }} عهدةٍ بالكود.</p>@endif
    <div class="wq-facets">
        @isset($f['status'])<div><h4>حسب الحالة</h4><ul>@foreach ($f['status'] as $s => $n)<li><span>{{ $s }}</span><b>{{ number_format($n) }}</b></li>@endforeach</ul></div>@endisset
        @if (! empty($f['holders']['top']))<div><h4>أكثر الحائزين عهداً</h4><ul>@foreach ($f['holders']['top'] as $h)<li><span>{{ $h['name'] }}</span><b>{{ $h['n'] }}</b><small>{{ $pct($h['n'], $live) }}٪</small></li>@endforeach</ul></div>@endif
        @if (! empty($f['stations']['top']))<div><h4>حسب المحطة</h4><ul>@foreach ($f['stations']['top'] as $s)<li><span>{{ $s['name'] }}</span><b>{{ $s['n'] }}</b></li>@endforeach<li><span>بلا محطة</span><b>{{ $f['stations']['none'] }}</b></li></ul></div>@endif
        @if (! empty($f['projects']['top']))<div><h4>حسب المشروع</h4><ul>@foreach ($f['projects']['top'] as $p)<li><span>{{ $p['name'] }}</span><b>{{ $p['n'] }}</b></li>@endforeach<li><span>بلا مشروع</span><b>{{ $f['projects']['none'] }}</b></li></ul></div>@endif
        @isset($f['age'])<div><h4>العمر من الشراء</h4><ul>@foreach ($f['age']['buckets'] as $b => $n)<li><span>{{ $b }}</span><b>{{ $n }}</b></li>@endforeach @if ($f['age']['oldest'])<li><span>الأقدم</span><b class="mono">{{ $f['age']['oldest'] }}</b></li>@endif</ul></div>@endisset
        <div><h4>المواصفات الناقصة</h4><ul><li><span>بلا أيِّ مواصفات</span><b>{{ $f['specs']['empty'] }}</b></li>@foreach (array_slice($f['specs']['missing'], 0, 6, true) as $l => $n)<li><span>{{ $l }}</span><b>{{ $n }}</b></li>@endforeach</ul></div>
        @if (! empty($f['warranty']['items']))<div><h4>ضمانٌ يوشك أن ينتهي</h4><ul>@foreach ($f['warranty']['items'] as $i)<li><span><a class="mono" href="{{ route('m.show', ['assets', $i['id']]) }}">{{ $i['code'] }}</a> {{ $i['name'] }}</span><b class="mono">{{ $i['note'] }}</b></li>@endforeach</ul></div>@endif
        @if (! empty($f['repair']['items']))<div><h4>في الإصلاح أو معطوبة</h4><ul>@foreach ($f['repair']['items'] as $i)<li><span><a class="mono" href="{{ route('m.show', ['assets', $i['id']]) }}">{{ $i['code'] }}</a> {{ $i['name'] }}</span><small>{{ $i['note'] }}</small></li>@endforeach</ul></div>@endif
        @if (! empty($f['moves']))<div><h4>آخر الحركات</h4><ul>@foreach ($f['moves'] as $m)<li><span>{{ $m['action'] }} <a class="mono" href="{{ route('m.show', ['assets', $m['assetId']]) }}">{{ $m['asset'] }}</a> {{ $m['who'] }}</span><small class="mono">{{ $m['at'] }}</small></li>@endforeach</ul></div>@endif
    </div>
    <div class="wq-ai">
    @if (! $insight['show'])
        @if ($insight['note'])<p class="wq-nil">{{ $insight['note'] }}</p>@endif
    @else
        <div class="wq-do">
            <h4>التحليل الآلي</h4>
            <span class="bdg">مولَّدٌ بالذكاء الاصطناعي — راجِعه قبل القرار</span>
            @if ($insight['at'])
                <span class="sub">آخر تحديث: <span class="mono">{{ $insight['at'] }}</span>@if ($insight['model']) · النموذج: <span class="mono" dir="ltr">{{ $insight['model'] }}</span>@endif</span>
            @endif
            <div class="spacer"></div>
            @if ($insight['canRefresh'] && in_array($insight['state'], ['ok', 'failed', 'empty'], true))
                <form method="POST" action="{{ route('custody.insight', $code) }}">
                    @csrf
                    <button class="btn ghost sm">تحديث التحليل</button>
                </form>
            @endif
        </div>

        @if ($insight['state'] === 'off')
            <p class="wq-nil">التحليلُ الآليّ مطفأ — {{ $insight['why'] }}</p>
        @elseif ($insight['state'] === 'unconfigured')
            <p class="wq-nil">غيرُ مهيّأ: {{ $insight['why'] }}</p>
        @elseif ($insight['state'] === 'empty')
            <p class="wq-nil">لم يُولَّد تحليلٌ لهذا الصنف بعد — يُولَّد في الدورة اليوميّة أو بزرّ «تحديث التحليل».</p>
        @endif
        @if ($insight['failedAt'])
            <p class="flash bad">فشلت آخرُ محاولةٍ ({{ $insight['failedAt'] }}): {{ $insight['error'] }}@if ($insight['analysis']) — المعروضُ التحليلُ السابق.@endif</p>
        @endif

        @if ($insight['analysis'])
            @php $an = $insight['analysis']; @endphp
            <p><b>الحالة العامة:</b> {{ $an['summary'] }}</p>
            @foreach (['risks' => 'المخاطر', 'recommendations' => 'توصيات', 'data_gaps' => 'ملاحظات عن البيانات الناقصة'] as $k => $label)
                @if (! empty($an[$k]))
                    <b>{{ $label }}</b>
                    <ul>
                        @foreach ($an[$k] as $line)<li>{{ $line }}</li>@endforeach
                    </ul>
                @endif
            @endforeach
            @foreach ((array) ($an['notes'] ?? []) as $note)<div class="sub"><span class="bdg wn">تنبيه من Hub</span> {{ $note }}</div>@endforeach
        @endif
    @endif
    </div>
</section>
