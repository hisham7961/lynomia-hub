@extends('layouts.app')
@section('title', 'موجز الأسبوع')
@section('content')
<div class="tk-top"><h2>موجز الأسبوع</h2><p>@if ($brief)أسبوع <bdi>{{ $brief['week'] }}</bdi>، وفيه {{ \App\Support\Platform\Counted::of($brief['signals'], 'alert') }}، بُني <bdi>{{ $brief['built_at']?->format('Y-m-d H:i') }}</bdi>@else خمسةُ أمورٍ على الأكثر تحتاج قرارَك@endif</p>
    @if ($brief && $brief['phrased'])<span class="bdg i">🤖 صياغةُ النموذج</span>@endif
    <form method="POST" action="{{ route('ai.brief.refresh') }}">@csrf
        <button class="btn ghost sm">🔄 أعد بناءه الآن</button>
    </form>
</div>

@if (! $enabled)
    <div class="tk-note"><b>الجدولةُ مطفأة.</b> فعّل ai.exec_brief ليُبنى وحدَه كلَّ أحد — والزرُّ يعمل الآن على كلِّ حال.</div>
@endif

@if (! $brief)
    @include('partials.empty', ['text' => 'لم يُبنَ موجزٌ بعد.', 'icon' => '🗓️'])
@else
    @if ($brief['missing'] !== [])<div class="tk-note wn"><b>تعذّرت قراءةُ: {{ implode('، ', $brief['missing']) }}.</b> ما فيها غيرُ محسوبٍ هنا.</div>@endif
    @if ($brief['why'] !== null)<div class="tk-note"><b>بلا صياغةٍ من النموذج.</b> {{ $brief['why'] }}.@if ($brief['items'] !== []) فهذه تنبيهاتُ النظام نفسُها، الأشدُّ أوّلاً.@endif</div>@endif
    {{-- صفحةٌ أولى: الأوّلُ عنوانٌ رئيس، والبقيّةُ أعمدة --}}
    <ol class="br-front">
    @foreach ($brief['items'] as $i => $it)
        <li>
            <span class="br-n" aria-hidden="true">{{ $i + 1 }}</span>
            <h3>{{ $it['title'] }}</h3>
            @if (! empty($it['sev']))<span class="bdg {{ $it['sev'] === 'حرج' ? 'bad' : 'wn' }}">{{ $it['sev'] }}</span>@endif
            @if (! empty($it['why']))<p>لماذا الآن: {{ $it['why'] }}</p>@endif
            @if (! empty($it['decision']))<p class="br-do"><b>القرارُ المطلوب:</b> {{ $it['decision'] }}</p>@endif
            @foreach ($it['notes'] ?? [] as $note)<div class="sub"><span class="bdg wn">تنبيه من Hub</span> {{ $note }}</div>@endforeach
            @if (! empty($it['url']))<a class="btn p sm" href="{{ $it['url'] }}">افتح ↗</a>@endif
        </li>
    @endforeach
    </ol>
    @if ($brief['sections'] !== [])
    <h3 class="br-h">حالُ الأسبوع بالأرقام</h3>
    <div class="aq-fig br-sec"><dl>
    @foreach ($brief['sections'] as $s)
        <div><dt>{{ $s['label'] }}</dt><dd>
            @if ($s['state'] === 'failed')<span class="bdg wn">تعذّرت قراءتُه</span>
            @else
                @if ($s['says'])@if ($s['url'])<a href="{{ $s['url'] }}">{{ $s['says'] }}</a>@else{{ $s['says'] }}@endif @endif
                @if ($s['missing'] !== [])<span class="bdg wn">ينقصه: {{ implode('، ', $s['missing']) }}</span>@endif
                @if ($s['lines'] !== [])<ul>@foreach ($s['lines'] as $l)<li>@if ($l['url'])<a href="{{ $l['url'] }}">{{ $l['text'] }}</a>@else{{ $l['text'] }}@endif</li>@endforeach
                    @if ($s['more'] > 0)<li>وبقي {{ $s['more'] }}</li>@endif</ul>@endif
            @endif
        </dd></div>
    @endforeach
    </dl></div>
    @endif
@endif
<details class="tk-more"><summary>من أين يُبنى؟</summary><p>كلُّ قسمٍ يُحسب من شاشته وحدَه، ثم يصوغ النموذجُ الأمورَ الخمسةَ من تنبيهات النظام واقتراحات الذكاء والالتزامات المُصعَّدة والمؤشّرات ومخاطر المشاريع. وأرقامُ الربح والالتزامات وحالُ البيانات تُعرض هنا ولا تُرسل إليه. يُبنى صباحَ كلِّ أحد.</p></details>
@endsection
