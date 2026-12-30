{{-- شارةُ التغيّر (F-003): سهمٌ وإشارةٌ وكلمة، فيُقرأ الاتجاهُ بلا لونٍ ولقارئ الشاشة.
     $dir: up | down | flat، أو الفرقُ نفسُه عدداً. و$delta و$pct نصّان مُنسَّقان بإشارتهما (النسبةُ بلا «%»)، ويكفي أحدُهما.
     و$unit عملةُ الفرق أو وحدتُه. و$good (up | down) الجهةُ الأحسن: بلا هذا لا يُلوَّن شيءٌ ولا يُحكَم عليه، فالمصروفُ الزائدُ ليس خبراً ساراً. --}}
@php
    $chDir = is_numeric($dir ?? null) ? ['flat', 'up', -1 => 'down'][$dir <=> 0] : (in_array($dir ?? null, ['up', 'down'], true) ? $dir : 'flat');
    $chTone = $chDir === 'flat' || empty($good) ? '' : ($chDir === $good ? 'ok' : 'bad');
@endphp
<span class="chg {{ $chTone }}"><i aria-hidden="true">{{ ['up' => '▲', 'down' => '▼', 'flat' => '='][$chDir] }}</i><span class="vh">{{ ['up' => 'زاد', 'down' => 'نقص', 'flat' => 'بلا تغيّر'][$chDir] }}{{ ['ok' => '، وهو أحسن', 'bad' => '، وهو أسوأ', '' => ''][$chTone] }}</span>
    @if (($delta ?? null) !== null)<bdi dir="ltr">{{ $delta }}</bdi>@if (! empty($unit)) <small>{{ $unit }}</small>@endif @if (($pct ?? null) !== null)<bdi dir="ltr">({{ $pct }}%)</bdi>@endif
    @elseif (($pct ?? null) !== null)<bdi dir="ltr">{{ $pct }}%</bdi>@endif</span>
