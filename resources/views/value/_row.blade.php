{{-- تحسينٌ في القائمة: المتوقَّعُ في عمودٍ والمتحقِّقُ في عمود. يتوقع $i من `WorthBook::all` --}}
<h4 class="dfr-h4"><a href="{{ route('value.show', $i['id']) }}">{{ $i['name'] }}</a>@if ($i['yours']) <span class="bdg wn">ينتظر تصديقَك</span>@endif</h4>
<p class="sub">{{ $i['kind'] }}{{ $i['record'] ? " «{$i['record']}»" : '' }}. {{ $i['said'] }}{{ $i['gauge'] ? " المقياس: {$i['gauge']}." : '' }}</p>
<dl class="sl-counts"><div><dt>المتوقَّع</dt><dd>{{ ! $i['numbers'] ? 'لا يظهر لك' : ($i['expected'] ?? 'لم يُكتب') }}</dd></div>
    <div><dt>المتحقِّق@if ($i['measured'] && ! $i['attested']) <small>قيس: {{ $i['measured'] }}، ولم يُصدَّق</small>@endif</dt><dd>{{ ! $i['numbers'] ? 'لا يظهر لك' : ($i['attested'] ?? 'غير معلوم') }}</dd></div></dl>
