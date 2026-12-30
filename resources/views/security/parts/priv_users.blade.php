{{-- (WP-4.3) فئةٌ من فئات مراجعة الامتيازات — يتوقع: $rows (مُرقَّماً)، $cat،
     $findings (نتائجُ twofa_priv الحيّة بمفتاح المستخدم)، $emailMode، $isOwner.
     الإقرارُ عبر سكّة security_findings الواحدة (ق٤)؛ والإيقافُ من ملف المستخدم
     القائم (لا آليّةَ تعطيلٍ جديدة) — ولا شيءَ يُسحب تلقائياً. --}}
<ol class="se-lad">
    @forelse ($rows as $pv)
        <li class="{{ $pv['tone'] }}">
            <div class="se-sc" title="درجةُ خطر الهويّة"><b>{{ $pv['score'] }}</b><span>{{ $pv['band'] }}</span></div>
            <div class="se-id"><b>{{ $pv['name'] }}</b>@if ($pv['is_owner'])<em>مالك</em>@endif
                @if ($emailMode !== 'hide')<bdi class="mono">{{ $emailMode === 'mask' ? \App\Support\Security\SecurityFindings::maskPII($pv['email']) : $pv['email'] }}</bdi>@endif
                <span>{{ $pv['role'] }}، {{ ['all' => 'كل الشركات', 'company' => 'شركةٌ واحدة', 'proj' => 'مشروعٌ واحد', 'client' => 'عميلٌ واحد'][$pv['scope']] ?? $pv['scope'] }}{{ $pv['wide'] ? ' · بلا حصرِ شركات' : '' }}</span></div>
            <div class="se-why">
                @if ($pv['risky_flags'])<p>{{ implode('، ', $pv['risky_flags']) }}</p>@endif
                @if ($cat === 'unused' && ! empty($pv['unused_mods']))
                    <p>لم يستعمل ({{ count($pv['unused_mods']) }}): {{ implode('، ', array_slice($pv['unused_mods'], 0, 6)) }}{{ count($pv['unused_mods']) > 6 ? ' +' . (count($pv['unused_mods']) - 6) : '' }}</p>
                @endif
                @if ($pvFind = $findings[$pv['id']] ?? null)
                    <span class="bdg {{ ['open' => 'bad', 'acknowledged' => 'wn', 'resolved' => 'ok', 'ignored' => 'g'][$pvFind->status] ?? 'g' }}"
                          title="نتيجةٌ أمنية على سكّة الإقرار الواحدة">{{ \App\Support\Security\SecurityFindings::STATUSES[$pvFind->status] ?? $pvFind->status }}</span>
                @endif</div>
            <div class="se-when">@if ($pv['twofa'])بخطوتين@else<b>بلا 2FA</b>@endif<br>{{ $pv['last_login_at'] ? 'دخل ' . $pv['last_login_at']->diffForHumans() : 'لم يدخل قط' }}@if ($pv['idle_tier']) (+{{ $pv['idle_tier'] }})@endif</div>
            <div class="se-act">
                    @if ($isOwner)
                        <a class="btn ghost xs" href="{{ route('users.edit', $pv['id']) }}" title="الفتحُ والإيقافُ — من ملف المستخدم القائم">👤 الملف</a>
                        @if ($pv['role_id'])<a class="btn ghost xs" href="{{ route('roles.edit', $pv['role_id']) }}">🎭 الدور</a>@endif
                        @if ($pv['live'])
                            <form method="POST" action="{{ route('security.user.revoke', $pv['id']) }}"
                                  data-confirm="إنهاء كل جلسات «{{ $pv['name'] }}»؟">
                                @csrf<button class="btn ghost xs">🔌 أنهِ جلساته</button>
                            </form>
                        @endif
                        @if ($pvFind && $pvFind->status === 'open')
                            <form method="POST" action="{{ route('security.finding.ack', $pvFind->id) }}">
                                @csrf<button class="btn ghost xs" title="إقرارٌ مسجَّل في التدقيق — يبقى مرصوداً ولا يُسحب امتياز">👁️ إقرار</button>
                            </form>
                        @endif
                        @if ($pvFind)
                            <a class="btn ghost xs" href="{{ route('security.finding', $pvFind->id) }}">🔎 النتيجة</a>
                        @endif
                    @endif
            </div>
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => 'لا أحدَ في هذه الفئة ضمن نطاقك — لا شيءَ يستدعي المراجعة'])</li>
    @endforelse
</ol>
