@extends('layouts.app')
@section('title', 'أمني — جلساتي وأجهزتي')
@section('content')
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>حسابي</span><span aria-hidden="true">‹</span><b>الأمان</b></nav>
        <h2>🔐 جلساتي وأجهزتي</h2>
        <div class="sub">أين حسابُك مفتوحٌ الآن — وأبطِل ما لا تعرفه بيدك</div>
    </div>
    <a class="btn ghost sm" href="{{ route('profile.edit') }}">← الملف الشخصي</a>
</div>

<section class="se-risk {{ $risk['tone'] }}">
    <div><b>{{ $risk['score'] }}</b><span>{{ $risk['band'] }}</span></div>
    <div><h3>خطرُ جلستك الآن</h3>
        @if ($risk['factors'])
            <ul>@foreach ($risk['factors'] as $fac)<li><b>+{{ $fac['points'] }}</b> {{ $fac['label'] }}</li>@endforeach</ul>
        @else
            <p>لا عوامل خطرٍ على جلستك — جهازٌ وعنوانٌ معتادان في وقتٍ معتاد.</p>
        @endif
        <p class="se-foot">إشارةٌ للانتباه لا حكمٌ آليّ، ولا تُحدِّد حضورَك ولا تعاقبك.</p></div>
</section>

<section class="se-sec">
    <header><h3>أين حسابك مفتوح</h3>
        <form method="POST" action="{{ route('mysec.session.others') }}">
            @csrf<button class="btn ghost sm" data-confirm="إنهاء كل جلساتك الأخرى، ومنها التطبيق على هواتفك؟ جلستُك الحالية تبقى.">إنهاء الجلسات الأخرى</button>
        </form></header>
    <ul class="se-shelf big">
        @forelse ($sessions as $s)
            <li class="{{ $s->revoked ? 'off' : '' }} {{ $s->mine ? 'me' : '' }}">
                @include('security.parts.dev', ['ua' => $s->device, 'st' => $s->revoked ? 'off' : (($s->live || $s->mine) ? 'live' : 'idle')])
                <b title="{{ $s->device }}">{{ \App\Support\Security\Devices::describe((string) $s->device)[0] }}</b>
                <span class="se-st">{{ $s->mine ? 'هذه الجلسة' : ($s->revoked ? 'مُنهاة' : ($s->live ? 'حيّة' : 'خاملة')) }}</span>
                <p><bdi class="mono ltr">{{ $s->ip ?: '—' }}</bdi><br>بدأت {{ $s->started_at ? \Illuminate\Support\Carbon::parse($s->started_at)->format('Y-m-d H:i') : '—' }}<br>آخر نشاط {{ $s->last_seen_at ? \Illuminate\Support\Carbon::parse($s->last_seen_at)->diffForHumans() : '—' }}</p>
                @unless ($s->mine || $s->revoked)
                    <form method="POST" action="{{ route('mysec.session.revoke', $s->id) }}">
                        @csrf<button class="btn ghost xs dn" data-confirm="إنهاء هذه الجلسة؟">إنهاء</button>
                    </form>
                @endunless
            </li>
        @empty
            @if ($phones->isEmpty())<li class="se-none">لا جلسات مسجّلة</li>@endif
        @endforelse
        @foreach ($phones as $s)
            @php $day = $s->last_used_at && $s->last_used_at->gt(now()->subDay()); @endphp
            <li>
                @include('security.parts.dev', ['ua' => 'Mobile', 'st' => $day ? 'live' : 'idle'])
                <b>التطبيق على {{ $s->installation?->device_model ?: (['ios' => 'iPhone', 'android' => 'أندرويد'][$s->platform] ?? 'هاتف') }}</b>
                <span class="se-st">{{ $day ? 'استُعمل اليوم' : 'مفتوح' }}</span>
                <p><bdi class="mono ltr">{{ $s->last_ip ?: '—' }}</bdi><br>إصدار {{ $s->app_version ?: '—' }}<br>آخر استعمال {{ $s->last_used_at ? $s->last_used_at->diffForHumans() : '—' }}</p>
                <form method="POST" action="{{ route('mysec.session.revoke', $s->id) }}">
                    @csrf<button class="btn ghost xs dn" data-confirm="إنهاء جلسة التطبيق على هذا الهاتف؟ يخرج، وتسكت إشعاراتُه.">إنهاء</button>
                </form>
            </li>
        @endforeach
    </ul>
</section>

<section class="se-sec">
    <header><h3>أجهزتي المعروفة</h3><p>«موثوق» يخفّف الاحتكاك، «معلّق» رأيناه ولم تؤكّده، والإبطالُ يُنهي جلساتِه.</p></header>
    <ul class="se-shelf big">
        @forelse ($devices as $d)
            <li class="{{ $d->trust === 'مبطَل' ? 'off' : '' }}">
                @include('security.parts.dev', ['ua' => $d->label . ' ' . $d->platform, 'st' => $d->trust === 'مبطَل' ? 'off' : ($d->trust === 'موثوق' ? 'ok' : 'wait')])
                <b>{{ $d->label ?: 'جهاز' }}</b>
                <span class="se-st">{{ in_array($d->trust, ['موثوق', 'مبطَل'], true) ? $d->trust : 'معلّق' }}</span>
                <p><bdi class="mono ltr">{{ $d->last_ip ?: '—' }}</bdi><br>أول ظهور {{ optional($d->first_seen_at)->format('Y-m-d') ?: '—' }}<br>آخر ظهور {{ $d->last_seen_at ? $d->last_seen_at->diffForHumans() : '—' }}</p>
                <div class="se-act">
                    @if ($d->trust !== 'موثوق')
                        <form method="POST" action="{{ route('mysec.device.trust', $d->id) }}">
                            @csrf<button class="btn xs">توثيق</button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('mysec.device.revoke', $d->id) }}">
                        @csrf<button class="btn ghost xs dn" data-confirm="إبطال هذا الجهاز وإنهاء جلساتِه؟">إبطال</button>
                    </form>
                </div>
            </li>
        @empty
            <li class="se-none">لا أجهزة معروفة بعد — يُسجَّل جهازُك عند أول دخول بعد هذا التحديث</li>
        @endforelse
    </ul>
</section>

@php $sso = \App\Support\Access\Sso\Provider::on(); @endphp
@if ($sso || $links->isNotEmpty())
<section class="se-sec">
    <header><h3>الدخول بحسابٍ خارجي</h3><p>{{ $sso ? 'اربط حسابك عند «' . \App\Support\Access\Sso\Provider::name() . '» لتدخل به بدل كلمة المرور. والتحقق بخطوتين يبقى كما هو.' : 'الدخول به متوقف الآن من الإعدادات.' }}</p>
        @if ($sso && $links->isEmpty())<form method="POST" action="{{ route('mysec.sso.link') }}">@csrf<button class="btn p sm">اربط حسابي</button></form>@endif</header>
    <ol class="se-mini">
        @forelse ($links as $l)
            <li><b><bdi>{{ $l->hint ?: parse_url($l->issuer, PHP_URL_HOST) }}</bdi></b><span>{{ $l->last_used_at ? 'استُخدم ' . $l->last_used_at->diffForHumans() : 'لم يُستخدم بعد' }} · رُبط {{ $l->created_at?->format('Y-m-d') }}</span>
                <form method="POST" action="{{ route('mysec.sso.unlink', $l->id) }}">@csrf @method('DELETE')<button class="btn ghost xs dn" data-confirm="فكّ هذا الحساب؟ لا يُدخَل حسابك به بعدها.">فكّ الربط</button></form></li>
        @empty
            <li class="se-calm">لا حسابَ مربوط</li>
        @endforelse
    </ol>
</section>
@endif

@if ((string) setting('auth.passkeys_on', '1') === '1')
{{-- مفاتيح المرور (Passkeys): بصمة/وجه/مفتاح أمان — دخولٌ بلا كلمة سر ومقاومٌ للتصيّد --}}
<section class="se-sec">
    <header><h3>مفاتيح المرور (Passkeys)</h3><p>دخولٌ ببصمتك أو وجهك أو مفتاح أمانٍ ماديّ. المفتاحُ الخاصُّ لا يغادر جهازك أبداً.</p>
        <button class="btn p sm" type="button" id="pk-add">➕ إضافة مفتاح مرور</button></header>
    <ol class="se-mini">
        @forelse ($passkeys as $pk)
            <li><b>{{ $pk->label ?: 'مفتاح مرور' }}</b><span>{{ $pk->last_used_at ? 'استُخدم ' . $pk->last_used_at->diffForHumans() : 'لم يُستخدم بعد' }} · أُضيف {{ $pk->created_at?->format('Y-m-d') }}</span>
                <form method="POST" action="{{ route('passkey.destroy', $pk->id) }}" data-confirm="حذفُ مفتاح المرور «{{ $pk->label }}»؟">@csrf @method('DELETE')<button class="btn ghost xs dn">حذف</button></form></li>
        @empty
            <li class="se-calm">لا مفاتيحَ بعد — أضِف واحداً لتدخل بلا كلمة سر وتؤكّد هويتك بلمسة</li>
        @endforelse
    </ol>
</section>
@include('partials.passkey_js')
<script @cspNonce>
(function () {
    var btn = document.getElementById('pk-add'); if (!btn) return;
    if (!window.LynPasskey || !LynPasskey.supported) { btn.disabled = true; btn.textContent = 'المتصفّح لا يدعم مفاتيح المرور'; return; }
    btn.addEventListener('click', async function () {
        var label = prompt('اسمٌ لهذا المفتاح (مثل: هاتفي، حاسوب العمل):', 'مفتاحي');
        if (label === null) return;
        btn.disabled = true; btn.textContent = '… بانتظار جهازك';
        try {
            var res = await LynPasskey.register('{{ route('passkey.register.options') }}', '{{ route('passkey.register.verify') }}', label);
            if (res.ok && res.data.ok) { location.reload(); }
            else { alert('تعذّر التسجيل: ' + (res.data.error || 'خطأ')); btn.disabled = false; btn.textContent = '➕ إضافة مفتاح مرور'; }
        } catch (e) { alert('أُلغيت العملية أو تعذّرت: ' + e.message); btn.disabled = false; btn.textContent = '➕ إضافة مفتاح مرور'; }
    });
})();
</script>
@endif
@endsection
