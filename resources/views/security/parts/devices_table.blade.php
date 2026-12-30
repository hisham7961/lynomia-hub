{{-- (WP-4.4) رفُّ ثقة الأجهزة — يتوقع: $rows (مُرقَّماً)، $emailMode، $ipMasked،
     $isOwner، $t. المحذوفُ ناعماً (المُبطَل) يُعرض بوسمه، و«مريب» وسمٌ مشتقٌّ من
     ذاكرة user_ips لا من بصمةٍ جديدة. لا يُعرض cookie_hash أبداً — سرُّ هويةٍ. --}}
<ul class="se-shelf big">
    @forelse ($rows as $dev)
        <li class="{{ $dev->revokedState ? 'off' : '' }}">
            @include('security.parts.dev', ['ua' => $dev->label . ' ' . $dev->platform, 'st' => $dev->revokedState ? 'off' : ($dev->trust === 'موثوق' ? 'ok' : 'wait')])
            <b>{{ $dev->uname ?? '—' }}</b>
            @if ($emailMode !== 'hide' && $dev->uemail)<bdi class="mono se-ml">{{ $emailMode === 'mask' ? \App\Support\Security\SecurityFindings::maskPII($dev->uemail) : $dev->uemail }}</bdi>@endif
            <span class="se-st">{{ $dev->revokedState ? 'مُبطَل' : ($dev->trust === 'موثوق' ? 'موثوق' : 'معلّق') }}@if ($dev->suspicious) <em class="wn" title="معلّقٌ آخرُ عنوانه غيرُ مألوفٍ لصاحبه">مريب</em>@endif</span>
            <p>{{ $dev->label ?: '—' }}@if ($dev->platform)<br>{{ $dev->platform }}@endif<br>
                @if ($ipMasked)‹عنوان محجوب›
                @else<bdi class="mono ltr">{{ $dev->first_ip ?: '—' }}</bdi>@if ($dev->last_ip && $dev->last_ip !== $dev->first_ip) ← <bdi class="mono ltr">{{ $dev->last_ip }}</bdi>@endif @endif</p>
            <p>أول ظهور {{ $dev->first_seen_at ? \Illuminate\Support\Carbon::parse($dev->first_seen_at)->diffForHumans() : '—' }}<br>آخر ظهور {{ $dev->last_seen_at ? \Illuminate\Support\Carbon::parse($dev->last_seen_at)->diffForHumans() : '—' }}</p>
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => $t !== '' ? 'لا أجهزة في هذه الفئة' : 'لا أجهزة مسجَّلة بعد — تُنشأ صفوفُها مع الدخول'])</li>
    @endforelse
</ul>
