@extends('layouts.app')
@section('title', 'مركز التواصل')
@section('content')
@php
    use App\Models\Conversation;
    $roleLabels = ['owner' => 'مالك', 'moderator' => 'مشرف', 'member' => 'عضو', 'guest' => 'ضيف'];
    $presenceLabel = ['online' => 'متصل الآن', 'recent' => 'نشطٌ حديثاً', 'away' => 'بعيد', 'offline' => 'غير متصل'];
    $presenceDot = ['online' => 'on', 'recent' => 'rec', 'away' => 'away', 'offline' => 'off'];
    $selType = $selected['type'] ?? null;
    $selId   = $selected['id'] ?? null;
    $isActive = fn ($type, $id) => $selType === $type && (string) $selId === (string) $id;
@endphp

<div class="collab">

    {{-- ═══════════ اللوحُ اليسار: السكّة (البدءُ في RTL) ═══════════ --}}
    <aside class="cx-rail" aria-label="قوائمُ التواصل">
        <div class="cx-name">
            <h2>مركز التواصل</h2>
            @if (($rail['unreadTotal'] ?? 0) > 0)
                <span class="nbdg" title="غير مقروء">{{ $rail['unreadTotal'] }}</span>
            @endif
        </div>

        {{-- ➕ إنشاء (§9) — فعلٌ أساسيٌّ بارز: يفتح خياراتِ الإنشاء **داخلَ** المركز
             (لوحُ الإنشاء في المنتصف)، مُنطَّقةً بالصلاحية. قائمةٌ منسدلةٌ بلا اعتماديّة. --}}
        <div class="cx-create">
            <details class="cx-menu">
                <summary class="cx-newbtn">➕ إنشاء</summary>
                <div class="cx-menupop" role="menu" aria-label="إنشاءُ جديد">
                    <a role="menuitem" href="{{ route('collab.center', ['new' => 'dm']) }}">✉️ رسالة جديدة</a>
                    <a role="menuitem" href="{{ route('collab.center', ['new' => 'group']) }}">👥 مجموعة جديدة</a>
                    <a role="menuitem" href="{{ route('collab.center', ['new' => 'channel']) }}"># قناة جديدة</a>
                    <a role="menuitem" href="{{ route('collab.center', ['new' => 'pchannel']) }}">🔒 قناة خاصّة</a>
                </div>
            </details>
        </div>

        {{-- وجهاتُ التواصل الأساسيّة (§8/§19/§20/§21) — الانتباه/الاكتشاف/المحفوظات/البحث
             وجهاتٌ واضحةٌ لا يحتاج المستخدمُ معرفةَ مسارها، ولا بحثاً عامّاً للوصولِ إليها. --}}
        <nav class="cx-nav" aria-label="وجهات التواصل">
            <a class="cx-navi {{ $selType === 'attention' ? 'on' : '' }}" @if ($selType === 'attention') aria-current="page" @endif href="{{ route('collab.attention') }}">🔔 الانتباه والإشارات</a>
            <a class="cx-navi" href="{{ route('conversations.directory') }}">🧭 اكتشف القنوات</a>
            <a class="cx-navi" href="{{ route('saved.index') }}">🔖 المحفوظات</a>
            <a class="cx-navi" href="{{ route('search.messages') }}">🔎 بحثُ الرسائل</a>
        </nav>

        @php
            $section = function ($title, $icon, $items) use ($isActive, $presenceDot) {
                if (! count($items)) return;
                echo '<div class="cx-sec"><div class="cx-sech">' . $icon . ' ' . e($title) . '</div>';
                foreach ($items as $it) {
                    // الغرفةُ والقناةُ كلتاهما تُختاران بـ ?c= (النوعُ في التحديد channel)؛
                    // المجموعةُ group؛ المحادثةُ dm بمعرّفِ الطرف.
                    $active = $it['kind'] === 'dm'
                        ? $isActive('dm', $it['other_id'])
                        : $isActive($it['kind'] === 'group' ? 'group' : 'channel', $it['id'] ?? null);
                    echo '<a class="cx-row' . ($active ? ' on' : '') . '" href="' . e($it['url']) . '"' . ($active ? ' aria-current="page"' : '') . '>';
                    if ($it['kind'] === 'dm') {
                        $dot = $presenceDot[$it['presence']] ?? 'off';
                        echo '<span class="cx-ava h-' . \App\Support\Platform\Modules\Face::HUES[crc32((string) $it['other_id']) % 8] . '">' . e(mb_substr($it['title'], 0, 1)) . '<span class="cx-dot ' . $dot . '"></span></span>';
                    } else {
                        $glyph = $it['kind'] === 'group' ? '👥' : ($it['kind'] === 'room' ? '📁' : '#');
                        echo '<span class="cx-gl">' . $glyph . '</span>';
                    }
                    echo '<span class="cx-tt">' . e($it['title']);
                    // شارةُ جمهورِ الغرفة — تمييزٌ لا يُخطَأ بين الداخليّ والعميل (المرحلة ٧)
                    if ($it['kind'] === 'room') {
                        $client = in_array($it['audience'] ?? '', ['client', 'both'], true);
                        echo '<span class="cx-aud ' . ($client ? 'cl' : 'in') . '">' . ($client ? '👥 عميل' : '🔒 داخليّة') . '</span>';
                    }
                    echo '</span>';
                    if (($it['unread'] ?? 0) > 0) echo '<span class="nbdg">' . (int) $it['unread'] . '</span>';
                    echo '</a>';
                }
                echo '</div>';
            };
            // «غير المقروء» مشتقٌّ — عرضٌ فقط (لا عزلٌ ثانٍ)
            $unreadItems = array_values(array_filter(
                array_merge($rail['channels'], $rail['rooms'], $rail['groups'], $rail['dms']),
                fn ($i) => ($i['unread'] ?? 0) > 0
            ));
        @endphp

        @php
            $section('المفضّلة', '⭐', $rail['favorites']);
            $section('غير المقروء', '🔵', $unreadItems);
            $section('القنوات', '#️⃣', $rail['channels']);
            $section('غرفُ المشاريع', '📁', $rail['rooms']);
            $section('المجموعات', '👥', $rail['groups']);
            $section('المحادثاتُ المباشرة', '✉️', $rail['dms']);
        @endphp

        @if (! count($rail['channels']) && ! count($rail['rooms']) && ! count($rail['groups']) && ! count($rail['dms']))
            <div class="empty"><span class="big">💬</span>
                لا محادثاتٍ بعد — اكتشف قناةً أو ابدأ رسالة</div>
        @endif
    </aside>

    {{-- ═══════════ اللوحُ الأوسط: الخيطُ المختار / الانتباه / لوحُ الإنشاء ═══════════ --}}
    <main class="cx-center" aria-label="المحادثة">
        @if ($selType === 'attention')
            @include('collaboration._attention')
        @elseif (! empty($create))
            @include('collaboration._create')
        @elseif ($selType === null)
            @include('collaboration._empty')
        @elseif ($selType === 'dm')
            @include('collaboration._dm')
        @else
            @include('collaboration._conversation')
        @endif
    </main>

    {{-- ═══════════ اللوحُ اليمين: السياق (النهايةُ في RTL) ═══════════ --}}
    <aside class="cx-ctx" aria-label="السياق">
        @if ($selType === 'dm')
            @include('collaboration._ctx_dm')
        @elseif (in_array($selType, ['channel', 'group'], true))
            @include('collaboration._ctx_conversation')
        @elseif ($selType === 'attention')
            <p class="tk-hint">الانتباهُ يجمع الإشاراتِ إليك (@) والردودَ على تعليقاتك — من محرّكِ الإشعاراتِ نفسِه. افتح أيَّ عنصرٍ للانتقالِ إلى سياقه.</p>
        @elseif (! empty($create))
            <p class="tk-hint">تُنشئ هنا رسالةً أو مجموعةً أو قناة — كلُّه داخلَ المركز. من لا تختاره يبقى خارجَ المحادثة.</p>
        @else
            <p class="tk-hint">اختر محادثةً لعرضِ سياقها هنا — المشاركون والمثبّتاتُ والملفّات.</p>
        @endif
    </aside>
</div>

@endsection
