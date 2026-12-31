@extends('layouts.portal')
@section('title', 'الوثائق')
@section('content')
@php $none = \App\Support\Collaboration\ClientPortalData::none(...); @endphp

<div class="po-hi"><div><h2>وثائقُك المشترَكة</h2><p>ما شُورِك معك وحدَه</p></div></div>

@if ($documents->isEmpty())
    <div class="cportal-empty"><h3>لا بيانات بعد</h3><p>لا وثائقَ مُشارَكةً معك حتى الآن.</p></div>
@else
    {{-- رفوفٌ بالتصنيف، والوثيقةُ ورقة --}}
    @foreach ($documents->groupBy(fn ($d) => $d->cat ?: $none('files', 'cat', 'بلا تصنيف')) as $cat => $set)
        <section class="po-shelf"><h3>{{ $cat }}</h3><div>
        @foreach ($set as $d)
            <article><a href="{{ route('portal.document', $d->id) }}"><b>{{ $d->name }}</b></a>
                <small>{{ $d->doc_no ?: $none('files', 'doc_no', 'بلا رقم') }}@if ($d->issue_date)، صدرت {{ $d->issue_date ? \Illuminate\Support\Str::of((string) $d->issue_date)->substr(0, 10) : $none('files', 'issue_date') }}@endif</small>
                {{-- (الجولة 1 · F25) زرُّ تنزيلٍ صادق: يُرسم فقط لوثيقةٍ لها ملفٌّ فعلاً --}}
                @if (in_array((string) $d->id, $downloadable ?? [], true))
                    <a class="btn ghost sm" href="{{ route('portal.document.download', $d->id) }}">⬇ تنزيل</a>
                @else<small>لا ملفَّ مرفق</small>@endif</article>
        @endforeach
        </div></section>
    @endforeach
@endif

@endsection
