{{-- ═══════════ الانتباه والإشارات (§19) ═══════════
     الإشاراتُ إليك (@) والردودُ على تعليقاتك — **من محرّكِ الإشعاراتِ القائم**
     (HubNotification بنوعِ mention/reply) لا محرّكٍ ثانٍ. فتحُ العنصرِ يقرأه وينقلك لسياقه. --}}
@php $kindGlyph = ['mention' => '💬', 'reply' => '↩️']; $kindLabel = ['mention' => 'إشارة إليك', 'reply' => 'ردٌّ على تعليقك']; @endphp

<div class="cv-thread cx-att">
    <div class="cv-head">
        <h2>الانتباه والإشارات</h2>
        <span class="bdg g" title="على هذه الصفحة">{{ $attention->total() }}</span>
    </div>

    @forelse ($attention as $n)
        <a class="cx-attrow {{ $n->read ? '' : 'unr' }}" href="{{ route('notifications.go', $n->id) }}">
            <span class="cx-attg" aria-hidden="true">{{ $kindGlyph[$n->kind] ?? '🔔' }}</span>
            <span class="cx-attbody">
                <span class="cx-atttop">
                    <span class="bdg">{{ $kindLabel[$n->kind] ?? $n->kind }}</span>
                    <time>{{ $n->created_at?->diffForHumans() }}</time>
                    @unless ($n->read)<span class="cx-attdot" title="غير مقروء" aria-label="غير مقروء"></span>@endunless
                </span>
                <span class="cx-atttext">{{ \Illuminate\Support\Str::limit($n->text, 160) }}</span>
            </span>
            <span class="cx-attgo" aria-hidden="true">←</span>
        </a>
    @empty
        <div class="empty">
            <span class="big">🔕</span>
            <div>لا إشاراتٍ ولا ردودٍ بعد.</div>
            <div class="sub">حين يذكرك زميلٌ (@) أو يردّ على تعليقك، يظهر هنا.</div>
        </div>
    @endforelse

    @if ($attention->hasPages())
        <div class="cv-foot">{{ $attention->links('partials.pagination_simple') }}</div>
    @endif
</div>

