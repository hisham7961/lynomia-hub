@extends('layouts.app')
@section('title', 'ملفي الشخصي')
@section('content')
<div class="pf">
    {{-- بطاقتي: هويةٌ وحالُ أمانٍ في نظرة، والأبوابُ منها --}}
    <aside class="pf-me lead">
        <span class="pf-av" aria-hidden="true">{{ mb_substr($u->name, 0, 1) }}</span>
        <h2>{{ $u->name }}</h2>
        <p>{{ $u->job_title ?: ($u->role?->name ?? 'بلا دور') }}</p>
        <dl>
            <div><dt>الدور</dt><dd>{{ $u->role?->name ?? 'بلا دور' }}</dd></div>
            <div><dt>التحقق بخطوتين</dt><dd class="{{ $u->totp_enabled ? 'ok' : 'wn' }}">{{ $u->totp_enabled ? 'مفعّل' : 'غير مفعّل' }}</dd></div>
            @if ($u->last_login_at)<div><dt>آخر دخول</dt><dd><bdi class="mono ltr">{{ $u->last_login_at->format('Y-m-d H:i') }}</bdi></dd></div>@endif
        </dl>
        <a class="btn" href="{{ route('mysec.index') }}">🔐 جلساتي وأجهزتي</a>
        @if (\Illuminate\Support\Facades\Route::has('prefs.edit') && ! hub_is_client($u))<a class="btn ghost" href="{{ route('prefs.edit') }}">🎛️ التخصيص</a>@endif
    </aside>
    <div class="pf-body">
    <section><h3>بياناتي</h3>
        <form method="POST" action="{{ route('profile.update') }}" class="pf-f">
            @csrf @method('PUT')
            <label><span>الاسم <b class="req">*</b></span><input class="inp @error('name') err @enderror" name="name" value="{{ old('name', $u->name) }}" required maxlength="160">@error('name')<span class="ferr">{{ $message }}</span>@enderror</label>
            <label><span>المسمى الوظيفي</span><input class="inp @error('job_title') err @enderror" name="job_title" value="{{ old('job_title', $u->job_title) }}" maxlength="160">@error('job_title')<span class="ferr">{{ $message }}</span>@enderror</label>
            <label><span>الهاتف</span><input class="inp ltr @error('phone') err @enderror" name="phone" value="{{ old('phone', $u->phone) }}" maxlength="40">@error('phone')<span class="ferr">{{ $message }}</span>@enderror</label>
            <label><span>البريد الإلكتروني</span><input class="inp ltr" value="{{ $u->email }}" disabled><small>يتغيّر من إدارة المستخدمين فقط</small></label>
            <button class="btn p" type="submit">حفظ البيانات</button>
        </form>
    </section>

    <section><h3>المصادقة الثنائية (2FA)</h3>
        @if ($u->totp_enabled)
            <p class="sub">مفعّلة — يُطلب رمز من تطبيق المصادقة عند كل دخول.</p>
            <form method="POST" action="{{ route('profile.2fa.disable') }}">
                @csrf
                <div class="pf-row">
                    <input class="inp ltr @error('code') err @enderror" name="code" aria-label="رمز التطبيق أو رمز استرداد" placeholder="رمز التطبيق أو رمز استرداد" maxlength="16" autocomplete="off" required>
                    <button class="btn ghost sm" type="submit" data-confirm="تعطيل المصادقة الثنائية؟">تعطيل</button>
                </div>
                @error('code')<span class="ferr">{{ $message }}</span>@enderror
            </form>
            @include('profile._spare')
        @elseif ($pending2fa)
            <p class="sub">١) افتح تطبيق المصادقة (Google Authenticator أو مشابه) ← إضافة حساب ← <b>إدخال مفتاح يدوياً</b>:</p>
            <div class="mono ltr pf-code">{{ $pending2fa }}</div>
            <details class="sub"><summary>أو انسخ رابط otpauth</summary>
                <div class="mono ltr">{{ $otpUri }}</div>
            </details>
            <form method="POST" action="{{ route('profile.2fa.confirm') }}">
                @csrf
                <p class="sub">٢) أدخل الرمز الظاهر في التطبيق للتأكيد:</p>
                <div class="pf-row">
                    <input class="inp ltr @error('code') err @enderror" name="code" placeholder="——————" maxlength="6" inputmode="numeric" required autofocus>
                    <button class="btn p sm" type="submit">تأكيد التفعيل</button>
                </div>
                @error('code')<span class="ferr">{{ $message }}</span>@enderror
            </form>
        @else
            <p class="sub">طبقة حماية إضافية: بعد كلمة المرور يُطلب رمز متغير من تطبيق مصادقة في جوالك.</p>
            <form method="POST" action="{{ route('profile.2fa.start') }}">
                @csrf<button class="btn p sm" type="submit">🛡️ تفعيل المصادقة الثنائية</button>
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
    </section>

    <section><h3>وجهات التنبيه</h3>
        @php $nprefs = is_array($u->notify_prefs) ? $u->notify_prefs : []; @endphp
        <form method="POST" action="{{ route('profile.notify') }}" class="pf-f">
            @csrf @method('PUT')
            <label><span>معرف محادثتك في تلجرام</span><input class="inp ltr @error('tg') err @enderror" name="tg" value="{{ old('tg', $nprefs['tg'] ?? '') }}" placeholder="123456789" dir="ltr">@error('tg')<span class="ferr">{{ $message }}</span>@enderror
                <small>طريقة استخراجه في مركز المراسلة (للمالك) أو من مديرك</small></label>
            <label><span>بريدٌ بديل للتنبيهات</span><input class="inp ltr @error('email') err @enderror" name="email" value="{{ old('email', $nprefs['email'] ?? '') }}" placeholder="me@example.com" dir="ltr">@error('email')<span class="ferr">{{ $message }}</span>@enderror
                <small>فارغان = القناة العامة الافتراضية</small></label>
            <button class="btn p" type="submit">حفظ الوجهات</button>
        </form>
    </section>

    {{-- (الجولة 1 · F23) حسابُ العميل لا يسكّ مفاتيحَ API: القسمُ كلُّه يُحجب عنه —
         والخادمُ يصدّ المساراتِ نفسَها (PortalGuard + المتحكّم)، فالإخفاءُ صدقُ عرضٍ لا حماية --}}
    @unless (hub_is_client($u))
    <section><h3>مفاتيح API</h3>
        @if (session('newtoken'))
            <div class="pf-new"><b>مفتاحك الجديد — انسخه الآن، لن يظهر مرة أخرى:</b><div class="mono ltr">{{ session('newtoken') }}</div></div>
        @endif
        <ul class="se-mini">
            @forelse ($tokens as $t)
                <li><b>{{ $t->name }}</b>
                    <span>أُنشئ {{ $t->created_at->diffForHumans() }}{{ $t->expires_at ? ' · ينتهي ' . $t->expires_at->format('Y-m-d') : '' }}{{ $t->last_used_at ? ' · آخر استخدام ' . $t->last_used_at->diffForHumans() : ' · لم يُستخدم' }}</span>
                    @if ($t->scopes)<span>نطاقات: <bdi class="mono ltr">{{ \Illuminate\Support\Str::limit($t->scopes, 45) }}</bdi></span>@endif
                    @if ($t->allowed_ips)<span>IP: <bdi class="mono ltr">{{ \Illuminate\Support\Str::limit($t->allowed_ips, 45) }}</bdi></span>@endif
                    <div class="se-act">
                        <form method="POST" action="{{ route('profile.token.rotate', $t->id) }}" data-confirm="تدوير المفتاح؟ القيمة القديمة ستتوقف فوراً وتحصل على قيمة جديدة بنفس النطاقات.">
                            @csrf<button class="btn ghost xs">🔄 تدوير</button>
                        </form>
                        <form method="POST" action="{{ route('profile.token.revoke', $t->id) }}" data-confirm="إبطال المفتاح؟ التطبيقات المستخدمة له ستتوقف.">
                            @csrf @method('DELETE')<button class="btn ghost xs dn">إبطال</button>
                        </form></div></li>
            @empty
                <li class="se-calm">لا مفاتيح — أنشئ واحداً لربط أنظمة خارجية (n8n، تطبيقاتك…)</li>
            @endforelse
        </ul>
        <details class="pf-mk" @if ($errors->has('tname') || $errors->has('tscopes')) open @endif><summary class="btn sm">＋ مفتاح جديد</summary>
        <form method="POST" action="{{ route('profile.token.store') }}" class="pf-f">
            @csrf
            <label><span>اسم المفتاح <b class="req">*</b></span><input class="inp" name="tname" placeholder="مثال: n8n" required maxlength="110">@error('tname')<span class="ferr">{{ $message }}</span>@enderror</label>
            <label><span>أيام الصلاحية (اختياري)</span><input class="inp ltr" type="number" name="tdays" min="1" max="730"></label>
            <label><span>نطاقات (فارغ = كامل)</span><input class="inp ltr" name="tscopes" placeholder="tickets:va, projects:v" maxlength="1900" dir="ltr">@error('tscopes')<span class="ferr">{{ $message }}</span>@enderror
                <small><bdi class="mono ltr">وحدة:عمليات</bdi> والعمليات <bdi class="mono ltr">v</bdi> عرض، <bdi class="mono ltr">a</bdi> إضافة، <bdi class="mono ltr">e</bdi> تعديل، <bdi class="mono ltr">d</bdi> حذف. ولا يتجاوز صلاحيات حسابك أبداً.</small></label>
            <label><span>عناوين IP مسموحة (اختياري)</span><input class="inp ltr" name="tips" placeholder="1.2.3.4, 10.0.0.0/8" maxlength="390" dir="ltr"></label>
            <button class="btn p" type="submit">＋ إنشاء مفتاح</button>
        </form></details>
        <p class="se-foot">الاستخدام: ترويسة <bdi class="mono ltr">Authorization: Bearer &lt;المفتاح&gt;</bdi>، والتوثيق في <bdi class="mono ltr">docs/API.md</bdi></p>
    </section>
    @endunless
    </div>
</div>
@endsection
