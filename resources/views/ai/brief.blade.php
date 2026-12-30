@extends('layouts.app')
@section('title', 'موجز الأسبوع')
@section('content')
<div class="tk-top"><h2>موجز الأسبوع</h2><p>{{ $brief ? 'أسبوع ' . $brief->week . '، من ' . $brief->signals . ' تنبيهاً، بُني ' . $brief->generated_at : 'خمسةُ أمورٍ على الأكثر تحتاج قرارَك' }}</p> <span class="bdg i">🤖 ذكاء اصطناعي</span>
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
    @if ($brief->status !== 'ok')<div class="tk-note wn"><b>آخرُ محاولةٍ تعذّرت</b> {{ $brief->error_code }}</div>@endif
    {{-- صفحةٌ أولى: الأوّلُ عنوانٌ رئيس، والبقيّةُ أعمدة --}}
    <ol class="br-front">
    @foreach ($items as $i => $it)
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
@endif
<details class="tk-more"><summary>من أين يُبنى؟</summary><p>من تنبيهات النظام واقتراحات الذكاء والتزاماتٍ مُصعَّدة ومؤشّراتٍ خارج الهدف ومخاطرِ المشاريع. يُبنى صباحَ كلِّ أحد.</p></details>
@endsection
