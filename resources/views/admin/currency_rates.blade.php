@extends('layouts.app')
@section('title', 'أسعار الصرف')
@section('content')
@component('partials.pagehead', ['icon' => '💱', 'title' => 'أسعار الصرف', 'crumb' => 'الإدارة',
    'sub' => 'عملةُ الأساس: ' . $base . ' — وما لم يكتمل سعرُ زوجِه يبقى معلَناً «مخلوطاً»'])
@endcomponent

{{-- لوحةُ الصرف: لكلِّ زوجٍ سعرُه الأحدث كبيراً، وخلفه أسعارُه المؤرَّخة خطوةً خطوة --}}
@php $pairs = $rows->groupBy(fn ($r) => $r->from_cur . '|' . $r->to_cur); $rt = fn ($v) => rtrim(rtrim(number_format((float) $v, 6, '.', ''), '0'), '.'); @endphp
@if ($rows->count())
<section class="tc-fx">
    <h3>الأسعار المسجَّلة <small>{{ $rowsN }}@if ($rowsN > 300) — معروضٌ منها الأحدثُ@endif</small></h3>
    @foreach ($pairs as $list)
        @php $top = $list->sortByDesc('as_of')->first(); @endphp
        <article>
            <div class="now"><span>{{ $top->from_cur }} ← {{ $top->to_cur }}</span><b class="mono">{{ $rt($top->rate) }}</b><small>يسري من {{ substr((string) $top->as_of, 0, 10) }}</small></div>
            <ol>
                @foreach ($list->sortByDesc('as_of') as $r)
                    <li><time class="mono">{{ substr((string) $r->as_of, 0, 10) }}</time><b class="mono">{{ $rt($r->rate) }}</b>
                        <small>{{ $r->source ?: '—' }}@if ($r->note) · {{ \Illuminate\Support\Str::limit((string) $r->note, 50) }}@endif</small>
                        @if ($mayEdit)
                            <form method="POST" action="{{ route('currency.rates.destroy', $r->id) }}"
                                  data-confirm="حذفُ سعرِ «{{ $r->from_cur }} ← {{ $r->to_cur }}» ليوم {{ substr((string) $r->as_of, 0, 10) }}؟ ما كان يُحوَّل به يعود مخلوطاً معلَناً.">
                                @csrf @method('DELETE')<button class="btn ghost xs"
                                    aria-label="حذفُ سعرِ {{ $r->from_cur }} إلى {{ $r->to_cur }} ليوم {{ substr((string) $r->as_of, 0, 10) }}"
                                    title="حذفُ هذا السعر">🗑</button>
                            </form>
                        @endif</li>
                @endforeach
            </ol>
        </article>
    @endforeach
</section>
@else
    @include('partials.empty', ['icon' => '💱', 'text' => 'لا سعرَ مسجَّلٌ بعد — والمجاميعُ المخلوطةُ تبقى معلَنةً «مخلوطة»، وهو الصدقُ الصحيحُ بلا سعر.'])
@endif

@if ($mayEdit)
<section class="tc-form">
    <h3>سعرٌ جديد <small>أو تصحيحُ سعرِ تاريخٍ قائم</small></h3>
    <form method="POST" action="{{ route('currency.rates.store') }}">
        @csrf
        <label>من عملة <input class="inp" name="from_cur" required maxlength="12" placeholder="USD"></label>
        <label>إلى <input class="inp" name="to_cur" required maxlength="12" value="{{ $base }}"></label>
        <label>السعر <input class="inp" name="rate" required type="number" step="0.0000000001" min="0.0000000001" placeholder="0.3070"></label>
        <label>يسري من <input class="inp" name="as_of" required type="date" value="{{ now()->toDateString() }}"></label>
        <label class="wide">ملاحظة <input class="inp" name="note" maxlength="300" placeholder="مصدرُ السعر — نشرةُ البنك المركزي مثلاً"></label>
        <button class="btn p">حفظ السعر</button>
    </form>
</section>
@endif

<details class="tc-note"><summary>كيف يُختار السعر؟</summary><p>
    السعرُ <b>مؤرَّخ</b>: فاتورةُ يناير تُحوَّل بسعرِ يناير لا بسعرِ اليوم. ويُقرأ <b>أحدثُ سعرٍ لا يتجاوز تاريخَ المستند</b>؛
    ومستندٌ أقدمُ من أوّلِ سعرٍ مسجَّل لا يُحوَّل (ذاك استقراءٌ للخلف لا تحويل).</p></details>
@if ($inUse)
    <p class="tc-inuse">العملاتُ الظاهرةُ في مستنداتك: @foreach ($inUse as $c)<span class="bdg g">{{ $c }}</span> @endforeach</p>
@endif
@endsection
