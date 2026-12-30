@extends('layouts.app')
@section('title', 'ثقة الأجهزة')
@section('content')
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>النظام</span><span aria-hidden="true">‹</span>@include('security.parts.root_crumb')<span aria-hidden="true">‹</span><b>ثقة الأجهزة</b></nav>
        <h2>📱 ثقة الأجهزة</h2>
        <div class="sub">كلُّ جهازٍ عُرف لمستخدم: معلّقٌ حتى يُراجَع، أو موثوق، أو مُبطَلٌ يبقى ظاهراً. بلا أيّ بصمةٍ غازية</div>
    </div>
    <div class="se-hd"><a class="btn ghost sm" href="{{ route('security.sessions') }}">🖥️ مركز الجلسات</a></div>
</div>

{{-- العدّادُ هو المرشِّح: كلُّ حالةِ ثقةٍ بعددها --}}
<nav class="se-tabs" aria-label="حالات الثقة">
    @foreach (['' => ['الكل', null, ''], 'known' => ['موثوقة', $kpi['known'], 'ok'], 'new' => ['معلّقة', $kpi['new'], 'wn'], 'suspicious' => ['مشبوهة', $kpi['suspicious'], 'bad'], 'revoked' => ['مُبطَلة', $kpi['revoked'], 'off']] as $devK => [$devL, $devN, $devC])
        <a class="{{ $devC }}" href="{{ route('security.devices', $devK === '' ? [] : ['t' => $devK]) }}" @if ($t === $devK) aria-current="page" @endif @if ($devK === 'suspicious') title="معلّقةٌ آخرُ عنوانها غيرُ مألوفٍ لصاحبها في ذاكرة العناوين" @endif>@if ($devN !== null)<b>{{ $devN }}</b>@endif{{ $devL }}</a>
    @endforeach
</nav>
@include('security.parts.devices_table')
{{ $rows->links('partials.pagination') }}
<p class="se-foot">التوثيقُ والإبطالُ بيد المستخدم نفسِه من «أمني». هذه مراجعةٌ للعرض.</p>
@endsection
