@extends('layouts.portal')
@section('title', 'وثيقة')
@section('content')
@php $none = \App\Support\Collaboration\ClientPortalData::none(...); @endphp

<a class="po-back" href="{{ route('portal.documents') }}">→ كل الوثائق</a>
<article class="po-sheet">
    <header><small>{{ $doc->cat ?: 'وثيقة' }}{{ $doc->doc_no ? ' · ' . $doc->doc_no : '' }}</small><h2>{{ $doc->name }}</h2></header>
    @if ($doc->description)<p class="txt">{{ $doc->description }}</p>@endif
    <dl class="po-facts">
        <div><dt>التصنيف</dt><dd>{{ $doc->cat ?: $none('files', 'cat') }}</dd></div>
        <div><dt>الرقم</dt><dd>{{ $doc->doc_no ?: $none('files', 'doc_no') }}</dd></div>
        <div><dt>تاريخ الإصدار</dt><dd>{{ $doc->issue_date ? \Illuminate\Support\Str::of((string) $doc->issue_date)->substr(0, 10) : $none('files', 'issue_date') }}</dd></div>
        <div><dt>تاريخ الانتهاء</dt><dd>{{ $doc->expiry ? \Illuminate\Support\Str::of((string) $doc->expiry)->substr(0, 10) : $none('files', 'expiry') }}</dd></div>
    </dl>
    {{-- (الجولة 1 · F25) تنزيلٌ آمنٌ عبر المسار المصادَق — يُرسم فقط حين يوجد ملفٌّ فعلاً --}}
    @if ($hasFile ?? false)<a class="btn p" href="{{ route('portal.document.download', $doc->id) }}">⬇ تنزيل الملف</a>@endif
</article>

@endsection
