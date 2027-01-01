{{--
    حسابُ العميل (الجولة 3 · V4) — **الوجهةُ نفسُها بقشرةِ بوّابتها**.

    كان زرُّ «⚙️ حسابي» في قشرةِ البوّابة يقذف صاحبَ الحساب في **تخطيطِ التطبيق
    الداخليّ**: شريطٌ جانبيٌّ فيه «لوحة التحكم» و«مساحات العمل» و«الكيانات
    والعلاقات» وبحثُ النظام — بلا تسريبِ بيانٍ (العزلُ صمد، والروابطُ الداخليّةُ
    يردّها `PortalGuard`)، لكن بثقةٍ مكسورةٍ وواجهةٍ ليست له.

    والعلاجُ في الوجهةِ لا بإخفاء الزرّ: المسارُ واحدٌ (`profile.edit`) وكلُّ
    كتاباتِ الحساب (`profile.*`) كما هي حرفاً — يتبدّل القالبُ وحدَه. فيبقى له
    اسمُه وكلمةُ مرورِه وتحقّقُه بخطوتين وجلساتُه، عاملةً داخلَ بوّابته.

    ولا مفاتيحَ API هنا (F23): سطحُ `/api/v1` الداخليُّ ليس لحساب عميل، والخادمُ
    يصدّه في `PortalGuard` وفي المتحكّم معاً — فغيابُ القسم صدقُ عرضٍ لا حماية.
--}}
@extends('layouts.portal')
@section('title', 'حسابي')
@section('content')
@php $adviser = $u->isAdviser(); @endphp
@if ($adviser && ! $u->totp_enabled)<p class="sl-note wn">فعّل التحقق بخطوتين أولاً، ثم تُفتح لك الأوراق.</p>@endif

<div class="hero">
    <div><h2>⚙️ حسابي</h2>
        <div class="sub">
            {{ $u->email }}
            @if ($u->last_login_at) · آخر دخول {{ $u->last_login_at->format('Y-m-d H:i') }} @endif
        </div></div>
    <a class="btn ghost sm" href="{{ route($adviser ? 'adviser.home' : 'portal.home') }}">{{ $adviser ? '← أعمالي' : '← مساحتي' }}</a>
</div>

<div class="pf-body">
<section><h3>بياناتي</h3>
        <form method="POST" action="{{ route('profile.update') }}" class="pf-f">
            @csrf @method('PUT')
            <label><span>الاسم <b class="req">*</b></span><input class="inp @error('name') err @enderror" name="name" value="{{ old('name', $u->name) }}" required maxlength="160">@error('name')<span class="ferr">{{ $message }}</span>@enderror</label>
            <label><span>المسمى الوظيفي</span><input class="inp @error('job_title') err @enderror" name="job_title" value="{{ old('job_title', $u->job_title) }}" maxlength="160">@error('job_title')<span class="ferr">{{ $message }}</span>@enderror</label>
            <label><span>الهاتف</span><input class="inp ltr @error('phone') err @enderror" name="phone" value="{{ old('phone', $u->phone) }}" maxlength="40">@error('phone')<span class="ferr">{{ $message }}</span>@enderror</label>
            <label><span>البريد الإلكتروني</span><input class="inp ltr" value="{{ $u->email }}" disabled><small>{{ $adviser ? 'لتغيير بريدك راسِل من سلّمك الأوراق.' : 'لتغيير بريدك راسِل فريقَنا من «المحادثات».' }}</small></label>
            <button class="btn p" type="submit">حفظ البيانات</button>
        </form>
</section>

<section><h3>التحقق بخطوتين</h3>
    @if ($u->totp_enabled)
        <p class="sub">مفعّل — يُطلب رمزٌ من تطبيق المصادقة عند كل دخول.</p>
        <form method="POST" action="{{ route('profile.2fa.disable') }}">
            @csrf
            <div class="pf-row">
                <input class="inp ltr @error('code') err @enderror" name="code" aria-label="رمز التطبيق أو رمز استرداد" placeholder="رمز التطبيق أو رمز استرداد" maxlength="16" autocomplete="off" required>
                <button class="btn ghost" type="submit" data-confirm="تعطيل التحقق بخطوتين؟">تعطيل</button>
            </div>
            @error('code')<span class="ferr">{{ $message }}</span>@enderror
        </form>
        @include('profile._spare')
    @elseif ($pending2fa)
        <p class="sub">١) افتح تطبيق المصادقة ← إضافة حساب ← <b>إدخال مفتاح يدوياً</b>:</p>
        <div class="mono ltr pf-code">{{ $pending2fa }}</div>
        <details class="sub"><summary>أو انسخ رابط otpauth</summary>
            <div class="mono ltr">{{ $otpUri }}</div>
        </details>
        <form method="POST" action="{{ route('profile.2fa.confirm') }}">
            @csrf
            <p class="sub">٢) أدخل الرمزَ الظاهرَ في التطبيق للتأكيد:</p>
            <div class="pf-row">
                <input class="inp ltr @error('code') err @enderror" name="code" placeholder="——————" maxlength="6"
                       inputmode="numeric" required autofocus>
                <button class="btn p" type="submit">تأكيد التفعيل</button>
            </div>
            @error('code')<span class="ferr">{{ $message }}</span>@enderror
        </form>
    @else
        <p class="sub">طبقةُ حمايةٍ إضافية: بعد كلمة المرور يُطلب رمزٌ متغيّرٌ من تطبيقِ مصادقةٍ في جوالك.</p>
        <form method="POST" action="{{ route('profile.2fa.start') }}">
            @csrf<button class="btn p" type="submit">🛡️ تفعيل التحقق بخطوتين</button>
        </form>
    @endif
</section>

<section><h3>كلمة المرور</h3>
        <form method="POST" action="{{ route('profile.password') }}" class="pf-f">
            @csrf @method('PUT')
            <label><span>كلمة المرور الحالية <b class="req">*</b></span><input class="inp ltr @error('current') err @enderror" type="password" name="current" autocomplete="current-password" required>@error('current')<span class="ferr">{{ $message }}</span>@enderror</label>
            <label><span>كلمة المرور الجديدة <b class="req">*</b></span><input class="inp ltr @error('password') err @enderror" type="password" name="password" autocomplete="new-password" required>@error('password')<span class="ferr">{{ $message }}</span>@enderror
                <small>{{ (int) setting('auth.pw_min', 10) }} خانات على الأقل، بأحرف كبيرة وصغيرة وأرقام</small></label>
            <label><span>تأكيد كلمة المرور الجديدة <b class="req">*</b></span><input class="inp ltr" type="password" name="password_confirmation" autocomplete="new-password" required></label>
            <button class="btn p" type="submit">تغيير كلمة المرور</button>
        </form>
    <p class="se-foot">تغييرُ كلمةِ المرور يُنهي جلساتِك على الأجهزة الأخرى تلقائياً.</p>
</section>

@unless ($adviser)
{{-- جلساتي: حقُّ صاحبِ الحساب أن يرى أين حسابُه مفتوحٌ ويُنهي ما لا يعرفه —
     على سكّةِ `Sessions` الواحدة، وعلى صفوفه هو حصراً. --}}
<section class="pf-all"><h3>جلساتي وأجهزتي</h3>
    <ul class="se-shelf big">
    @forelse ($sessions as $s)
        <li class="{{ $s->revoked ? 'off' : '' }} {{ $s->mine ? 'me' : '' }}">
            @include('security.parts.dev', ['ua' => $s->device, 'st' => $s->revoked ? 'off' : (($s->live || $s->mine) ? 'live' : 'idle')])
            <b>{{ $s->device ?: 'جهازٌ غير معروف' }}</b>
            <span class="se-st">{{ $s->mine ? 'هذه الجلسة' : ($s->live ? 'نشطة' : ($s->revoked ? 'منتهية' : 'خاملة')) }}</span>
            <p><bdi class="mono ltr">{{ $s->ip ?: '—' }}</bdi>@if ($s->last_seen_at)<br><bdi class="mono ltr">{{ \Illuminate\Support\Str::of((string) $s->last_seen_at)->substr(0, 16) }}</bdi>@endif</p>
            @unless ($s->mine || $s->revoked)
                <form method="POST" action="{{ route('portal.session.revoke', $s->id) }}">
                    @csrf<button class="btn ghost xs dn" type="submit" data-confirm="إنهاء هذه الجلسة؟">إنهاء</button>
                </form>
            @endunless
        </li>
    @empty
        <li class="se-calm">لا جلساتٍ مسجَّلةً بعد.</li>
    @endforelse
    </ul>
    <form method="POST" action="{{ route('portal.sessions.others') }}">
        @csrf<button class="btn ghost" type="submit" data-confirm="إنهاء جلساتك على كل الأجهزة الأخرى، ومنها التطبيق؟">🔌 إنهاء بقيّة الجلسات</button>
    </form>
</section>
@endunless
</div>

@endsection
