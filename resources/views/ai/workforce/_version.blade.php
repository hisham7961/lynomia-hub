{{-- شروطُ نسخةٍ كما تُقرأ. المتغيّر: $v (Board::terms) --}}
<dl class="wf-terms">
    <div><dt>الشخص المسؤول</dt><dd>{{ $v['responsible']['name'] }}</dd></div>
    <div><dt>ما يقرؤه</dt><dd>{{ implode('، ', array_column($v['skills'], 'label')) }}</dd></div>
    <div><dt>مستوى الاستقلالية</dt><dd>{{ $v['level'] }}. {{ $v['level_label'] }}@if ($v['cadence_label']) ({{ $v['cadence_label'] }})@endif</dd></div>
    <div><dt>سقف الكلفة</dt><dd>الجولة {{ \App\Support\Ai\Workforce\Money::say($v['run_cap']) }}، الشهر {{ \App\Support\Ai\Workforce\Money::say($v['month_cap']) }}</dd></div>
    @if ($v['instructions'])<div><dt>توجيهات</dt><dd>{{ $v['instructions'] }}</dd></div>@endif
    <div><dt>كتبها</dt><dd>{{ $v['written_by'] ?? '—' }}@if ($v['decided_by'])، واعتمدها {{ $v['decided_by'] }}@endif</dd></div>
</dl>
