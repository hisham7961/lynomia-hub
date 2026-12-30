{{-- (WP-4.4) رفُّ الجلسات أجهزةً — يتوقع: $rows (مُرقَّماً)، $emailMode (''|mask|hide)،
     $ipMasked، $isOwner. البريدُ والعنوانُ لغير المالك مطموسان إلزاماً (critic #9)،
     والمتصفّح/النظام من Devices::describe الواحد — لا محلِّلَ UA ثانياً. --}}
<ul class="se-shelf big">
    @forelse ($rows as $ses)
        <li class="{{ $ses->revoked ? 'off' : '' }}">
            @include('security.parts.dev', ['ua' => $ses->device, 'st' => $ses->revoked ? 'off' : ($ses->live ? 'live' : 'idle')])
            <b>{{ $ses->uname ?? '—' }}</b>
            @if ($emailMode !== 'hide' && $ses->uemail)<bdi class="mono se-ml">{{ $emailMode === 'mask' ? \App\Support\Security\SecurityFindings::maskPII($ses->uemail) : $ses->uemail }}</bdi>@endif
            <span class="se-st">{{ $ses->revoked ? 'مُنهاة' : ($ses->live ? 'نشطة الآن' : 'خاملة') }}@if ($ses->mine) · جلستك@endif</span>
            <p title="{{ $ses->device }}">{{ $ses->browser ?: '—' }}<br>
                @if (! $ses->ip)بلا عنوان@elseif ($ipMasked)‹عنوان محجوب›@else<bdi class="mono ltr">{{ $ses->ip }}</bdi>@endif
                @if ($ses->unusual)<em class="wn" title="عنوانٌ لم يألفه صاحبُ الجلسة في ذاكرة العناوين">غير معتادة</em>@endif</p>
            <p>بدأت {{ $ses->started_at ? \Illuminate\Support\Carbon::parse($ses->started_at)->diffForHumans() : '—' }}<br>آخر ظهور {{ $ses->last_seen_at ? \Illuminate\Support\Carbon::parse($ses->last_seen_at)->diffForHumans() : '—' }}<br>العمر {{ $ses->age }}</p>
            @if (! empty($ses->revoked_at ?? null))
                <p>أُنهيت {{ \Illuminate\Support\Carbon::parse($ses->revoked_at)->diffForHumans() }}@if (! empty($ses->revoke_reason ?? null))<br>{{ $ses->revoke_reason }}@endif</p>
            @elseif ($ses->revoked)<p>خروجٌ طوعيّ</p>@endif
            <div class="se-act">
                @if ($isOwner && ! $ses->revoked && ! $ses->mine)
                    <form method="POST" action="{{ route('security.session.revoke', $ses->id) }}"
                          data-confirm="إنهاء هذه الجلسة؟ يخرج الجهاز عند أول طلب، ورمز «تذكّرني» يُدوَّر.">
                        @csrf<button class="btn ghost xs dn">أنهِ الجلسة</button>
                    </form>
                @endif
                @if ($isOwner && $ses->user_id)
                    {{-- بابُ «إنهاء الباقي» (§18): كلُّ جلسات صاحب هذا الصفّ عدا جلسة المنفّذ — بتصعيدِ هويةٍ داخل الفعل --}}
                    <form method="POST" action="{{ route('security.user.revokeothers', $ses->user_id) }}"
                          data-confirm="إنهاء كل جلسات «{{ $ses->uname ?? 'هذا المستخدم' }}» عدا جلستك الحالية؟">
                        @csrf<button class="btn ghost xs">أنهِ الباقي</button>
                    </form>
                @endif
            </div>
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => ($u !== '' || $fip !== '' || $state !== '') ? 'لا جلسات بهذه التصفية في المدى المحدَّد' : 'لا جلسات في هذا المدى — جرّب مدىً أوسع'])</li>
    @endforelse
</ul>
