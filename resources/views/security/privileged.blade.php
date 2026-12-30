@extends('layouts.app')
@section('title', 'مراجعة الامتيازات')
@section('content')
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>النظام</span><span aria-hidden="true">‹</span>@include('security.parts.root_crumb')<span aria-hidden="true">‹</span><b>مراجعة الامتيازات</b></nav>
        <h2>🗂️ مراجعة الامتيازات</h2>
        <div class="sub">من يملك ماذا ولماذا — ثماني فئاتٍ تُراجَع بيد المالك: لا امتيازَ يُسحب تلقائياً، والإقرارُ على سكّة النتائج الأمنية نفسِها</div>
    </div>
    <a class="btn ghost sm" href="{{ route('security.identity') }}">🪪 خطر الهويّة</a>
</div>

<div class="se-rev">
<nav aria-label="فئات المراجعة">
    @foreach (\App\Support\Security\IdentityRisk::CATEGORIES as $k => $c)
        <a href="{{ route('security.privileged', ['cat' => $k]) }}" @if ($cat === $k) aria-current="page" @endif class="{{ $k === 'no_mfa' && count($cats[$k] ?? []) ? 'bad' : '' }}"><b>{{ count($cats[$k] ?? []) }}</b>{{ $c[1] }}</a>
    @endforeach
</nav>
<section>
    <h3>{{ \App\Support\Security\IdentityRisk::CATEGORIES[$cat][1] }}</h3>
    <p class="se-foot">
            @switch($cat)
                @case('owners') وصولٌ كامل يتخطى المصفوفةَ والأعلام — أقلُّهم أسلم @break
                @case('risky') أدوارٌ تحمل رايةً حسّاسة (مستخدمون/أسرار/تصدير/تدقيق/نسخ) @break
                @case('scope') نطاقُ الدور «كل الشركات» — يرى المنشأةَ كلَّها @break
                @case('wide') بلا حصرِ شركاتٍ في الملف (users.companies فارغة) @break
                @case('idle') بلا دخولٍ يتجاوز العتبات (٣٠/٦٠/٩٠ من الإعدادات) @break
                @case('no_mfa') صلاحيةٌ خطرة تحميها كلمةُ مرورٍ وحدها — الأولى بالمعالجة @break
                @case('changed') قيودُ التدقيق على الأدوار والمستخدمين في ٣٠ يوماً @break
                @case('unused') وحداتٌ ممنوحةٌ في المصفوفة لم يمسّها صاحبُها ٩٠ يوماً @break
            @endswitch
    </p>
    @if ($cat === 'changed')
        @include('security.parts.priv_changes')
    @else
        @include('security.parts.priv_users')
    @endif
    {{ $rows->links('partials.pagination') }}
</section>
</div>
@endsection
