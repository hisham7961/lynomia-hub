{{-- معنى أعمدة جدول: عمودُه يمينٌ وما يعنيه يسار. ثم كلماته، ثم كيف تُكتب تواريخه ومبالغه. $c من {@see \App\Support\Connect\Files\Screens\Columns} --}}
@php $ways = \App\Support\Connect\Files\Sentences::class; @endphp
<section class="rc-group" id="f-columns" aria-labelledby="sf-c"><h3 id="sf-c">معنى الأعمدة</h3>
    <p class="rz-note">حدّده مرة واحدة، ويُقرأ به الملف التالي الذي له الأعمدة نفسها.@if ($c['used']) الملف يُقرأ الآن بالنسخة {{ $c['used']['version'] }} من «{{ $c['used']['name'] }}».@endif</p>
    @include('sources.files._errors', ['of' => ['columns', 'mark', 'given']])
    @if ($c['open'])<div class="sl-note bad"><b>بقي ما يحتاج إلى تحديد:</b>@foreach ($c['open'] as $one)<br>{{ $one }}@endforeach</div>@endif
    <form method="POST" action="{{ route('sources.files.shape', $f['id']) }}">@csrf<input type="hidden" name="mark" value="{{ $c['mark'] }}">
        <ul class="rz-map">@foreach ($c['columns'] as $x)<li>
            <div class="rz-col"><b><bdi>{{ $x['name'] }}</bdi></b>
                <small>@if ($x['is_left_out'])فيه أرقام بطاقات أو بيانات سرية، فلا يُقرأ أبداً@elseif ($x['stands'])@foreach ($x['stands'] as $cell)<bdi>{{ \Illuminate\Support\Str::limit($cell, 30) }}</bdi>@unless ($loop->last)، @endunless @endforeach @else فارغ في أول الأسطر @endif</small>
                @foreach ($x['notes'] as $note)<small>@if ($note['plus'] !== null)«{{ $note['label'] }}»: يُضاف إليه ما في العمود «{{ $note['plus'] }}». @endif @if ($note['isTurned'])«{{ $note['label'] }}»: يُقرأ بعكس إشارته.@endif</small>@endforeach</div>
            <i class="rz-wire" aria-hidden="true"></i>
            <div class="rz-to">@if ($x['is_left_out'])<select class="inp" aria-label="معنى العمود {{ $x['name'] }}" disabled><option value="">لا يُقرأ</option></select>@else
                @foreach ([$x['means'], ...$x['more']] as $means)<select class="inp" name="means[{{ $x['at'] }}][]" data-cf aria-label="{{ $loop->first ? 'معنى العمود' : 'معنى آخر للعمود' }} {{ $x['name'] }}">@include('sources.files._means', ['is' => $means, 'none' => $loop->first ? '' : 'none', 'nothing' => $loop->first ? 'غير مستخدم' : 'لا معنى آخر'])</select>@endforeach
            @endif</div></li>@endforeach</ul>
        @php $isHalf = $errors->hasAny(['also.at', 'also.means']); @endphp
        <details class="sl-table" @if ($isHalf) open @endif><summary>عمود له معنيان</summary><div class="sl-task">
            <label>العمود <select class="inp" id="f-also.at" name="also[at]" data-cf><option value="">اختر</option>@foreach ($c['columns'] as $x)@unless ($x['is_left_out'])<option value="{{ $x['at'] }}" @selected($isHalf && (string) old('also.at') === (string) $x['at'])>{{ $x['name'] }}</option>@endunless @endforeach</select></label>
            <label>معناه الآخر <select class="inp" id="f-also.means" name="also[means]" data-cf>@include('sources.files._means', ['is' => $isHalf ? (string) old('also.means') : '', 'none' => '', 'nothing' => 'اختر'])</select></label>
            @include('sources.files._errors', ['of' => ['also.at', 'also.means']])</div></details>

        @foreach ($c['words'] as $w)<h4 class="dfr-h4" id="sf-w{{ $loop->index }}">معنى الكلمات في «{{ implode('، ', $w['columns']) }}»: {{ $w['label'] }}</h4>
        <ul class="rz-map" aria-labelledby="sf-w{{ $loop->index }}">@foreach ([...$w['here'], ...$w['known']] as $i => $one)<li>
            <div class="rz-col"><b><bdi>{{ $one['said'] }}</bdi></b>@if ($i >= count($w['here']))<small>ليست في أول أسطر هذا الملف</small>@endif</div><i class="rz-wire" aria-hidden="true"></i>
            <div class="rz-to"><input type="hidden" name="words[{{ $w['token'] }}][{{ $i }}][said]" value="{{ $one['said'] }}"><select class="inp" name="words[{{ $w['token'] }}][{{ $i }}][is]" aria-label="معنى الكلمة {{ $one['said'] }}">@unless ($one['isOurs'])<option value="">كأي كلمة أخرى</option>@endunless @foreach ($w['words'] as $k => $name)<option value="{{ $k }}" @selected($one['is'] === (string) $k)>{{ $name }}</option>@endforeach</select></div></li>@endforeach
            <li><div class="rz-col"><b>أي كلمة أخرى</b></div><i class="rz-wire" aria-hidden="true"></i><div class="rz-to"><select class="inp" name="others[{{ $w['token'] }}]" aria-label="معنى أي كلمة أخرى في {{ implode('، ', $w['columns']) }}"><option value="">يُترك سطرها</option>@foreach ($w['words'] as $k => $name)<option value="{{ $k }}" @selected($w['else'] === (string) $k)>{{ $name }}</option>@endforeach</select></div></li></ul>@endforeach

        <div class="sl-next"><h3>ما يخص الجدول كله</h3><div class="sl-task">
            @foreach ($c['constants'] as $token => $one)<label>{{ $one['label'] }}، لكل الأسطر <select class="inp" name="always[{{ $token }}]"><option value="">اختر</option>@foreach ($one['words'] as $k => $name)<option value="{{ $k }}" @selected($one['is'] === (string) $k)>{{ $name }}</option>@endforeach</select></label>@endforeach
            <label>ترتيب التواريخ <select class="inp" name="days"><option value="">اختر</option>@foreach ($ways::group('days') as $k => $name)<option value="{{ $k }}" @selected($c['days'] === $k)>{{ $name }}</option>@endforeach</select></label>
            <label>كتابة المبالغ <select class="inp" name="amounts"><option value="">اختر</option>@foreach ($ways::group('amounts') as $k => $name)<option value="{{ $k }}" @selected($c['amounts'] === $k)>{{ $name }}</option>@endforeach</select></label>
            <label>العملة إن لم يذكرها عمود <input class="inp" name="currency" value="{{ $c['currency'] }}" maxlength="3" dir="ltr" autocomplete="off" autocapitalize="characters" placeholder="{{ $source?->currency ?? 'KWD' }}"></label>
            @include('sources.files._given', ['asked' => $f['asked']])
            <label class="wide">اسم لهذا الجدول، مثل البنك أو المورّد الذي يأتي منه <input class="inp" id="f-name" name="name" value="{{ $c['name'] }}" maxlength="160" required></label>
            @include('sources.files._errors', ['of' => ['name']])
            <input type="hidden" name="whole" value="1">
            <button class="btn p">احفظ المعنى وافحص الملف به</button></div></div>
    </form>
</section>
