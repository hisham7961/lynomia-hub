{{-- تقديماتٌ معتمدةٌ أُوقفت ميزتُها لشركة السجلّ: $p من `FilingActions::stranded` --}}
@php
    use App\Models\ComplianceFiling;
    $post = route('compliance.filing', $row->id); $was = old('filing'); $did = old('do');
@endphp
<section class="sl-src lw-c" id="filings"><h3>ما يُقدَّم للجهة</h3>
<p class="wq-nil">التقديماتُ موقوفةٌ لهذه الشركة. هذا اعتُمد ولم يُسجَّل: اتركه بسببه، أو سجّل إيصالَه بعد أن يعيد المالكُ تشغيلَها.</p>
<ul class="lw-l">@foreach ($p as $f)@php $mine = $was === $f['id']; @endphp
<li class="lw-f" id="f-{{ $f['id'] }}"><div><b>تقديمُ الفترة من <bdi>{{ $f['from'] }}</bdi> إلى <bdi>{{ $f['to'] }}</bdi></b><small><span class="bdg wn">{{ ComplianceFiling::STATES[$f['state']] }}</span></small></div>
    <div class="wq-do">@include('compliance._filing_why', ['do' => 'drop', 'say' => 'اتركه', 'ask' => 'لماذا لا يُقدَّم؟'])</div>
</li>@endforeach</ul>
@if ($errors->any() && $did === 'drop')<p class="sl-note bad" role="alert">{{ $errors->first() }}</p>@endif
</section>
