@extends('layouts.app')
@section('title', 'المستخدمون')
@section('content')
@component('partials.pagehead', ['icon' => '👥', 'title' => 'المستخدمون', 'crumb' => 'النظام',
    'sub' => 'من هو داخلٌ الآن، ومن بلا تحقّقٍ بخطوتين، ومن لم يدخل منذ شهرين'])
    @if (hub_is_owner() && \App\Support\Access\CompanyReach::ready())<a class="btn sm" href="{{ route('users.wide') }}">من يرى كل الشركات</a>@endif
    <a class="btn p sm" href="{{ route('users.create') }}">＋ مستخدم جديد</a>
@endcomponent
@php $inTrash = (bool) ($trash ?? false); @endphp
<div class="us-bar">
    <form method="GET">
        <input class="inp" type="search" name="q" value="{{ request('q') }}" placeholder="بحث بالاسم أو البريد…" aria-label="بحث بالاسم أو البريد">
        @unless (isset($hid['role_id']))
        <select class="inp" name="role" aria-label="الدور">
            <option value="">كل الأدوار</option>
            @foreach ($roles as $rid => $rn)<option value="{{ $rid }}" @selected(request('role') === (string) $rid)>{{ $rn }}</option>@endforeach
        </select>
        @endunless
        @unless (isset($hid['status']))
        <select class="inp" name="status" aria-label="حالة الحساب">
            <option value="">كل الحالات</option>
            @foreach (\App\Models\User::STATUSES as $st)<option value="{{ $st }}" @selected(request('status') === $st)>{{ $st }}</option>@endforeach
        </select>
        @endunless
        <select class="inp" name="twofa" aria-label="التحقق بخطوتين">
            <option value="">التحقق بخطوتين</option>
            <option value="off" @selected(request('twofa') === 'off')>بلا تحقّق</option>
            <option value="on" @selected(request('twofa') === 'on')>مفعَّل</option>
        </select>
        <label class="us-idle"><input type="checkbox" name="idle" value="1" @checked(request('idle'))> خاملون +٦٠ يوماً</label>
        <button class="btn sm">بحث</button>
        @if (request()->query())<a class="btn ghost sm" href="{{ route('users.index') }}">✕ مسح</a>@endif
    </form>
    <nav aria-label="النشطون والسلّة">
        <a href="{{ route('users.index') }}" @unless ($inTrash) aria-current="page" @endunless>النشطون</a>
        <a href="{{ route('users.index', ['trash' => 1]) }}" @if ($inTrash) aria-current="page" @endif>🗑️ السلّة @if (($trashCount ?? 0))<b>{{ $trashCount }}</b>@endif</a>
    </nav>
</div>
<ul class="us-dir">
    @forelse ($users as $u)
        @php
            $rFlags = is_array($u->role?->flags) ? $u->role->flags : (json_decode($u->role?->flags ?? '[]', true) ?: []);
            $risky = array_intersect(array_keys(array_filter($rFlags)), \App\Http\Controllers\Web\RoleController::RISKY_FLAGS);
            $in = (int) ($live[$u->id] ?? 0) > 0;
            // والحكمُ «حيٌّ أم لا» من الحالة والانتهاء: من حُجب عنه أحدُهما لا يُلوَّن له
            $blind = isset($hid['status']) || isset($hid['expires_at']);
            $ok = $blind || $u->isActive();
            // ما تردّه UserController::guardEscalation لا يُعرض زرّاً
            $far = hub_is_owner() ? '' : ($u->role?->is_owner ? 'يديره مالكُ النظام'
                : (in_array($u->id, $strangers, true) ? 'في شركاتٍ ليست من شركاتك' : ''));
        @endphp
        {{-- الحكمُ الموحّد isActive (F31): قيمةٌ مجهولةٌ تُعرض حمراء كما يعاملها الدخول — لا شاشةً تطمئن وباباً يصدّ --}}
        <li class="us-pass {{ $ok ? ($in ? 'in' : '') : 'shut' }}">
            <span class="us-av" aria-hidden="true">{{ mb_substr($u->name, 0, 1) }}</span>
            <div class="us-who"><b>{{ $u->name }}</b>
                @if ($u->job_title && ! isset($hid['job_title']))<span>{{ $u->job_title }}</span>@endif
                @if (isset($hid['email']))<span>البريد محجوب عن دورك</span>@else<bdi class="mono ltr">{{ $u->email }}</bdi>@endif</div>
            <p class="us-role">{{ isset($hid['role_id']) ? 'الدور محجوب عن دورك' : ($u->isAdviser() ? 'مستشار من خارج المنشأة' : ($u->role->name ?? 'بلا دور')) }}
                @if (isset($hid['role_id']))
                @elseif ($u->role?->is_owner)<em>مالك</em>
                @elseif (count($risky))<em class="wn" title="رايات واسعة: {{ implode('، ', array_map(fn ($f) => \App\Http\Controllers\Web\RoleController::FLAGS[$f] ?? $f, $risky)) }}">⚠️ {{ count($risky) }}<span class="vh"> رايات واسعة</span></em>@endif</p>
            <ul class="us-gates">
                <li class="{{ $blind ? '' : ($ok ? 'ok' : 'no') }}"><i aria-hidden="true"></i>{{ isset($hid['status']) ? 'الحالة محجوبة' : $u->status }}</li>
                <li class="{{ $u->totp_enabled ? 'ok' : 'wn' }}"><i aria-hidden="true"></i>{{ $u->totp_enabled ? 'بخطوتين' : 'بلا تحقّق' }}</li>
                @if ($u->expires_at && ! isset($hid['expires_at']))<li class="{{ \Illuminate\Support\Carbon::parse($u->expires_at)->isPast() ? 'no' : 'wn' }}"><i aria-hidden="true"></i>ينتهي {{ substr((string) $u->expires_at, 0, 10) }}</li>@endif
            </ul>
            <p class="us-last">@if ($in)<b title="جلسة نشطة الآن">داخل الآن</b>@endif
                @if ($u->last_login_at)<span>آخر دخول {{ $u->last_login_at->format('Y-m-d H:i') }}</span>@else<span>لم يدخل قط</span>@endif
                @if ($u->last_login_ip)<bdi class="mono ltr">{{ $u->last_login_ip }}</bdi>@endif</p>
            <div class="us-act">
                @if ($far)<small>{{ $far }}</small>
                @elseif ($inTrash)
                    <form method="POST" action="{{ route('users.restore', $u->id) }}" data-confirm="استعادة «{{ $u->name }}»؟">@csrf<button class="btn ghost xs">♻️ استعادة</button></form>
                @else
                    @unless ($u->isAdviser())<a class="btn ghost xs" href="{{ route('users.edit', $u) }}" aria-label="تعديل {{ $u->name }}">تعديل</a>@endunless
                    @if ($u->id !== auth()->id())
                        <form method="POST" action="{{ route('users.destroy', $u) }}" data-confirm="حذف المستخدم؟ يمكن استعادته من السلّة.">@csrf @method('DELETE')<button class="btn ghost xs dn" aria-label="حذف {{ $u->name }}">حذف</button></form>
                    @endif
                @endif
            </div>
        </li>
    @empty
        <li class="us-empty">@include('partials.empty', ['text' => $inTrash ? 'السلّة فارغة' : 'لا مستخدم بهذه التصفية'])</li>
    @endforelse
</ul>
{{ $users->links('partials.pagination') }}
@endsection
