{{-- حقيقةٌ واحدة: ما هي، ودرجتُها، ومن أيِّ يوم، ومصدرُها. $f، $src من `FactSource::said`، $to رابطُ الكتابة أو null --}}
@php
    use App\Models\LegalEntityFact;
    use App\Support\Law\Facts\{FactKey, FactShape};
    $fv = $f->said(); $fd = FactShape::details($f->fact_key, $fv); $fh = FactShape::headline($f->fact_key, $fv);
    $tail = array_filter([$src['hidden'] ? 'مصدرُه سجلٌّ لا يظهر لحسابك' : null, $src['url'] ? new \Illuminate\Support\HtmlString('<a href="' . e($src['url']) . '">' . e($src['label']) . '</a>') : null, $src['note']])
        ?: ((FactKey::KEYS[$f->fact_key]['by'] ?? '') === FactKey::WORD ? [] : ['بلا مصدر']);
@endphp
<li class="lw-f"><div>@if (! $f->isReadable())<b>لا تُقرأ قيمتُه بمفتاح التطبيق القائم</b>@elseif ($to)<a href="{{ $to }}"><bdi>{{ $fh }}</bdi></a>@else<b><bdi>{{ $fh }}</bdi></b>@endif
    @if ($fd)<small>@foreach ($fd as $l => $x){{ $l }}: <bdi>{{ $x }}</bdi>{{ $loop->last ? '' : '، ' }}@endforeach</small>@endif</div>
    <small><span class="bdg {{ $f->provenance === 'verified' ? 'ok' : 'g' }}">{{ LegalEntityFact::GRADES[$f->provenance] }}</span> من <bdi>{{ $f->from() }}</bdi>{{ $f->to() ? ' إلى ' : '' }}<bdi>{{ $f->to() }}</bdi>@foreach ($tail as $x)، {{ $x }}@endforeach</small></li>
