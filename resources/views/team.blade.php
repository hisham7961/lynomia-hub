@extends('layouts.app')
@section('title', 'دليل الفريق')
@section('content')
{{-- وجها الدليل (الجولة 1 · F4): full لحامل hr:v كما كان · basic للزميل الداخليّ
     — بطاقةٌ أدنى (اسم/مسمّى/قسم/شركة/مدير) بلا روابطَ تقود لملفّات HR ثم 403 --}}
@php $tFull = ($t['mode'] ?? 'full') === 'full'; @endphp
@php $tN = collect($t['depts'])->flatten(1)->count(); $tHue = fn ($d) => \App\Support\Platform\Modules\Face::HUES[array_search($d, array_keys($t['depts']), true) % 8]; @endphp
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>الموارد البشرية</span><span aria-hidden="true">‹</span><b>دليل الفريق</b></nav>
        <h2>👥 دليل الفريق</h2>
        <div class="sub">{{ $tN }} {{ $tN > 2 && $tN < 11 ? 'زملاء' : 'زميلاً' }} في {{ count($t['depts']) }} أقسام{{ $tFull ? '' : '، بالاسم والمسمّى والقسم والشركة والمدير المباشر' }}</div>
    </div>
    <div class="crow">
        <label class="vh" for="team-q">ابحث في الدليل</label>
        <input class="inp" type="search" id="team-q" data-pe-q placeholder="ابحث باسمٍ أو مسمّى أو قسم…">
        <a class="btn ghost sm" href="{{ route('team') }}?fresh=1">🔄 حدّث</a>
        @if ($tFull)<a class="btn ghost sm" href="{{ route('m.index', 'hr') }}">جدول الموظفين ↗</a>@endif
    </div>
</div>

@if (count($t['alerts']))
    {{-- ما يستحق التفاتاً: شريطٌ يُمرَّر، كلُّ ورقةٍ سببُها عليها --}}
    <section class="pe-heed" aria-label="ما يستحق التفاتاً">
        <h3><b>{{ count($t['alerts']) }}</b>يستحق التفاتاً</h3>
        <div>@foreach (array_slice($t['alerts'], 0, \App\Support\Workforce\TeamDirectory::ALERTS_SHOWN) as $a)
            <a class="{{ $a['tone'] === 'bad' ? 'h-coral' : 'h-amber' }}" href="{{ route('m.show', ['hr', $a['id']]) }}"><i aria-hidden="true">{{ $a['icon'] }}</i><b>{{ $a['title'] }}</b><span>{{ $a['what'] }}</span><small>{{ $a['why'] }}</small></a>
        @endforeach</div>
    </section>
@endif

@forelse ($t['depts'] as $dept => $cards)
    <section class="pe-dept {{ 'h-' . $tHue($dept) }}" data-pe-group>
        <header><h3>{{ $dept }}</h3><b>{{ count($cards) }}</b></header>
        <div>
            @foreach ($cards as $c)
                <article class="{{ $c['alert'] ? 'heed' : '' }}" data-q="{{ mb_strtolower(trim($c['name'] . ' ' . $c['title'] . ' ' . $c['dept'] . ' ' . ($c['manager'] ?? '') . ' ' . ($c['company'] ?? ''))) }}">
                    <div class="face" aria-hidden="true">
                        @if ($c['photo'])<img src="{{ route('file.show', $c['photo']) }}" alt="">
                        @else<b>{{ mb_substr(preg_replace('/[^\p{L}]+/u', '', $c['name']) ?: $c['name'], 0, 1) }}</b>@endif
                    </div>
                    <div class="who">
                        {{-- في الأدنى لا رابطَ لملف HR — بابٌ سيصدّه 403 (درسُ F28) --}}
                        <h4>@if ($tFull)<a href="{{ route('m.show', ['hr', $c['id']]) }}">{{ $c['name'] }}</a>@else{{ $c['name'] }}@endif</h4>
                        <p>{{ isset($c['hid']['title']) ? 'المسمّى محجوب' : ($c['title'] ?: 'بلا مسمّى') }}</p>
                    </div>
                    @if ($c['docPct'] < 100)<span class="ring {{ $c['docMissing'] ? 'short' : '' }}" style="--v:{{ $c['docPct'] }}%" title="اكتمال الملف"><b>{{ $c['docPct'] }}٪</b><small>الملف</small></span>@endif
                    @if (count($c['skills']))<ul class="skills">@foreach (array_slice($c['skills'], 0, 3) as $sk)<li>{{ $sk }}</li>@endforeach</ul>@endif
                    <dl>
                        @if ($c['manager'])<div><dt>مديره</dt><dd>{{ $c['manager'] }}</dd></div>@endif
                        @if ($c['company'] ?? null)<div><dt>الشركة</dt><dd>{{ $c['company'] }}</dd></div>@endif
                        @if ($c['salary'] !== null)<div><dt>الراتب</dt><dd>{{ number_format($c['salary'], 0) }}</dd></div>@endif
                        @if ($c['skillsN'] || $c['certsN'])<div><dt>رصيده</dt><dd>@if ($c['skillsN']){{ $c['skillsN'] }} {{ $c['skillsN'] > 2 ? 'مهارات' : 'مهارة' }}@endif @if ($c['certsN']) {{ $c['certsN'] }} {{ $c['certsN'] > 2 ? 'شهادات' : 'شهادة' }}@endif</dd></div>@endif
                    </dl>
                    <footer>
                        @if ($tFull)<span class="bdg {{ $c['status'] === 'نشط' ? 'ok' : '' }}">{{ isset($c['hid']['status']) ? 'الحالة محجوبة' : ($c['status'] ?: '—') }}</span>@endif
                        @if ($c['idDays'] !== null && $c['idDays'] <= 60)<span class="bdg {{ $c['idDays'] < 0 ? 'bad' : 'wn' }}">الهوية {{ $c['idDays'] < 0 ? 'منتهية' : 'بعد ' . $c['idDays'] . ' يوماً' }}</span>@endif
                        @if (! $c['userId'])
                            @if ($tFull && ! isset($c['hid']['userId']))<span class="bdg wn" title="لا حساب في النظام">بلا حساب</span>@endif
                        @elseif ($c['userId'] !== auth()->id())
                            {{-- بابٌ ثانٍ للمراسلة: الدليلُ يعرف من هو، فلا يُبحث عنه في قائمةٍ ثانية --}}
                            <a class="btn ghost xs" href="{{ route('dm.thread', $c['userId']) }}" title="راسِل {{ $c['name'] }}">💬 راسِله</a>
                        @endif
                    </footer>
                </article>
            @endforeach
        </div>
    </section>
@empty
    <div class="card"><div class="empty"><span class="big">👥</span>لا موظفين في نطاقك بعد</div></div>
@endforelse
<script @cspNonce src="{{ asset('js/pages-people.js') }}?v={{ config('hub.version') }}" defer></script>

<details class="pe-how"><summary>من أين يأتي هذا الوجه؟</summary>
    <p><b>الصورة الشخصية</b> تُرفع من صفحة الموظف في لوحة الوثائق بنوع «الصورة الشخصية». و<b>اكتمال الملف</b> يُحسب على الوثائق الإلزامية وحدها، و<b>المهارات والشهادات</b> من وحدتها مربوطةً بالموظف. والراتب لا يظهر لمن حجبه دورُه.</p>
</details>
@endsection
