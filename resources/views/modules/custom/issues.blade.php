{{-- درجة المخاطرة على السجل — يتوقع $row. تظهر للخطر المُقيَّم باحتمالٍ وأثر --}}
@use('App\Support\Platform\Modules\FieldMask')
@php $rs = hub_risk_score($row->likelihood ?? null, $row->severity ?? null); $rsBlind = FieldMask::hidden('issues', ['likelihood', 'severity']); @endphp
@if ($rs || (string) ($row->kind ?? '') === 'خطر')
    <section class="pe-risk">
        <h3>تقييم المخاطرة</h3>
        @if ($rs)
            {{-- سلّمُ ١٦ درجة: أين يقع هذا الخطر منه --}}
            <div class="scale" role="img" aria-label="الدرجة {{ $rs['score'] }} من ١٦">@for ($s = 1; $s <= 16; $s++)<i class="{{ $s > $rs['score'] ? '' : ($rs['score'] >= 12 ? 'hi' : ($rs['score'] >= 6 ? 'md' : 'lo')) }}"></i>@endfor</div>
            <dl><div><dt>الدرجة (احتمال × أثر)</dt><dd><span class="bdg {{ $rs['tone'] }}">{{ $rs['score'] }}/١٦ — {{ $rs['band'] }}</span></dd></div>
                <div><dt>الاحتمال</dt><dd>{{ $row->likelihood }} <small>({{ $rs['l'] }}/٤)</small></dd></div>
                <div><dt>الأثر</dt><dd>{{ $row->severity }} <small>({{ $rs['s'] }}/٤)</small></dd></div></dl>
        @else
            <div class="sub">{{ $rsBlind ? 'درجة المخاطرة ' . FieldMask::TEXT . '.' : 'سجّل «احتمال الوقوع» و«الخطورة» لتُحتسب درجة المخاطرة — الأثر وحده لا يصنع تقييماً.' }}</div>
        @endif
    </section>
@endif
@include('compliance._proof')
