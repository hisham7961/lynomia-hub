@extends('layouts.app')
@section('title', 'مساحة العمل التقنية')
@section('content')
{{-- مساحةُ العمل التقنية (الطور H · WP-H.3 · §37–38) — توسيعٌ لمساحة /w/digital:
     تبويباتٌ تجمع وحداتِ البنية القائمة بعدّاداتها المنطَّقة، وتحليلاتِ محرّك
     DigitalAssets المخبّأ (نصفُ قطر الانفجار وصحةُ الخزنة) — تجميعٌ لا إعادةُ حساب.
     والأسرارُ مراجعُ: عنوانٌ ونوعٌ فقط، والقيمةُ خلف revealSecret + step-up. --}}
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><a href="{{ route('workspace', 'digital') }}">التقنية والبنية الرقمية</a><span aria-hidden="true">‹</span><b>مساحة العمل التقنية</b></nav>
        <h2>🛠️ مساحة العمل التقنية</h2>
        <div class="sub">الخوادمُ والقواعدُ والنطاقاتُ والحساباتُ والخزنة، وما يسقط معها إن سقطت</div>
    </div>
    <div class="crow">
        <a class="btn ghost sm" href="{{ route('digital.assets') }}">🔐 مركز الأصول الرقمية</a>
        <a class="btn ghost sm" href="{{ route('tech.workspace') }}?fresh=1&tab={{ $tab }}">🔄 أعد الفحص</a>
    </div>
</div>

@php
    $v = $d['vault'];
    $infraA = $d['infra'];
    $mailA = $d['mail'];
    $blastSum = (int) collect($infraA)->sum('blast');
@endphp

{{-- مؤشراتُ المحرّك — أرقامُ DigitalAssets نفسُها (data-tw تُثبتها الاختبارات قيمةً قيمةً) --}}
<section class="tc-core">
    <div class="{{ $blastSum > 3 ? 't-wn' : 't-ok' }}"><span>نصفُ قطر البنية</span><b data-tw="infra-blast">{{ $blastSum }}</b><small><span data-tw="infra-items">{{ count($infraA) }}</span> خادماً وقاعدةً مرصودة</small></div>
    <div class="t-g"><span>بريدٌ يعتمد عليه غيرُه</span><b data-tw="mail-boxes">{{ count($mailA) }}</b><small>سقوطُه يُسقط ما بُني عليه</small></div>
    <div class="{{ count($v['weak']) || count($v['reused']) ? 't-wn' : 't-ok' }}"><span>أسرارُ الخزنة</span><b data-tw="vault-total">{{ $v['total'] }}</b><small><span data-tw="vault-weak">{{ count($v['weak']) }}</span> ضعيفة · <span data-tw="vault-reused">{{ count($v['reused']) }}</span> قيمةً مكرَّرة</small></div>
    <div class="{{ count($v['stale']) ? 't-wn' : 't-ok' }}"><span>بلا تدويرٍ ستةَ أشهر</span><b data-tw="vault-stale">{{ count($v['stale']) }}</b><small><span data-tw="vault-orphan">{{ count($v['orphan']) }}</span> يتيمةً بلا ربط</small></div>
</section>

@include('partials.cc.tabs', ['tabs' => $tabs, 'active' => $tab])

{{-- بطاقةُ وحدةٍ واحدة: عدّادٌ منطَّق (hub_scope) ودخولٌ للقارئ القائم /m/{key} --}}
@php
    $twCard = function (string $mk) use ($counts) {
        $def = hub_mod($mk);
        if (! $def) return '';
        $look = hub_mod_look($mk);
        return '<a href="' . route('m.index', $mk) . '" class="unit" style="--st:' . e($look['color']) . '">'
             . '<i aria-hidden="true">' . $look['icon'] . '</i>'
             . '<b>' . number_format($counts[$mk] ?? 0) . '</b>'
             . '<span>' . e($def['label']) . '</span></a>';
    };
@endphp

@if ($tab === 'overview')
    {{-- كلُّ وحدات البنية المرئيّة — عدّاداتٌ منطَّقةٌ ودخولٌ مباشر --}}
    <div class="tc-rack">
        <div>
            @forelse ($allModules as $mk){!! $twCard($mk) !!}@empty
                <div class="sub" style="padding:12px">لا وحدةَ بنيةٍ مرئيّةً لهذا الحساب — التحليلاتُ وحدَها متاحة.</div>
            @endforelse
        </div>
    </div>
@elseif ($tab === 'analytics')
    {{-- التحليلات: نصفُ قطر الانفجار (بنيةً وبريداً) — من المحرّك المخبّأ --}}
    @php $bMax = max(1, (int) collect($infraA)->max('blast'), (int) collect($mailA)->max('blast')); @endphp
    <div class="tc-blast">
        <section><h3>ما يعتمد على كل خادمٍ وقاعدة</h3>
            <ul>
                @forelse ($infraA as $x)
                    <li class="{{ $x['blast'] > 3 ? 't-bad' : ($x['blast'] ? 't-wn' : 't-g') }}" style="--r:{{ round($x['blast'] / $bMax, 2) }}"><i><b>{{ $x['blast'] }}</b></i>
                        <div><a href="{{ route('m.show', [$x['module'], $x['id']]) }}">{{ $x['name'] }}</a><small>{{ $x['kind'] }}{{ isset($x['env']) && $x['env'] ? ' · ' . $x['env'] : '' }}</small>
                        <p>@forelse ($x['deps'] as $k => $n){{ $k }}: {{ $n }}@if (! $loop->last) · @endif @empty لا شيء مرتبطٌ به @endforelse</p></div></li>
                @empty<li class="nil">لا خوادم ولا قواعد مرصودة</li>
                @endforelse
            </ul></section>
        <section><h3>ما يسقط مع كل بريد</h3>
            <ul>
                @forelse ($mailA as $m)
                    <li class="{{ $m['blast'] > 3 ? 't-bad' : 't-wn' }}" style="--r:{{ round($m['blast'] / $bMax, 2) }}"><i><b>{{ $m['blast'] }}</b></i>
                        <div><a class="mono ltr" href="{{ route('m.show', ['emails', $m['id']]) }}">{{ $m['address'] }}</a>
                        @unless ($m['twofa'])<span class="bdg bad">بلا تحقّق ثنائي</span>@endunless
                        <p>{{ count($m['logins']) }} دخول · {{ count($m['recovers']) }} استرداد · {{ count($m['vaults']) }} سرّ</p></div></li>
                @empty<li class="nil">لا صندوقَ بريدٍ يعتمد عليه شيءٌ بعد</li>
                @endforelse
            </ul></section>
    </div>
    <section class="tc-plain"><h3>أسرارٌ مكرَّرة <small>{{ count($v['reused']) }} · المقارنةُ على بصماتٍ داخل الخادم — لا تخرج قيمةٌ ولا تُخزَّن بصمة</small></h3>
        <ul class="hops">
            @forelse ($v['reused'] as $g)
                <li>@foreach ($g as $x)<a href="{{ route('m.show', ['vault', $x['id']]) }}">{{ \Illuminate\Support\Str::limit($x['title'], 28) }}</a>@if (! $loop->last)<span aria-hidden="true">≡</span>@endif @endforeach
                    <small>{{ count($g) }} مداخل بنفس السرّ — دوّرها جميعاً</small></li>
            @empty<li>لا تكرار</li>
            @endforelse
        </ul></section>
@else
    {{-- تبويبُ مجموعةِ وحدات: بطاقاتُها المنطَّقة --}}
    <div class="tc-rack">
        <div>
            @foreach ($tabModules as $mk){!! $twCard($mk) !!}@endforeach
        </div>
    </div>

    @if ($tab === 'vault')
        {{-- صحةُ الخزنة — مراجعُ فقط: عنوانٌ ونوع؛ الكشفُ خلف منفذه المسجَّل --}}
        <div class="tc-locks">
            @foreach ([['weak', 'أسرارٌ ضعيفة', 'لا ضعفَ مرصوداً', ''], ['stale', 'بلا تدويرٍ ستةَ أشهر', 'كلُّها محدَّثة', ''], ['orphan', 'أسرارٌ يتيمة', 'كلُّها مربوطة', 'لا يُدرى ما يفتحه: بلا شركةٍ ولا مشروعٍ ولا تطبيقٍ ولا خادم']] as [$lk, $ll, $ln, $lw])
                <section class="{{ count($v[$lk]) ? 't-wn' : 't-ok' }}">
                    <h3><b>{{ count($v[$lk]) }}</b> {{ $ll }}@if ($lw)<small>{{ $lw }}</small>@endif</h3>
                    <ul>
                        @forelse ($v[$lk] as $x)
                            <li><a href="{{ route('m.show', ['vault', $x['id']]) }}">{{ \Illuminate\Support\Str::limit($x['title'], 40) }}</a>@if ($lk === 'weak')<small>{{ $x['type'] ?: '—' }}</small>@elseif ($lk === 'stale')<small>منذ {{ $x['days'] }} يوماً</small>@endif</li>
                        @empty<li class="tc-none">{{ $ln }}</li>
                        @endforelse
                    </ul>
                </section>
            @endforeach
        </div>
        <p class="tc-say">🔏 الأسرارُ هنا مراجعُ لا قيَم — والكشفُ من صفحة السرّ وحدَها بأثرٍ مسجَّل وتحقّقٍ مشدَّد.</p>
    @endif
@endif
@endsection
