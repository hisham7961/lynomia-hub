@extends('layouts.app')
@section('title', 'تشخيص الذكاء الاصطناعي')
@section('content')

{{-- ═══ التشخيص — أينَ انقطع الخيط (المرحلة ٢ · W8 · §١١) ═══
     «401» رسالةٌ صحيحةٌ عديمةُ النفع: أمفتاحُ البوّابةِ خاطئٌ أم اعتمادُ
     المزوّدِ عندها؟ الرمزُ واحدٌ والإصلاحُ مختلفٌ تماماً. --}}

<div class="tk-top"><h2>التشخيص</h2><p>أوّلُ حلقةٍ مقطوعةٍ تُوقِف القراءة</p></div>

@include('ai._sections')

{{-- ═══ شجرةُ القرار ═══ --}}
<section class="ck-chain">
    <h3>سلسلةُ الاعتماد</h3>
    <ol>
    @foreach ($chain as $link)
        <li class="{{ $link['state'] }}">
            <i aria-hidden="true">{{ $link['state'] === 'ok' ? '✓' : ($link['state'] === 'broken' ? '✕' : '؟') }}</i>
            <div><span class="ck-st">{{ $link['state'] === 'ok' ? 'سليم' : ($link['state'] === 'broken' ? 'مقطوع' : 'غيرُ معلوم') }}</span>
                <b>{{ $link['label'] }}</b>
                <div class="sub mut">{!! e($link['why']) !!}</div>
                @if ($link['fix'])
                    <div class="sub"><b>الإصلاح:</b> {{ $link['fix'] }}</div>
                @endif
            </div>
            @if ($link['halts'])
                <span class="bdg wn">تقف القراءةُ هنا</span>
            @endif
            @if ($link['route'] && $link['state'] !== 'ok')
                <a class="btn p sm" href="{{ route($link['route']) }}">افتح</a>
            @endif
        </li>
    @endforeach
    </ol>
</section>

{{-- ═══ التصالحُ مع البوّابة (W9 · §١٧) ═══
     قاعدتان مستقلّتان تفترقان، والاستعادةُ الجزئيّةُ أوضحُ أبوابِ الافتراق:
     نماذجُ في سلسلةِ توجيهٍ لا وجودَ لها عند البوّابة. --}}
<div class="ai-form">
    <h3>التصالحُ مع البوّابة</h3>
    <div class="sub mut">
        نموذجٌ في Hub بلا نظيرٍ عند البوّابةِ يُوسَم <b>يتيماً</b> ويُستبعَد من
        التوجيهِ تلقائيّاً. <b>والتعافي آليٌّ كالوسم</b>: ما عاد يظهر يُرفَع عنه
        الوسمُ في التصالحِ التالي. <b>ولا يُستورَد نموذجٌ ولا يُحذَف صفّ.</b>
    </div>

    <div class="pv-do">
        <form method="POST" action="{{ route('ai.reconcile') }}">@csrf
            <button class="btn sm">🔍 معاينة <span class="mut">(لا تكتب)</span></button>
        </form>
        @if ($manage ?? true)
            <form method="POST" action="{{ route('ai.reconcile') }}">@csrf
                <input type="hidden" name="apply" value="1">
                <button class="btn sm">✍️ صالِح واكتب الوسم</button>
            </form>
        @endif
    </div>

    @if (! empty($recon))
        <div class="sub">
            <span class="bdg {{ $recon['applied'] ? 'ok' : 'wn' }}">
                {{ $recon['applied'] ? 'كُتب الوسم' : 'معاينةٌ — لم يُكتَب شيء' }}
            </span>
            <span class="mut mono ltr">{{ $recon['checked_at'] }}</span>
        </div>
        @if (! empty($recon['error']))
            <div class="sub"><b>{!! e($recon['error']) !!}</b></div>
        @endif

        <div class="cards">
            <div class="stat"><span class="ico bdg">🗂️</span>
                <b>{{ $recon['counts']['hub_models'] }} عندنا · {{ $recon['counts']['live_models'] }} تُعلنها البوّابة</b>
                <span>والمرجعُ ما تُعلنه هي لا ما نظنّه نحن.</span></div>
            <div class="stat"><span class="ico bdg {{ $recon['counts']['orphaned'] ? 'wn' : 'ok' }}">👻</span>
                <b>{{ $recon['counts']['orphaned'] }} يتيماً</b>
                <span>لا نظيرَ لها عند البوّابة — تُستبعَد من التوجيه.</span></div>
            <div class="stat"><span class="ico bdg ok">↩️</span>
                <b>{{ $recon['counts']['restored'] }} عاد</b>
                <span>ظهر ثانيةً فرُفع عنه الوسم.</span></div>
            <div class="stat"><span class="ico bdg {{ $recon['counts']['unregistered'] ? 'wn' : '' }}">➕</span>
                <b>{{ $recon['counts']['unregistered'] }} غيرُ مُسجَّلٍ عندنا</b>
                <span>باعتمادِنا عند البوّابةِ ولا صفَّ له — <b>يُبلَّغ ولا يُستورَد</b>.</span></div>
        </div>

        @foreach ([['orphaned', 'يتيمٌ'], ['restored', 'عاد'],
                   ['unregistered', 'غيرُ مُسجَّلٍ عندنا'], ['credential_gone', 'اعتمادٌ بلا أثرٍ في الخزنة']] as $pair)
            @continue (empty($recon[$pair[0]]))
            <div class="sub mut">
                <b>{{ $pair[1] }}:</b>
                @foreach ($recon[$pair[0]] as $n)<span class="mono ltr">{{ $n }}</span>@if(! $loop->last) · @endif @endforeach
            </div>
        @endforeach
    @endif
</div>

{{-- ═══ لماذا هذا النموذج (C-009) ═══ --}}
@if ($choices !== [])
<section class="ck-log" data-why-model>
    <h3>لماذا هذا النموذج؟</h3>
    <div class="sub mut">آخرُ نداءاتٍ لم يخدمها أوّلُ نموذجٍ في سلسلتها، وما منع كلَّ نموذجٍ قبلَه.</div>
    @foreach ($choices as $c)
        <div class="ck-row">
            <span class="bdg {{ $c['ok'] === true ? 'ok' : ($c['ok'] === false ? '' : 'wn') }}">{{ $c['ok'] === true ? 'أجاب' : ($c['ok'] === false ? 'أخفق' : 'لم يُغلق') }}</span>
            <span class="mut">{{ $c['feature'] }}</span>
            <b class="mono ltr">{{ $c['model'] }}</b>
            <span class="mut mono ltr">{{ $c['at'] ?? '—' }}</span>
            @foreach ($c['skipped'] as $k)<div class="sub">قبلَه <span class="mono ltr">{{ $k['model'] }}</span>: {{ $k['why'] }}</div>@endforeach
            <div class="sub mut">الطلب <span class="mono ltr">{{ $c['correlation'] }}</span></div>
        </div>
    @endforeach
</section>
@endif

{{-- ═══ آخرُ الفحوص — بعد المُطهِّرِ عند مصدرِها ═══ --}}
<section class="ck-log">
    <h3>آخرُ الفحوص <span class="mut">({{ count($probes) }})</span></h3>
    <div class="sub mut">
        <b>كلُّ رسالةِ خطأٍ هنا مرّت بمُطهِّرِ الأسرارِ عند كتابتِها</b> — ولا
        تُطمَس في العرضِ مرّةً ثانية.
    </div>

    @forelse ($probes as $p)
        <div class="ck-row">
            <span class="bdg {{ $p['up'] === true ? 'ok' : ($p['up'] === false ? '' : 'wn') }}">
                {{ $p['up'] === true ? 'ناجح' : ($p['up'] === false ? 'فاشل' : 'لم يُجرَّب') }}
            </span>
            <span class="mut">{{ $p['scope'] }}</span>
            <b>{{ $p['name'] }}</b>
            <span class="mut mono ltr">{{ $p['at'] ?? '—' }}</span>
            @if ($p['ms'] !== null)<span class="mut mono ltr">{{ $p['ms'] }}ms</span>@endif
            @if ($p['error'])
                <div class="sub mut mono ltr">{{ $p['error'] }}</div>
            @endif
        </div>
    @empty
        <div class="empty">
            <b>لا فحصَ نُفِّذ بعد.</b>
            <div class="sub">افحص البوّابةَ من الإعدادات، ثمّ افحص اعتمادَ مزوّدٍ ونموذجاً.</div>
        </div>
    @endforelse
</section>

@endsection
