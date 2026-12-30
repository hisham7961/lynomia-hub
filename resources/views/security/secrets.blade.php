@extends('layouts.app')
@section('title', 'صحّة الأسرار')
@section('content')
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>النظام</span><span aria-hidden="true">‹</span>@include('security.parts.root_crumb')<span aria-hidden="true">‹</span><b>صحّة الأسرار</b></nav>
        <h2>🗝️ صحّة الأسرار</h2>
        <div class="sub">عمرُ كل سرٍّ من آخر تدويرٍ فعليّ (لا من آخر تعديلِ ملاحظة) ومن كشَفه كم مرة — بلا قيمةٍ ولا بصمةٍ على هذه الصفحة إطلاقاً</div>
    </div>
    <div class="se-hd">
        <a class="btn ghost sm" href="{{ route('security.tokens') }}">🔑 رموز API</a>
        <a class="btn ghost sm" href="{{ route('m.index', 'vault') }}">الخزنة ←</a>
    </div>
</div>

<p class="se-sum"><b>{{ $staleCount }}</b> من {{ $rows->total() }} سرّاً تجاوز {{ $staleDays }} يوماً بلا تدوير{{ $staleCount ? '' : ' — كلُّها ضمن الحدّ' }}. <small>العمرُ من آخر تدوير، ومن لم يُدوَّر قطُّ فمن إنشائه.</small></p>
@include('security.parts.secrets_table')
{{ $rows->links('partials.pagination') }}
@endsection
