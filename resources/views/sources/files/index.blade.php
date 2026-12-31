@extends('layouts.app')
@section('title', 'الكشوف والجداول')
@section('content')
<div class="lx-head" style="--mh:var(--petrol)"><span class="lx-ico" aria-hidden="true">📥</span><div><h2>الكشوف والجداول</h2><p>ما لا يصل من أي نظام وحده: كشوف البنك، وتحصيلات الشحن، وقوائم الأسعار</p></div></div>
@if ($f === null)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? '«المصادر الخارجية» غير مفعّلة لأي شركة بعد.' : '«المصادر الخارجية» غير مفعّلة لأيٍّ من شركاتك بعد. التفعيل للمالك.']
        + (hub_is_owner() ? ['cta' => route('features.show', 'connect.sources'), 'ctaLabel' => 'افتح شاشة التفعيل'] : []))
@else
@php
    $n = fn (int $many) => number_format($many);
    $chosen = old('source', $only?->id ?? (count($f['sources']) === 1 ? $f['sources'][0]['id'] : ''));
    $link = fn (array $also) => route('sources.files.index', array_filter(['company' => $company, 'source' => $only?->id] + $also));
@endphp
@if (count($companies) > 1)
<form method="GET" action="{{ route('sources.files.index') }}" class="sl-ask" aria-label="اختيار الشركة">
    <label for="sf-company">الشركة <select class="inp" id="sf-company" name="company" data-submit-on-change>@foreach ($companies as $id => $name)<option value="{{ $id }}" @selected($id === $company)>{{ $name }}</option>@endforeach</select></label>
    <button class="btn">عرض</button>
</form>
@endif

<section class="sl-next" aria-labelledby="sf-bring"><h3 id="sf-bring">إحضار ملف</h3>
@if (! $f['sources'])
    <p>لا يوجد مصدر للملفات بعد. سمِّ أول مصدر: حساب بنكي، أو شركة شحن، أو مورّد.</p>
    @include('sources.files._open')
@else
    <p id="sf-most">جداول (CSV وExcel) وكشوف (OFX وMT940 وCAMT) وJSON، حتى {{ $most['bytes'] }} ميغابايت و{{ $n($most['rows']) }} سطر. لا يُدخل شيء قبل أن ترى ما في الملف، وما لا يُدخله أحد يُحذف بعد ساعة.</p>
    <form method="POST" action="{{ route('sources.files.bring') }}" enctype="multipart/form-data" class="sl-task">@csrf<input type="hidden" name="company" value="{{ $company }}">
        <label for="f-source">ما يخصه الملف <select class="inp" id="f-source" name="source" required><option value="">اختر المصدر</option>@foreach ($f['sources'] as $s)<option value="{{ $s['id'] }}" @selected($s['id'] === $chosen)>{{ $s['name'] }}</option>@endforeach</select></label>
        <label>الملف <input class="inp" id="f-file" type="file" name="file" accept="{{ $accepts }}" required aria-describedby="sf-most"></label>
        <button class="btn p">فحص الملف</button>
        @include('sources.files._errors', ['of' => ['source', 'file', 'letters', 'holds']])
        <details class="wide" @if ($errors->hasAny(['letters', 'holds']) || old('letters') || old('holds')) open @endif><summary>تحديد المحتوى أو ترميز الحروف</summary><div class="sl-task">
            <label for="f-holds">ما يحتويه <select class="inp" id="f-holds" name="holds"><option value="">التعرّف عليه تلقائياً</option>@foreach ($kinds as $group => $its)<optgroup label="{{ $group }}">@foreach ($its as $k => $name)<option value="{{ $k }}" @selected(old('holds') === $k)>{{ $name }}</option>@endforeach</optgroup>@endforeach</select></label>
            <label>ترميز الحروف <select class="inp" id="f-letters" name="letters"><option value="">التعرّف عليه تلقائياً</option>@foreach (['utf_8' => 'يونيكود (UTF-8)', 'windows_1256' => 'عربي (ويندوز)', 'iso_8859_6' => 'عربي (ISO)', 'windows_1252' => 'لاتيني (ويندوز)'] as $k => $name)<option value="{{ $k }}" @selected(old('letters') === $k)>{{ $name }}</option>@endforeach</select></label>
        </div></details>
    </form>
    <details class="sl-no" @if ($errors->hasAny(['name', 'kind', 'currency', 'zone'])) open @endif><summary class="btn ghost">مصدر جديد للملفات</summary>@include('sources.files._open')</details>
@endif
</section>

<section class="rc-group" aria-labelledby="sf-files"><h3 id="sf-files">الملفات</h3>
@if ($f['sources'] || $only)
<form method="GET" action="{{ route('sources.files.index') }}" class="sl-ask" aria-label="ملفات مصدر واحد"><input type="hidden" name="company" value="{{ $company }}">
    <label for="sf-only">المصدر <select class="inp" id="sf-only" name="source" data-submit-on-change><option value="">كل المصادر</option>@foreach (array_column($f['sources'], 'name', 'id') + ($only ? [$only->id => $only->name] : []) as $id => $name)<option value="{{ $id }}" @selected($id === $only?->id)>{{ $name }}</option>@endforeach</select></label>
    <button class="btn">عرض</button>
</form>
@endif
<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">ملفات الشركة، الأحدث أولاً</caption>
    <thead><tr><th scope="col">الملف</th><th scope="col">المصدر</th><th scope="col">ما يحتويه</th><th scope="col">الأيام</th><th scope="col">الأسطر</th><th scope="col">الحالة</th><th scope="col">أُحضر</th></tr></thead>
    <tbody>@forelse ($f['files'] as $x)<tr>
        <th scope="row"><a href="{{ route('sources.files.show', $x['id']) }}"><bdi>{{ $x['name'] }}</bdi></a></th>
        <td>{{ $x['source'] ?? '—' }}</td>
        <td>{{ $x['kind'] ?? $x['format'] }}</td>
        <td><span>@if ($x['from'])<bdi dir="ltr">{{ $x['from'] }}</bdi>@if ($x['to'] !== $x['from'])<br>إلى <bdi dir="ltr">{{ $x['to'] }}</bdi>@endif @else—@endif</span></td>
        <td><span>@if ($x['rows']['read'])جديدة: {{ $n($x['rows']['fresh']) }}@if ($x['rows']['refused'])<br><small>متروكة: {{ $n($x['rows']['refused']) }}</small>@endif @else—@endif</span></td>
        <td><span class="bdg {{ $x['tone'] }}">{{ $x['said'] }}</span></td>
        <td><span><bdi dir="ltr">{{ $x['brought']['at']->format('Y-m-d H:i') }}</bdi>@if ($x['brought']['by'])<br><small>{{ $x['brought']['by'] }}</small>@endif</span></td>
    </tr>@empty @include('partials.empty', ['colspan' => 7, 'icon' => '📥', 'text' => $only ? 'لم يُحضر أي ملف لهذا المصدر بعد.' : 'لم يُحضر أي ملف لهذه الشركة بعد.'])@endforelse</tbody></table></div>
@if ($isOlder || $f['next'])<nav class="rc-acts" aria-label="صفحات الملفات">@if ($isOlder)<a class="btn ghost sm" href="{{ $link([]) }}">الأحدث</a>@endif @if ($f['next'])<a class="btn ghost sm" href="{{ $link(['before' => $f['next']]) }}">ملفات أقدم</a>@endif</nav>@endif
</section>

@if ($f['sources'])
<section class="sl-src" aria-labelledby="sf-src"><h3 id="sf-src">مصادر الملفات</h3>
    <ul class="rc-list">@foreach ($f['sources'] as $s)<li>
        <div><b>{{ $s['name'] }}</b><small>{{ $s['kind'] }}، @if ($s['currency'])عملته {{ $s['currency'] }}، @endif بتوقيت <bdi dir="ltr">{{ $s['zone'] }}</bdi></small>
            <small>@if ($s['covered_to'])آخر يوم فيما أُدخل منه: <bdi dir="ltr">{{ $s['covered_to'] }}</bdi>@elseif ($s['has_files'])أُدخلت منه ملفات@else لم يُدخل شيء بعد @endif</small>
            @if ($s['missing'])<small>بلا كشف: @foreach (array_slice($s['missing'], 0, 3) as $gap){{ ($loop->first ? '' : '، و') . ($gap['from'] === $gap['to'] ? 'يوم ' : 'من ') }}@if ($gap['from'] !== $gap['to'])<bdi dir="ltr">{{ $gap['from'] }}</bdi> إلى @endif<bdi dir="ltr">{{ $gap['to'] }}</bdi>@endforeach{{ count($s['missing']) > 3 ? '، و' . \App\Support\Platform\Counted::of(count($s['missing']) - 3, 'span') . ' قبلها' : '' }}</small>@endif</div>
        <div class="rc-acts">@include('sources.files._link', ['sources' => [$s['id'] => $s['name']]])</div></li>@endforeach</ul>
</section>
@endif

@if ($f['shapes'])
<section class="sl-src" aria-labelledby="sf-shapes"><h3 id="sf-shapes">جداول معروفة</h3>
    <p class="sub">الملف الذي له هذه الأعمدة يُقرأ بلا سؤال جديد.</p>
    <ul class="rc-list">@foreach ($f['shapes'] as $s)<li>
        <div><b>{{ $s['name'] }}</b><small>{{ $s['kind'] }}، النسخة {{ $s['version'] }}، عدد الأعمدة: {{ $s['columns'] }}</small>
            <small>أُكّد في <bdi dir="ltr">{{ $s['at']->format('Y-m-d') }}</bdi>@if ($s['by']) ({{ $s['by'] }})@endif</small></div>
        <div class="rc-acts"><form method="POST" action="{{ route('sources.files.shapes.end', $s['id']) }}" data-confirm="السؤال عن «{{ $s['name'] }}» مجدداً في المرة القادمة؟ ما أُدخل به يبقى.">@csrf @method('DELETE')<input type="hidden" name="company" value="{{ $company }}"><button class="btn ghost sm">السؤال عنه مجدداً<span class="vh">: {{ $s['name'] }}</span></button></form></div></li>@endforeach</ul>
</section>
@endif

<section class="sl-next" aria-labelledby="sf-empty"><h3 id="sf-empty">جداول فارغة للتعبئة</h3>
    <p>املأ جدولاً منها وأحضره، فتُفهم أعمدته بلا سؤال.</p>
    <form method="GET" action="{{ route('sources.files.template') }}" class="sl-task">
        <label for="sf-kind">نوع الجدول <select class="inp" id="sf-kind" name="kind" required>@foreach ($kinds as $group => $its)<optgroup label="{{ $group }}">@foreach ($its as $k => $name)<option value="{{ $k }}">{{ $name }}</option>@endforeach</optgroup>@endforeach</select></label>
        <label>أسماء الأعمدة <select class="inp" name="language"><option value="ar">بالعربية</option><option value="en">بالإنجليزية</option></select></label>
        <button class="btn">نزّل الجدول</button>
    </form>
</section>
@endif
@endsection
