{{-- (WP-4.3) سلّمُ خطر الهويّة — يتوقع: $rows (مُرقَّماً)، $emailMode (''|mask|hide)،
     $isOwner. البريدُ لغير المالك مطموسٌ إلزاماً (critic #9)، والعناوينُ الشبكية
     لا تُعرض أصلاً — أعدادٌ لا قيم. الأفعالُ (فتحٌ/إنهاءُ جلسات/إيقافٌ من الملف)
     للمالك وحدَه ولا شيءَ منها تلقائيّ. الشريطُ مقطَّعٌ بنقاطِ العوامل نفسِها. --}}
@include('security.parts.sortbar', ['cols' => ['score' => 'الدرجة', 'name' => 'الحساب', 'login' => 'آخر دخول', 'failed' => 'فشل الدخول'], 'default' => 'score'])
<ol class="se-lad">
    @forelse ($rows as $ir)
        <li class="{{ $ir['tone'] }}">
            <div class="se-sc"><b>{{ $ir['score'] }}</b><span>{{ $ir['band'] }}</span></div>
            <div class="se-id"><b>{{ $ir['name'] }}</b>@if ($ir['is_owner'])<em>مالك</em>@endif
                @if ($emailMode !== 'hide')<bdi class="mono">{{ $emailMode === 'mask' ? \App\Support\Security\SecurityFindings::maskPII($ir['email']) : $ir['email'] }}</bdi>@endif
                <span>{{ $ir['role'] }}</span></div>
            <div class="se-why">
                @if ($ir['factors'])
                    <i aria-hidden="true">@foreach ($ir['factors'] as $irX)@if ($irX['points'] > 0)<s style="flex:{{ $irX['points'] }}"></s>@endif @endforeach</i>
                    <details><summary>{{ count($ir['factors']) }} {{ count($ir['factors']) > 2 && count($ir['factors']) < 11 ? 'عوامل' : 'عاملاً' }}</summary><ul>@foreach ($ir['factors'] as $irX)<li><bdi class="mono ltr">{{ $irX['points'] > 0 ? '+' : '' }}{{ $irX['points'] }}</bdi> {{ $irX['label'] }}</li>@endforeach</ul></details>
                @else<span>لا عوامل — حسابٌ هادئ</span>@endif
                @if ($ir['risky_flags'])<p>{{ implode('، ', $ir['risky_flags']) }}</p>@endif
            </div>
            <div class="se-when">
                @if ($ir['twofa'])بخطوتين@else<b title="بلا مصادقة بخطوتين">بلا 2FA</b>@endif @if ($ir['passkeys'])<span title="مفاتيح مرور WebAuthn">، {{ $ir['passkeys'] }} مفتاح مرور</span>@endif
                <br>{{ $ir['last_login_at'] ? 'دخل ' . $ir['last_login_at']->diffForHumans() : 'لم يدخل قط' }}@if ($ir['idle_tier']) (+{{ $ir['idle_tier'] }})@endif
                @if ($ir['failed30'])<br>{{ $ir['failed30'] }} فشل في ٣٠ يوماً@endif</div>
            @if ($isOwner)
                <div class="se-act">
                    <a class="btn ghost xs" href="{{ route('users.edit', $ir['id']) }}" title="الفتحُ والإيقافُ وتفعيل 2FA — كلُّها من ملف المستخدم">👤 الملف</a>
                    @if ($ir['live'])
                        <form method="POST" action="{{ route('security.user.revoke', $ir['id']) }}"
                              data-confirm="إنهاء كل جلسات «{{ $ir['name'] }}»؟">
                            @csrf<button class="btn ghost xs">🔌 أنهِ جلساته ({{ $ir['live'] }})</button>
                        </form>
                    @endif
                </div>
            @endif
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => 'لا حساباتَ في نطاقك — الخريطةُ تُحسب من المستخدمين النشطين'])</li>
    @endforelse
</ol>
