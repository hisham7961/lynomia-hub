{{-- ملف الكيان: ما يجب أن يكون موجوداً، وما ينقص، وما على وشك الانتهاء.
     يتوقع: $module $row (السجل). يُعرض فقط لوحدةٍ لها قائمة وثائق معلنة. --}}
@php
    $doc = hub_dossier($module, $row->id);
    $docTitle = ['companies' => 'ملف الشركة', 'projects' => 'ملف المشروع', 'brands' => 'ملف العلامة',
                 'services' => 'ملف الخدمة', 'competitors' => 'ملف المنافس', 'clients' => 'ملف العميل',
                 'suppliers' => 'ملف المورّد', 'hr' => 'ملف الموظف', 'apps' => 'ملف التطبيق',
                 'contracts' => 'ملف العقد', 'assets' => 'ملف الأصل', 'websites' => 'ملف الموقع'][$module] ?? 'ملف السجل';
@endphp
@if ($doc['rows'])
<section class="wq-doss" id="dossier">
    <header class="wq-h"><h3>{{ $docTitle }}</h3>
        <p>{{ $doc['pct'] }}٪ من الإلزامية @if ($doc['requiredMissing'])<b class="late">{{ $doc['requiredMissing'] }} إلزامية ناقصة</b>@endif @if ($doc['expired'])<b class="late">{{ $doc['expired'] }} منتهية</b>@endif @if ($doc['expiring'])<b class="soon">{{ $doc['expiring'] }} تنتهي قريباً</b>@endif</p></header>
    {{-- الرفّ: لكلِّ وثيقةٍ متعارفٍ عليها موضعُها — مملوءٌ أو فارغٌ ينتظرها --}}
    <ul class="wq-shelf">
        @foreach ($doc['rows'] as $d)
            @php $late = $d['expires'] && $d['days'] < 0; $soon = $d['expires'] && ! $late && $d['tone'] !== 'ok'; @endphp
            <li class="{{ $d['n'] ? ($late ? 'has late' : ($soon ? 'has soon' : 'has')) : ($d['req'] ? 'need' : '') }}">
                <span class="wq-leaf" aria-hidden="true">{{ $d['n'] > 1 ? $d['n'] : ($d['n'] ? '✓' : '') }}</span>
                <b>{{ $d['label'] }}</b>
                <p>{{ $d['state'] }}@if ($d['req'])، إلزامية @endif @if ($d['multi'])، تُقبل نسخ متعددة @endif</p>
                @if (! empty($d['sec']))<p class="sec" title="بياناتٌ شخصيّة أو ماليّة — يُنصَح بضبطِ وصولٍ صريح">نوعٌ حسّاس</p>@endif
                @if ($d['expires'])<p class="{{ $late ? 'late' : ($soon ? 'soon' : '') }}">{{ $late ? 'انتهت منذ ' . abs($d['days']) . ' يوماً' : 'تنتهي بعد ' . $d['days'] . ' يوماً' }} <bdi class="mono">{{ $d['expires']->toDateString() }}</bdi></p>
                @elseif ($d['expiry'])<p class="soon" title="سجّل تاريخ انتهائها">بلا تاريخ انتهاء</p>@endif
                @if ($d['hint'])<p class="hint">{{ $d['hint'] }}</p>@endif
                <div>@foreach (array_slice($d['files'], 0, 3) as $f)<a href="{{ route('att.dl', $f->id) }}" title="تنزيل {{ $f->original_name }}">{{ $f->doc_no ?: \Illuminate\Support\Str::limit($f->original_name, 16) }}</a>@endforeach
                    <a class="add" href="#attachments" data-set-value="#att-kind" data-value="{{ $d['key'] }}">{{ $d['n'] ? '＋ نسخة' : '＋ ارفع' }}</a></div>
            </li>
        @endforeach
    </ul>
    <p class="wq-nil">الاكتمال على {{ $doc['need'] }} وثيقة إلزامية وحدها، وما له تاريخ انتهاء يصل <a href="{{ route('alerts') }}">«ينتهي قريباً»</a>.
        @if ($doc['extra']) و{{ $doc['extra'] }} ملفاً مرفوعاً بلا نوعٍ معلن في <a href="#attachments">المرفقات</a>.@endif</p>
</section>
@endif
