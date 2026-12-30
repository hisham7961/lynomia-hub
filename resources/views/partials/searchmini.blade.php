@php $dests = $dests ?? []; $acts = $acts ?? []; $flat = $flat ?? []; $recents = $recents ?? []; @endphp
@php
    // الأيقونةُ جزءٌ من تسمية الوجهة («🏠 لوحة التحكم») — تُفصل لتُرسَم في خانتها
    $gIco = function (string $t): array { return preg_match('/^([^\p{L}\p{N}\s]+)\s*(.+)$/u', $t, $m) ? [$m[1], $m[2]] : ['📄', $t]; };
    $canAsk = \App\Support\Ai\Ask\AskPolicy::canAsk(auth()->user());
@endphp
@if ($q === '' && (count($dests) || count($acts) || count($recents)))
    <div class="gitem sub ghint">اكتب للبحث في كل شيء أو اطرح سؤالاً — ↑↓ للتنقل وEnter للفتح</div>
@endif
@foreach ($recents as $r)
    <a class="gitem" role="option" href="{{ $r['u'] }}"><span class="gi" aria-hidden="true">🕘</span> {{ \Illuminate\Support\Str::limit($r['t'], 40) }}<span class="sub">{{ $r['l'] }}</span></a>
@endforeach
@foreach ($dests as $d)
    @php [$gi, $gt] = $gIco($d['t']); @endphp
    <a class="gitem" role="option" href="{{ $d['u'] }}"><span class="gi" aria-hidden="true">{{ $gi }}</span> {{ $gt }}<span class="sub">صفحة</span></a>
@endforeach
@foreach ($acts as $a)
    <a class="gitem" role="option" href="{{ $a['u'] }}"><span class="gi" aria-hidden="true">➕</span> {{ $a['t'] }} — سجل جديد<span class="sub">إجراء</span></a>
@endforeach
@if (count($flat))
    @foreach ($flat as $r)
        <a class="gitem" role="option" href="{{ route('m.show', [$r['module'], $r['id']]) }}">
            <span class="gi" aria-hidden="true">{{ hub_mod_look($r['module'])['icon'] }}</span> {{ \Illuminate\Support\Str::limit($r['name'], 40) }}<span class="sub">{{ $r['label'] }}</span>
        </a>
    @endforeach
    <a class="gitem all" role="option" href="{{ route('search', ['q' => $q]) }}">كل النتائج ←</a>
@elseif (! empty($partial))
    {{-- البحثُ السريعُ بلغ ميزانيّتَه قبل أن يمرّ على كلِّ شيء — فلا «لا نتائج» كاذبة --}}
    <a class="gitem all" role="option" href="{{ route('search', ['q' => $q]) }}" data-search-partial>⏱️ لم يكتمل البحثُ السريع — ابحث في كل شيء ←</a>
@elseif (! count($dests) && ! count($acts) && mb_strlen($q) >= 2)
    <div class="gitem sub">لا نتائج لـ«{{ $q }}»</div>
@endif
{{-- وما ليس صفحةً ولا سجلّاً سؤالٌ: يُملأ في «اسأل Hub» ولا يُرسَل وحدَه --}}
@if ($canAsk && mb_strlen($q) >= 3)
    <a class="gitem askit" role="option" href="{{ route('ask.index', ['q' => $q]) }}"><span class="gi" aria-hidden="true">✨</span> اسأل Hub: «{{ \Illuminate\Support\Str::limit($q, 44) }}»</a>
@endif
