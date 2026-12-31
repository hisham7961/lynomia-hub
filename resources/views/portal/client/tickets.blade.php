{{--
    «تذاكري» — قناةُ بلاغِ العميل (الجولة 2 · G7). كانت البوّابةُ ستَّ وجهاتٍ بلا بابِ
    دعمٍ واحد: يتوقّف نظامُ العميلِ فيبلّغ هاتفيّاً، فلا يبقى للبلاغ أثرٌ يتتبّعه هو.
    الوجهةُ تعرض بلاغاتِه بحالاتها، وزرُّ البلاغِ الجديدِ حاضرٌ في الحالتين (بلاغٌ
    أوّلُ أو عاشر) — وعدٌ يفعل لا زينة.
--}}
@extends('layouts.portal')
@section('title', 'تذاكري')
@section('content')
@php $none = \App\Support\Collaboration\ClientPortalData::none(...); @endphp

<div class="po-hi"><div><h2>تذاكري</h2><p>بلاغاتُك وحالةُ كلٍّ منها وردودُ الفريق عليها</p></div>
    <a class="btn p" href="{{ route('portal.ticket.create') }}">＋ أبلغ عن مشكلة</a></div>

@if ($tickets->isEmpty())
    <div class="cportal-empty"><h3>لا تذاكر بعد</h3>
        <p>إن واجهت عطلاً أو لديك طلب، افتح بلاغاً ويصلك ردُّ الفريق هنا.</p>
        <p><a class="btn p" href="{{ route('portal.ticket.create') }}">＋ أبلغ عن مشكلة</a></p></div>
@else
    <div class="po-stubs">
    @foreach ($tickets as $t)
        <a href="{{ route('portal.ticket', $t->id) }}"><span class="stub"><span class="bdg {{ hub_tone((string) $t->status) }}">{{ $t->status ?: $none('tickets', 'status') }}</span></span>
            <span class="tx"><b>{{ $t->subject }}</b><small>{{ $projects->firstWhere('id', $t->project_id)?->name ?: $none('tickets', 'project_id', 'بلا مشروع محدّد') }}</small></span>
            <span class="dt"><small>أولوية {{ $t->priority ?: $none('tickets', 'priority') }}</small><small>{{ $t->created_at ? \Illuminate\Support\Str::of((string) $t->created_at)->substr(0, 16) : '' }}</small></span></a>
    @endforeach
    </div>
@endif

@endsection
