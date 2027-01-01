{{-- من الأمر إلى المال بخطوتين. يتوقع $ways من `OrderFlows::of` --}}
@php
    use App\Support\Metrics\DateRange;
    use App\Support\Platform\Counted;
@endphp
@foreach ($ways as $w)<section class="sl-why" aria-labelledby="fl-way-{{ $w['key'] }}"><header><h3 id="fl-way-{{ $w['key'] }}">{{ $w['name'] }}</h3></header>
    @if ($w['state'] !== 'ok')<p class="sl-note bad">غير متاح: {{ $w['reason'] }}.</p>
    @elseif (! $w['orders'] && ! $w['documents'])<p class="sub">لا أمرَ ولا فاتورةَ في آخر سنة.</p>
    @else<dl class="sl-counts">@foreach ($w['steps'] as $s)
        <div><dt>{{ $s['name'] }} <small>@if ($s['half'] === null){{ $s['done'] ? 'تمّت في ' . Counted::of($s['done'], 'case') . ' فقط، فلا تُقال لها مدة' : 'لم تتمّ بعد' }}@else نصفُها في هذه المدة أو قبلها{{ $s['most'] === null ? '' : '، وأربعةُ أخماسها خلال ' . DateRange::daysInWords($s['most']) }}@endif{{ $s['waiting'] ? '. ينتظر ' . Counted::of($s['waiting'], 'case') : '' }}</small></dt><dd>{{ $s['half'] === null ? '—' : DateRange::daysInWords($s['half']) }}</dd></div>@endforeach
        <div><dt>أوامرُ صدرت لها فاتورة <small>من {{ $w['orders'] }}</small></dt><dd>{{ $w['billed'] }}</dd></div>
        <div><dt>فواتيرُ لا أمرَ وراءها في أودو <small>من {{ $w['documents'] }}، ولا تدخل الأيامَ أعلاه</small></dt><dd>{{ $w['unlinked'] }}</dd></div>@if ($w['stray'])
        <div><dt>فواتيرُ أمرُها ليس في ما استُورد <small>حُذف، أو لشركةٍ أخرى</small></dt><dd>{{ $w['stray'] }}</dd></div>@endif</dl>
    <p class="wq-nil">أوامرُ وفواتيرُ ما بين {{ $w['from'] }} و{{ $w['as_of'] }}، بالرابط الذي كتبه أودو على الفاتورة وحدَه. وما لم ينتهِ محسوبٌ بما مضى عليه. ولا يُستورد يومُ التسليم فلا يُقال.@if ($w['key'] === 'buy') ويومُ فاتورة المورّد يومُ قيدها.@endif</p>
    @foreach ($w['notes'] as $n)<p class="sl-note">{{ $n }}</p>@endforeach @endif</section>@endforeach
