@extends('layouts.app')
@section('title', 'خريطة النظام')
@section('content')
{{-- خريطةُ النظام (IA · الطور 6): النظامُ كلُّه في شجرةٍ واحدةٍ مُنطَّقة — سطوحٌ عامّة
     ثمّ مجالاتٌ بأقسامها ووجهاتها. لا يظهر إلا ما يبلغه المستخدمُ فعلاً (لا تسريب). --}}
@component('partials.pagehead', ['icon' => '🗺️', 'title' => 'خريطة النظام',
    'crumb' => 'الرئيسية', 'sub' => 'النظامُ كلُّه منظّماً في مجالاتٍ وأقسام — ما تراه هو ما تبلغه'])
@endcomponent

{{-- مُرشِّحٌ فوريّ (عميلٌ فقط): يُخفي الوجهاتِ التي لا تطابق الكلمة — بحثٌ بلا خادم --}}
<div class="tc-sift">
    <label class="vh" for="smq">رشّح الوجهات</label>
    <input class="inp" type="search" id="smq" placeholder="🔎 رشّح الوجهات…" autocomplete="off"
           data-row-filter="data-smrow">
</div>

@php
    // لكلّ إقليمٍ خطُّه الملوّن، والمحطّةُ الأساسيةُ أكبر من الثانوية
    $smHue = ['petrol', 'aqua', 'azure', 'violet', 'orchid', 'teal', 'amber', 'sky', 'coral'];
    $smAll = collect($map['surfaces'])->map(fn ($x) => $x + ['tag' => 'سطحٌ عامّ'])
        ->concat(collect($map['domains'])->map(fn ($x) => $x + ['tag' => $x['plane'] === 'system' ? 'نظام' : 'مجال عمل']))->values();
@endphp

{{-- الأقاليم: السطوحُ العامّة ثم المجالات، كلٌّ خطٌّ تتفرّع منه أقسامُه ومحطّاتُه --}}
<div class="tc-metro">
    @foreach ($smAll as $ln => $dm)
        <details class="{{ 'h-' . $smHue[$ln % count($smHue)] }}" open>
            <summary><i aria-hidden="true">{{ $dm['icon'] }}</i><b>{{ $dm['label'] }}</b><small>{{ $dm['tag'] }} · {{ collect($dm['sections'])->sum(fn ($x) => count($x['destinations'])) }} وجهة</small></summary>
            <ul>
                @foreach ($dm['sections'] as $sec)
                    <li><h3>{{ $sec['label'] }}</h3>
                        <div>
                            @foreach ($sec['destinations'] as $dd)
                                @php $hay = mb_strtolower(($dd['label'] ?? '') . ' ' . implode(' ', (array) ($dd['synonyms'] ?? []))); @endphp
                                <span data-smrow="{{ $hay }}" class="{{ ($dd['importance'] ?? 'secondary') === 'primary' ? 'prime' : (($dd['importance'] ?? '') === 'advanced' ? 'deep' : '') }}">
                                    @if (! empty($dd['url']))
                                        <a href="{{ $dd['url'] }}">{{ $dd['label'] }}</a>
                                    @else
                                        <em title="وجهةٌ سياقيّة (تُفتح من سجلّها)">{{ $dd['label'] }}</em>
                                    @endif
                                </span>
                            @endforeach
                        </div>
                    </li>
                @endforeach
            </ul>
        </details>
    @endforeach
</div>

{{-- لوحةُ تشخيصِ المالك (النسخةُ الحيّةُ من 06-final-audit): كلُّ الوحدات ببيتها،
     والأيتامُ والبيوتُ المكرّرةُ يجب أن تكون صفراً. لا تظهر إلا للمالك (systemMap يقرّر). --}}
@isset($map['diagnostic'])
    @php $dg = $map['diagnostic']; @endphp
    <details class="tc-ledger">
        <summary>🩺 تشخيصُ المعمارية (للمالك) —
            <span class="bdg {{ empty($dg['orphans']) && empty($dg['duplicate_homes']) ? 'ok' : 'bad' }}">
                {{ empty($dg['orphans']) && empty($dg['duplicate_homes']) ? 'سليمة ✓' : 'تحتاج انتباهاً' }}</span></summary>
        <ul class="tc-facts">
            <li><b>{{ $dg['module_count'] }}</b>وحدةً مسجّلة</li>
            <li><b>{{ $dg['homed'] }}</b>ببيتٍ أساسيّ</li>
            <li><b>{{ count($dg['deprecated']) }}</b>مؤرشفة</li>
            <li class="{{ empty($dg['orphans']) ? 't-ok' : 't-bad' }}"><b>{{ count($dg['orphans']) }}</b>يتيمة (يجب 0)</li>
            <li class="{{ empty($dg['duplicate_homes']) ? 't-ok' : 't-bad' }}"><b>{{ count($dg['duplicate_homes']) }}</b>بيتٌ مكرّر (يجب 0)</li>
        </ul>
        @if (! empty($dg['orphans']))
            <p class="sub">يتيمةٌ بلا بيت: <b>{{ implode('، ', $dg['orphans']) }}</b></p>
        @endif
        @if (! empty($dg['duplicate_homes']))
            <p class="sub">بيوتٌ مكرّرة: <b>{{ implode('، ', array_keys($dg['duplicate_homes'])) }}</b></p>
        @endif
        <div class="navsection">كلُّ وحدةٍ وبيتُها</div>
        <table class="mini">
            <tr><th>الوحدة</th><th>الحالة</th><th>البيت</th></tr>
            @foreach ($dg['modules'] as $mk => $info)
                <tr data-smrow="{{ mb_strtolower($mk) }}">
                    <td class="mono">{{ $mk }}</td>
                    <td>@if ($info['status'] === 'DEPRECATED_CONFIRMED')<span class="bdg">مؤرشفة</span>@else<span class="bdg ok">مُبيَّتة</span>@endif</td>
                    <td class="sub">@if (! empty($info['home'])){{ $info['home']['domain'] ?? $info['home']['surface'] ?? '—' }} ‹ {{ $info['home']['section'] ?? '—' }}@else—@endif</td>
                </tr>
            @endforeach
        </table>
    </details>
@endisset
@endsection
