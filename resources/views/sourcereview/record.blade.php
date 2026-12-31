@extends('layouts.app')
@section('title', $it['dataset_label'] . ' ' . $it['number'])
@section('content')
@php $dt = fn ($t) => $t === null ? 'غير معلوم' : $t->setTimezone(config('app.timezone'))->format('Y-m-d H:i'); @endphp
<div class="lx-head" style="--mh:var(--petrol)"><span class="lx-ico" aria-hidden="true">🧭</span>
    <div><h2>{{ $it['dataset_label'] }}: <bdi>{{ $it['number'] }}</bdi></h2><p>{{ $it['source_name'] }}، {{ $companyName }}</p></div><span class="spacer"></span>
    <a class="btn ghost" href="{{ route('sourcereview.index', ['company' => $it['company']]) }}">مراجعة المصادر</a></div>

@if ($it['asked'] > 0)<p class="sl-note">{{ \App\Support\Platform\Counted::of($it['asked'], 'question') }} عن ربطه بغيره بلا جواب، فما قد يكون هو نفسه في مصدر آخر لا يظهر هنا. <a href="{{ route('sourcereview.index', ['company' => $it['company'], 'tab' => 'questions', 'kind' => $it['asked_kind']]) }}">أسئلة الربط</a></p>@endif
@if ($it['sale'] !== null)
<section class="sl-why" aria-labelledby="rv-h1"><header><h3 id="rv-h1">بيع واحد، كما يراه كل من مرّ به</h3></header>
    <p class="sub">خمس كلمات عن المال نفسه، فلا تُجمع واحدة مع أخرى. يُعدّ البيع مرة واحدة بقيمة الطلب.</p>
    <ol class="rv-sale">
        @foreach ($it['sale']['words'] as $w)<li class="{{ $w['state'] }}"><b>{{ $w['label'] }}</b>
            @forelse ($w['amounts'] as $a)<strong><bdi>{{ $a['text'] }}</bdi></strong>@empty<em>{{ $w['state_label'] }}</em>@endforelse
            <small>@if ($w['amounts'] && $w['state'] !== 'told'){{ $w['state_label'] }}@if ($w['by'])، @endif @endif{{ implode('، ', $w['by']) }}</small></li>@endforeach
    </ol>
    @if ($it['sale']['others'])<p class="sub">والطلب نفسه في: @foreach ($it['sale']['others'] as $o)<a href="{{ route('sourcereview.record', ['dataset' => 'orders', 'source' => $o['source'], 'key' => $o['key']]) }}">{{ $o['name'] }}، <bdi>{{ $o['number'] }}</bdi></a>@if (! $loop->last)، @endif @endforeach. لا يُعدّ ثانية.</p>@endif
</section>
@endif

@if ($it['cases'])
<section class="sl-docs" aria-labelledby="rv-h2"><h3 id="rv-h2" class="rv-h">ما لا يتفق فيه</h3>
    <ol class="rv-cases">@foreach ($it['cases'] as $c)<li><div class="who"><a href="{{ route('sourcereview.case', $c['id']) }}">{{ $c['kind_label'] }}</a><small>{{ $c['state_label'] }}@if ($c['state'] !== 'settled')، {{ $c['reason_label'] }}@endif</small></div>
        @include('sourcereview._sides', ['c' => $c])<div class="gap">@if ($c['gap_text'] !== null)<b><bdi>{{ $c['gap_text'] }}</bdi></b>@endif</div></li>@endforeach</ol></section>
@endif

<section class="sl-src" aria-labelledby="rv-h3"><h3 id="rv-h3">كيف كان في كل وقت</h3>
    <p class="sub">الأحدث أولاً. ما قاله المصدر لا يُعدَّل: حالة جديدة تُضاف، وتبقى التي قبلها.</p>
    @foreach ($it['conflicts'] as $x)<p class="sl-note bad">قال المصدر شيئين مختلفين للحظة واحدة، <bdi dir="ltr">{{ $dt($x['at']) }}</bdi>، في: {{ implode('، ', $x['fields']) }}. تقوم التي قرأناها آخراً، والأخرى تحتها.</p>@endforeach
    <ol class="rv-past">
        @foreach ($it['states'] as $s)
        <li class="{{ $s['holds'] ? 'now' : '' }}"><header><b><bdi dir="ltr">{{ $dt($s['seen_at']) }}</bdi></b>@if ($s['holds'])<span class="bdg ok">القائمة الآن</span>@endif @if ($s['is_gone'])<span class="bdg wn">لم يعد عند مصدره</span>@endif
            <small>{{ $s['is_ours'] ? 'لم يقل المصدر متى، فالوقت وقت قراءتنا' : 'وقتها عند المصدر' }}. عرفناها <bdi dir="ltr">{{ $dt($s['taken_at']) }}</bdi> في قراءة «{{ $s['mode_label'] }}»</small></header>
            @if ($s['differences'])<dl>@foreach ($s['differences'] as $d)<div><dt>{{ $d['label'] }}</dt><dd>@if ($d['isHidden'])<span class="nil">تغيّر، ولا يظهر لدورك</span>@else @if ($d['was'] !== null)<s><bdi>{{ $d['was'] }}</bdi></s> @endif<bdi>{{ $d['is'] ?? 'أُزيل' }}</bdi>@endif</dd></div>@endforeach</dl>
            @elseif (! $s['is_gone'])<p class="sub">لا فرق في القيم عمّا قبلها.</p>@endif</li>
        @endforeach
    </ol>
    @include('partials.pagination', ['paginator' => $pages])
</section>
@endsection
