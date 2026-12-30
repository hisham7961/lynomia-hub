@extends('layouts.app')
@section('title', $u ? 'تعديل مستخدم' : 'مستخدم جديد')
@section('content')
@include('partials.pagehead', ['icon' => '👤', 'title' => $u ? 'تعديل مستخدم: ' . $u->name : 'مستخدم جديد',
    'crumb' => 'المستخدمون', 'crumbUrl' => route('users.index'), 'back' => route('users.index'), 'backLabel' => 'المستخدمون'])
<div class="us-ed">
    <form class="us-form" method="POST" action="{{ $u ? route('users.update', $u) : route('users.store') }}">
        @csrf @if($u)@method('PUT')@endif
        <fieldset><legend>من هو</legend>
            <label><span>الاسم <b class="req">*</b></span><input class="inp" name="name" value="{{ old('name', $u?->name) }}" required></label>
            <label><span>المسمى الوظيفي</span><input class="inp" name="job_title" value="{{ old('job_title', $u?->job_title) }}"></label>
            <label><span>البريد <b class="req">*</b></span><input class="inp mono ltr" type="email" name="email" value="{{ old('email', $u?->email) }}" required></label>
            <label><span>الهاتف</span><input class="inp mono ltr" name="phone" value="{{ old('phone', $u?->phone) }}"></label>
        </fieldset>
        <fieldset><legend>بماذا يدخل</legend>
            <label><span>الدور <b class="req">*</b></span>
                <select class="inp" name="role_id" required>
                    @foreach ($roles as $r)<option value="{{ $r->id }}" @selected(old('role_id', $u?->role_id) === $r->id)>{{ $r->name }}{{ $r->is_owner ? ' — مالك النظام' : '' }}</option>@endforeach
                </select>
                @unless (hub_is_owner())<small>أدوار الملكية لا تُمنح إلا من مالك.</small>@endunless
            </label>
            <label><span>كلمة المرور {{ $u ? '(اتركها فارغة للإبقاء)' : '' }} @if(!$u)<b class="req">*</b>@endif</span>
                <input class="inp mono" type="password" name="password" autocomplete="new-password" @if(!$u) required @endif>
                @error('password')<span class="ferr">{{ $message }}</span>@enderror
            </label>
            @if (! $u || $u->id !== auth()->id())
                <label class="us-wide us-nar"><input type="hidden" name="_ask_change" value="0"><input type="checkbox" name="_ask_change" value="1" @checked(old('_ask_change', '1') === '1')>
                    <span>يُطلب منه تبديلُها عند أول دخول<small>من يضع كلمةَ غيره يعرفها. وحتى يبدّلها صاحبُها لا يُعدّان شخصين في اعتماد.</small></span></label>
            @endif
            <div class="us-wide"><span>الحالة</span>
                <div class="us-seg">
                    @foreach (\App\Models\User::STATUSES as $st)<label><input type="radio" name="status" value="{{ $st }}" @checked(old('status', $u?->status ?? \App\Models\User::STATUS_ACTIVE) === $st)><span>{{ $st }}</span></label>@endforeach
                </div>
                @error('status')<span class="ferr">{{ $message }}</span>@enderror
            </div>
        </fieldset>
        {{-- حارسا دخولٍ يفرضهما AuthController فعلاً ولم يكن لهما مدخلٌ إطلاقاً --}}
        <fieldset><legend>حدود دخوله</legend>
            <label><span>انتهاء الحساب</span>
                <input class="inp ltr" type="date" name="expires_at" value="{{ old('expires_at', $u?->expires_at ? substr((string) $u->expires_at, 0, 10) : '') }}">
                <small>بعده يُردّ الدخول. فارغ = بلا انتهاء.</small>
            </label>
            <label><span>عناوين الشبكة المسموحة</span>
                <input class="inp mono ltr" name="allowed_ips" value="{{ old('allowed_ips', $u?->allowed_ips) }}" placeholder="10.0.0.0/8, 203.0.113.7">
                <small>مفصولةٌ بفاصلة، وتقبل CIDR. فارغ = من أي مكان.</small>
            </label>
            <div class="us-wide"><span>عزل الشركات</span>
                <div class="us-cos">
                    @foreach ($companies as $cid => $cn)
                        <label><input type="checkbox" name="companies[]" value="{{ $cid }}" @checked(in_array($cid, old('companies', $u?->companies ?? []), true))><span>{{ $cn }}</span></label>
                    @endforeach
                    @if ($companies->isEmpty())<small>لا شركات مسجلة بعد</small>@endif
                </div>
                <small>@if ($grants && ! $grants['unlimited'] && $grants['rows'])القائمة الدائمة. وبلا تحديد لا يرى إلا ما مُنح له بموعد أدناه.@else بلا تحديد = كل الشركات. ومع التحديد لا يرى ولا يصل إلا لسجلات ما حُدّد (المالك غير مقيد دائماً).@endif</small>
            </div>
        </fieldset>
        {{-- الحساب والملفُّ شخصٌ واحد: بريدٌ ينتظره ملفٌّ يُربط تلقائياً،
             ومن لا ملفَّ له يُفتح له واحدٌ هنا بقرارٍ صريح --}}
        @if (! $u && hub_can(auth()->user(), 'hr', 'a'))
            <label class="us-mk"><input type="checkbox" name="_make_employee" value="1">
                <span><b>أنشئ له ملفاً وظيفياً كذلك</b><small>بلا ملفّ لا راتبَ ولا عهدةَ ولا رصيد إجازات، ولا يظهر في دليل الفريق. ومن له ملفٌّ بالبريد نفسه يُربط به تلقائياً.</small></span></label>
        @endif
        <div class="formfoot"><button class="btn p">حفظ</button><a class="btn ghost" href="{{ route('users.index') }}">إلغاء</a></div>
    </form>

@if ($u)
    {{-- ماذا يبلغ هذا الحساب فعلاً: الدور مجرّدٌ حتى يُترجَم إلى أرقام --}}
    <aside class="us-side">
        @php
            $uFlags = is_array($u->role?->flags) ? $u->role->flags : (json_decode($u->role?->flags ?? '[]', true) ?: []);
            $onFlags = array_keys(array_filter($uFlags));
            $isLocked = $u->locked_until && \Illuminate\Support\Carbon::parse($u->locked_until)->gt(now());
        @endphp
        <section class="us-reach lead">
            <h3>ماذا يبلغ هذا الحساب</h3>
            @if ($reach && $reach['owner'])
                <p><b>مالك النظام</b> بدور {{ $u->role->name }}: يتجاوز المصفوفة والرايات وعزل الشركات كلها، ويرى كل سجلٍ في كل وحدة.</p>
            @elseif ($reach)
                <dl><div class="h-sky"><dt>يرى</dt><dd>{{ $reach['v'] }}</dd></div><div class="h-amber"><dt>يعدّل</dt><dd>{{ $reach['e'] }}</dd></div><div class="h-coral"><dt>يحذف</dt><dd>{{ $reach['d'] }}</dd></div></dl>
                <p>{{ $u->role?->scope === 'all' ? 'كل النظام' : 'مشاريعه فقط' }}@if ($reach['fields'])، و{{ $reach['fields'] }} قيد حقل@endif</p>
                <ul>
                    @forelse ($onFlags as $f)
                        <li class="{{ in_array($f, \App\Http\Controllers\Web\RoleController::RISKY_FLAGS, true) ? 'wn' : '' }}">{{ \App\Http\Controllers\Web\RoleController::FLAGS[$f] ?? $f }}</li>
                    @empty
                        <li>بلا صلاحياتٍ عامة</li>
                    @endforelse
                </ul>
                <a class="btn sm" href="{{ route('roles.edit', $u->role_id) }}">اضبط دور «{{ $u->role->name }}» ←</a>
            @else
                <p>بلا دور — لا يصل إلى شيء.</p>
            @endif
        </section>
        <dl class="us-locks">
            <div class="{{ $u->totp_enabled ? 'ok' : 'wn' }}"><dt>التحقق بخطوتين</dt><dd>{{ $u->totp_enabled ? 'مفعَّل' : 'غير مفعَّل' }}<small>يفعّله صاحب الحساب من ملفه الشخصي</small>
                @if ($u->totp_enabled && $u->id !== auth()->id() && \App\Support\Workforce\Staff::mayTouch($u))
                    {{-- بابُ استرداد: إطفاؤه من ملفه الشخصي يشترط رمزاً من الجهاز
                         المفقود نفسِه، فمن ضاع هاتفُه كان مقفولاً خارج النظام أبداً --}}
                    <form method="POST" action="{{ route('users.twofa.off', $u) }}"
                          data-confirm="فكُّ التحقق بخطوتين عن «{{ $u->name }}»؟ يدخل بكلمته وحدها حتى يُعيد تفعيله.">
                        @csrf<button class="btn ghost xs dn">🔓 فكّ القفل (ضاع جهازه)</button>
                    </form>
                @endif</dd></div>
            {{-- حالةُ قفلِ التخمينِ تُعرَض دائماً: ظاهرةً حين تكون مقفولةً ومطمئنةً حين لا تكون --}}
            <div class="{{ $isLocked ? 'no' : 'ok' }}"><dt>قفلُ محاولاتِ الدخول</dt><dd>{{ $isLocked ? 'مقفول حتى ' . \Illuminate\Support\Carbon::parse($u->locked_until)->format('H:i') : 'غير مقفول' }}
                @if ($isLocked && \App\Support\Workforce\Staff::mayTouch($u))
                    <form method="POST" action="{{ route('users.unlock', $u) }}"
                          data-confirm="فكُّ قفلِ «{{ $u->name }}»؟ يعود للدخولِ بكلمته فوراً، ويُسجَّل الفكُّ باسمك.">
                        @csrf<button class="btn ghost xs dn">🔓 فُكَّ القفل</button>
                    </form>
                @endif</dd></div>
            <div @class(['wn' => $u->passwordSetBy])><dt>آخر تجديدٍ لكلمة المرور</dt><dd>{{ $u->password_changed_at ? \Illuminate\Support\Carbon::parse($u->password_changed_at)->diffForHumans() : 'غير معروف' }}@if ($u->passwordSetBy)<small>وضعها {{ $u->passwordSetBy->name }} ولم يبدّلها صاحبُها بعد</small>@endif</dd></div>
            @if ($u->madeBy)<div><dt>فتح الحسابَ</dt><dd>{{ $u->madeBy->name }}</dd></div>@endif
            <div><dt>آخر دخول</dt><dd>{{ $u->last_login_at ? \Illuminate\Support\Carbon::parse($u->last_login_at)->diffForHumans() : 'لم يدخل قط' }}@if ($u->last_login_ip)<small>من <bdi class="mono ltr">{{ $u->last_login_ip }}</bdi></small>@endif</dd></div>
        </dl>
        @if (hub_is_owner())
            <form method="POST" action="{{ route('security.user.revoke', $u->id) }}"
                  data-confirm="إنهاء كل جلسات «{{ $u->name }}» على كل الأجهزة؟">
                @csrf<button class="btn ghost sm">🔌 أنهِ كل جلساته</button>
            </form>
        @endif
    </aside>
@endif
@if ($grants)@include('users._grants')@endif
</div>
@endsection
