@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'الموظفون وحساباتهم')
@section('content')
@php $one = fn ($x) => mb_substr(preg_replace('/[^\p{L}]+/u', '', (string) $x) ?: '؟', 0, 1); @endphp
<div class="hero">
    <div>
        <h2>👥 الموظفون وحساباتهم</h2>
        <div class="sub">الملفُّ الوظيفي وحسابُ النظام <b>طرفان لشخصٍ واحد</b>، والبريدُ هو ما يصلهما.</div>
    </div>
</div>

@if ($noAccount === null)
<div class="card"><div class="empty"><span class="big">🔒</span>ربطُ الملفّات بالحسابات محجوب عن دورك.</div></div>
@else
{{-- الجسر: كلُّ شخصٍ طرفان بينهما سلك؛ والمقطوعُ يُوصَل من مكانه. الأخطرُ أولاً --}}
<div class="pe-ends" aria-hidden="true"><span>الملفُّ الوظيفي</span><i></i><span>حسابُ النظام</span></div>

@if ($ghosts === null)<p class="sub">حالةُ الموظف محجوبة عن دورك، فلا يظهر هنا من انتهت خدمتُه وحسابُه حيّ.</p>@endif

@if (count($ghosts ?? []))
<section class="pe-links danger">
    <h3>خدمةٌ انتهت وحسابٌ حيّ <b>{{ count($ghosts) }}</b></h3>
    <p>ملفُّه يقول ذهب، والنظامُ يقول موجود: ما زال يقرأ ويكتب ويُوقّع.</p>
    @foreach ($ghosts as $e)
        <article><div class="a off"><i>{{ $one($e->name) }}</i><span><a href="{{ route('m.show', ['hr', $e->id]) }}">{{ FieldMask::title('hr', $e) }}</a><small><span class="bdg bad">{{ $e->status }}</span></small></span></div>
            <div class="wire live" role="img" aria-label="الوصلة قائمة"></div>
            <div class="b"><i>●</i><span class="ltr mono">{{ FieldMask::hidden('users', 'email') ? FieldMask::TEXT : FieldMask::text('hr', 'email', $e->user->email) }}<small>حيّ</small></span></div>
            <div class="do"><a class="btn sm" href="{{ route('users.edit', $e->user->id) }}">أوقف الحساب</a></div></article>
    @endforeach
</section>
@endif

<section class="pe-links">
    <h3>موظفون بلا حساب <b>{{ count($noAccount) }}</b></h3>
    @if (! count($noAccount))<p class="ok">لا أحد — كل ملفٍّ وظيفيّ له حسابُه ✅</p>
    @else<p>بلا بوابةٍ ولا إشعاراتٍ ولا إقراراتٍ ولا طلبات إجازة.</p>
    @foreach ($noAccount as $e)
        <article><div class="a"><i>{{ $one($e->name) }}</i><span><a href="{{ route('m.show', ['hr', $e->id]) }}">{{ FieldMask::title('hr', $e) }}</a><small>{{ FieldMask::text('hr', 'dept', $e->dept ?: 'بلا قسم') }}@if ($e->email)، <bdi class="ltr mono">{{ $e->email }}</bdi>@endif</small></span></div>
            <div class="wire" role="img" aria-label="لا وصلة"></div>
            <div class="b none"><i></i><span>لا حساب</span></div>
            <div class="do">
                                @if (FieldMask::hidden('hr', 'email'))
                                    <span class="sub">بريدُه محجوب عن دورك، والبريد هو هوية الحساب</span>
                                @elseif (blank($e->email))
                                    <span class="sub">أضِف بريده في ملفّه أولاً — البريد هو هوية الحساب</span>
                                @elseif ($mayUsers)
                                    <form method="POST" action="{{ route('staff.account', $e->id) }}">
                                        @csrf
                                        <select class="inp xs" name="role_id" required aria-label="دور الحساب">
                                            <option value="">— الدور —</option>
                                            @foreach ($roles as $r)<option value="{{ $r->id }}">{{ $r->name }}</option>@endforeach
                                        </select>
                                        <button class="btn p xs">🔑 افتح حساباً</button>
                                    </form>
                                    <form method="POST" action="{{ route('staff.link', $e->id) }}">
                                        @csrf
                                        <select class="inp xs" name="user_id" required aria-label="حسابٌ قائم">
                                            <option value="">— اربط بحسابٍ قائم —</option>
                                            @foreach ($noFile as $u)@continue(\App\Support\Workforce\Staff::own($u->id))<option value="{{ $u->id }}">{{ $u->name }}{{ $u->email ? ' · ' . $u->email : '' }}</option>@endforeach
                                        </select>
                                        <button class="btn xs">🔗 اربط</button>
                                    </form>
                                @else
                                    <span class="sub">فتحُ الحسابات يحتاج صلاحيةَ إدارةِ المستخدمين أو مفتاحَ «فتحُ حساباتِ دخولٍ للموظّفين»</span>
                                @endif
            </div></article>
    @endforeach @endif
</section>

<section class="pe-links">
    <h3>حسابات بلا ملفٍّ وظيفي <b>{{ count($noFile) }}</b></h3>
    @if (! count($noFile))<p class="ok">لا أحد — كل حسابٍ له ملفُّه ✅</p>
    @else<p>بلا راتبٍ ولا عهدةٍ ولا رصيد إجازات، ولا يظهر في دليل الفريق ولا في تكلفة الساعة.</p>
    @foreach ($noFile as $u)
        <article><div class="a none"><i></i><span>لا ملف</span></div>
            <div class="wire" role="img" aria-label="لا وصلة"></div>
            <div class="b"><i>{{ $one($u->name) }}</i><span>{{ $u->name }}<small><bdi class="ltr mono">{{ FieldMask::text('users', 'email', $u->email) }}</bdi> {{ FieldMask::text('users', 'roleId', $u->role?->name ?: '—') }} <span class="bdg {{ $u->status === 'نشط' ? 'g' : '' }}">{{ FieldMask::text('users', 'status', $u->status) }}</span></small></span></div>
            <div class="do">@if (\App\Support\Workforce\Staff::own($u->id))<span class="sub">حسابُك أنت: ينشئ ملفَّه غيرُك ممّن يضيف ملفّات الموظفين، أو مالكُ النظام</span>
                @else<form method="POST" action="{{ route('staff.file', $u->id) }}">@csrf
                <button class="btn sm">📄 أنشئ ملفاً وظيفياً</button></form>@endif</div></article>
    @endforeach @endif
</section>

@if (count($drift))
<section class="pe-links">
    <h3>بياناتٌ اختلفت بين الملف والحساب <b>{{ count($drift) }}</b></h3>
    <p>عُدّل أحدُ الطرفين ولم يُعدَّل الآخر، والملفُّ هو المرجع.</p>
    @foreach ($drift as $e)
        {{-- البريدُ هويّةُ الدخول: لا زرَّ لمن لا يغيّر به شيئاً، ومعه السبب (`Staff::emailStays` — بلا استعلامٍ لكلّ صفّ) --}}
        @php
            $moves = filled($e->email) && trim((string) $e->email) !== trim((string) $e->user->email);
            $stays = $moves ? \App\Support\Workforce\Staff::emailStays($e, $e->user, false) : null;
        @endphp
        <article><div class="a"><i>{{ $one($e->name) }}</i><span>{{ FieldMask::title('hr', $e) }}<small class="ltr mono">{{ $e->email }}</small></span></div>
            <div class="wire bent" role="img" aria-label="متصلان ببياناتٍ مختلفة"></div>
            <div class="b"><i>{{ $one($e->user->name) }}</i><span>{{ $e->user->name }}<small class="ltr mono">{{ FieldMask::hidden('users', 'email') ? FieldMask::TEXT : FieldMask::text('hr', 'email', $e->user->email) }}</small></span></div>
            <div class="do">@if ($stays)<span class="sub">بريدُ الحساب {{ $stays }}</span>@endif
                @if (($moves && ! $stays) || trim((string) $e->name) !== trim((string) $e->user->name))<form method="POST" action="{{ route('staff.align', $e->id) }}">@csrf
                    <button class="btn sm">↔️ {{ $stays ? 'وحّد الاسم' : 'وحّد على الملف' }}</button></form>@endif
                @unless (\App\Support\Workforce\Staff::own($e->user_id))<form method="POST" action="{{ route('staff.unlink', $e->id) }}"
                      data-confirm="فكُّ الربط؟ الملفُّ يبقى والحساب يبقى — يفترقان فقط.">@csrf
                    <button class="btn ghost sm">✂️ فكّ الربط</button></form>@endunless</div></article>
    @endforeach
</section>
@endif
@endif

<details class="pe-how"><summary>كيف يعمل الربط</summary><p>
        <b>كيف يعمل الربط:</b> البريد هو الهوية. إضافةُ موظفٍ ببريدٍ له حسابٌ حرّ تربطهما فوراً، وإنشاءُ
        حسابٍ ببريدٍ ينتظره ملفٌّ يربطهما كذلك — من أي باب: النموذج، والاستيراد، ومسار التوظيف.<br>
        🔒 <b>الانتهاء يُغلق الباب:</b> ضبطُ الملف على «موقوف» أو «منتهية خدمته» أو حذفُه <b>يوقف الحساب فوراً</b>
        وتُبلَّغ إدارةُ المستخدمين.<br>
        ↩️ <b>والعودة لا تفتحه:</b> إعادةُ التنشيط تُبلِّغ من يدير المستخدمين ليراجع الصلاحيات ثم يفعّل الحساب —
        إعادةُ الوصول قرارٌ يُتَّخذ لا أثرٌ جانبيّ لتغيير حقل.<br>
        🤝 <b>ولا حساب يُقتسَم:</b> حسابٌ مربوطٌ بملفٍّ لا يُربط بثانٍ — الحساب لصاحبه.
    </p></details>
@endsection
