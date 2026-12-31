@extends('layouts.app')
@section('title', 'غرفة البيانات')
@section('content')
<div class="lx-head" style="--mh:var(--petrol)">
    <span class="lx-ico">🔐</span><div><h2>غرفة البيانات</h2><p>شارك مستنداً حساساً برابطٍ مؤقت تُلغيه متى شئت</p></div>
    <div class="spacer"></div>
</div>
@if (session('newlink'))
    <div class="wq-link"><b>رابطك الجديد جاهز، انسخه الآن</b><code class="mono ltr">{{ session('newlink') }}</code><button class="btn sm" type="button" data-copy="{{ session('newlink') }}" data-copied="✓ نُسخ">نسخ</button></div>
@endif
<div class="wq-room2">
<form class="wq-seal" method="POST" action="{{ route('dataroom.store') }}" enctype="multipart/form-data">
    @csrf
    <h3>أغلق مستنداً في ظرف</h3>
    <label for="dt">عنوان المستند <b class="req">*</b></label><input class="inp" id="dt" name="title" required maxlength="190" placeholder="القوائم المالية 2026 للمحاسب">
    <label for="df">الملف <b class="req">*</b></label><input class="inp" id="df" type="file" name="file" required>
    @error('file')<span class="ferr">{{ $message }}</span>@enderror
    <fieldset><legend>كيف يُحمى؟</legend>
        <label for="dp">كلمة مرور <small>اختياري</small></label><input class="inp ltr" id="dp" name="password" maxlength="100" autocomplete="new-password">
        <label for="dd">ينتهي بعد (أيام) <small>اختياري</small></label><input class="inp ltr" id="dd" type="number" name="days" min="1" max="365" placeholder="7">
        <label class="chk"><input type="checkbox" name="no_download" value="1"> عرض فقط، بعلامة مائية بهوية المشاهد</label>
    </fieldset>
    <button class="btn p">أنشئ الرابط</button>
</form>
<ul class="wq-keys">
@forelse ($links as $l)
    @php $stop = ! $l->isDead() && isset($held[$l->checksum]); $dead = $l->isDead(); $lv = $lastViews[$l->id] ?? collect(); @endphp
    <li class="{{ $dead || $stop ? 'off' : '' }}">
        <div class="wq-kh"><h3>{{ $l->title }}</h3>
            @if ($l->revoked)<span class="bdg bad">مُلغى</span>@elseif ($l->expires_at && now()->gt($l->expires_at))<span class="bdg bad">منتهٍ</span>@elseif ($stop)<span class="bdg wn">موقوف</span>@else<span class="bdg ok">نشط</span>@endif</div>
        <ul class="wq-locks"><li class="{{ $l->password_hash ? 'on' : '' }}">{{ $l->password_hash ? 'كلمة مرور' : 'بلا كلمة مرور' }}</li><li class="{{ $l->expires_at ? 'on' : '' }}">{{ $l->expires_at ? 'ينتهي ' . $l->expires_at->format('m-d') : 'بلا انتهاء' }}</li><li class="{{ $l->no_download ? 'on' : '' }}">{{ $l->no_download ? 'عرض فقط' : 'تنزيل مسموح' }}</li></ul>
        <p><b>{{ $l->views }}</b> مشاهدة@if ($lv->count())، آخرها {{ \Illuminate\Support\Carbon::parse($lv->first()->created_at)->diffForHumans() }} من <bdi class="mono">{{ $lv->first()->ip }}</bdi>@endif، أُنشئ {{ $l->created_at->diffForHumans() }}</p>
        @if ($lv->count() > 1)<details><summary>آخر المشاهدات</summary><ul class="wq-seen">@foreach ($lv->take(5) as $v)<li class="mono"><bdi>{{ $v->ip }}</bdi> {{ \Illuminate\Support\Carbon::parse($v->created_at)->format('m-d H:i') }}</li>@endforeach</ul></details>@endif
        @if ($stop)<p>{{ \App\Support\Documents\DocumentPolicy::opensPrivileged(auth()->user()) ? 'ملفُّه ورقةٌ سريةٌ مهنياً، فلا يفتح لأحد. يعود إن رُفعت سريتُها.' : 'لا يفتح لأحد. راجع مالكَ النظام.' }}</p>@endif
        @unless ($dead)
            @unless ($stop)<code class="mono ltr">{{ route('share.show', $l->token) }}</code>@endunless
            <div class="wq-do">@unless ($stop)<button class="btn ghost xs" type="button" data-copy="{{ route('share.show', $l->token) }}" data-copied="✓ نُسخ">نسخ الرابط</button>@endunless
                <form method="POST" action="{{ route('dataroom.revoke', $l->id) }}" data-confirm="إلغاء الرابط فوراً؟ لا يمكن التراجع.">@csrf<button class="btn ghost xs dn">ألغِ الرابط</button></form></div>
        @endunless
    </li>
@empty
    <li class="z">لا روابط بعد، شارك أول مستند من النموذج</li>
@endforelse
</ul>
</div>
@endsection
