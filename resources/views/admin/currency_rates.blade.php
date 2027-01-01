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
                        <small>{{ \App\Support\Finance\Rates\RateBook::source($r->source) ?? 'لم يُسجَّل مصدرُه' }}@if ($r->note) · {{ \Illuminate\Support\Str::limit((string) $r->note, 50) }}@endif</small>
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

@if ($unsourced > 0)<p class="tc-inuse">أسعارٌ بلا مصدرٍ مسجَّل: {{ $unsourced }}. ما زال يُحوَّل بها. سجّل السعرَ ليومه نفسِه بمصدره.</p>@endif

@if ($mayEdit)
<section class="tc-form">
    <h3>سعرٌ جديد <small>أو تصحيحُ سعرِ تاريخٍ قائم</small></h3>
    @if (\App\Support\Group\Hands::isTold())<p class="sub">{{ \App\Support\Group\Hands::BEFORE }}</p>@endif
    <form method="POST" action="{{ route('currency.rates.store') }}">
        @csrf
        <label>من عملة <input class="inp" name="from_cur" required maxlength="12" value="{{ old('from_cur') }}" placeholder="USD"></label>
        <label>إلى <input class="inp" name="to_cur" required maxlength="12" value="{{ old('to_cur', $base) }}"></label>
        <label>السعر <input class="inp" name="rate" required type="number" step="0.0000000001" min="0.0000000001" value="{{ old('rate') }}" placeholder="0.3070"></label>
        <label>يسري من <input class="inp" name="as_of" required type="date" max="{{ now()->toDateString() }}" value="{{ old('as_of', now()->toDateString()) }}"></label>
        <label>المصدر <input class="inp" name="source" required maxlength="60" value="{{ old('source') }}" placeholder="بنك الكويت المركزي">@error('source')<span class="ferr" role="alert">{{ $message }}</span>@enderror</label>
        <label class="wide">ملاحظة <input class="inp" name="note" maxlength="300" value="{{ old('note') }}"></label>
        <button class="btn p">حفظ السعر</button>
    </form>
</section>
<section class="tc-form">
    <h3>أسعارٌ من ملفّ <small>سطرٌ لكلِّ سعر: من، إلى، اليوم، السعر</small></h3>
    <form method="POST" action="{{ route('currency.rates.file') }}" enctype="multipart/form-data">
        @csrf
        <label>الملفّ <input class="inp" type="file" name="file" required accept=".csv,.txt,.tsv"></label>
        <label>المصدر <input class="inp" name="source" required maxlength="60" placeholder="بنك الكويت المركزي"></label>
        @error('file')<span class="ferr" role="alert">{{ $message }}</span>@enderror
        <button class="btn">احفظ الأسعار</button>
    </form>
    <p class="hint">مثال: <bdi dir="ltr" class="mono">USD,KWD,2026-01-31,0.3071</bdi>. سطرٌ واحدٌ لا يستقيم يردّ الملفَّ كلَّه، ولا يُبدَّل سعرٌ مسجَّل.</p>
</section>
@endif

<details class="tc-note"><summary>كيف يُختار السعر؟</summary><p>
    السعرُ <b>مؤرَّخ</b>: فاتورةُ يناير تُحوَّل بسعرِ يناير لا بسعرِ اليوم. ويُقرأ <b>أحدثُ سعرٍ لا يتجاوز تاريخَ المستند</b>؛
    ومستندٌ أقدمُ من أوّلِ سعرٍ مسجَّل لا يُحوَّل (ذاك استقراءٌ للخلف لا تحويل).</p></details>
@if ($inUse)
    <p class="tc-inuse">العملاتُ الظاهرةُ في مستنداتك: @foreach ($inUse as $c)<span class="bdg g">{{ $c }}</span> @endforeach</p>
@endif
@endsection
