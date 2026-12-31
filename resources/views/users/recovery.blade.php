@extends('layouts.app')
@section('title', 'استرداد حساب')
@section('content')
@include('partials.pagehead', ['icon' => '🔐', 'title' => 'استرداد حساب: ' . $u->name, 'crumb' => 'المستخدمون', 'crumbUrl' => route('users.index'), 'back' => route('users.edit', $u), 'backLabel' => 'صفحة الحساب',
    'sub' => 'لمن ضاع هاتفُه وحسابُه ذو صلاحية. يفتحه واحدٌ ويوافق عليه ثانٍ، ثم يفعّل صاحبُه التحقق بخطوتين من جديد.'])
@php $who = fn (?string $id) => $id === null ? 'الخادم' : ($names[$id] ?? 'حساب محذوف'); @endphp
<div class="us-ed">
    @if ($live)
        <div class="us-form">
            <fieldset><legend>{{ $live->says() }}</legend>
                <p class="us-wide">فتحه <b>{{ $who($live->opened_by) }}</b> يوم {{ $live->created_at?->format('Y-m-d H:i') }}. الحساب مغلقٌ حتى يكتمل أو يُوقف، وأقصاه {{ $live->stands_until?->format('Y-m-d H:i') }}.</p>
                <p class="us-wide"><b>السبب:</b> {{ $live->reason }}</p>
                <p class="us-wide"><b>كيف تأكّد أنه هو:</b> {{ $live->checked }}</p>
                <p class="us-wide"><b>إلى أين يصل الرابط:</b> @if ($hideMail)محجوب عن دورك@else<bdi class="mono ltr">{{ $live->email }}</bdi>@endif</p>
                @if ($live->approved_by)<p class="us-wide"><b>وافق عليه:</b> {{ $who($live->approved_by) }}</p>@endif
            </fieldset>
            @if ($live->state === \App\Models\AccountRecovery::WAITING)
                @if ($why)<p class="flash wn" role="note">{{ $why }}</p>
                @else
                    <p class="sub">تأكّد بنفسك أن صاحب الحساب طلبه: كلّمه وجهاً لوجه أو على رقمٍ تعرفه. لا تعتمد على رسالة.</p>
                    <form method="POST" action="{{ route('users.recovery.approve', [$u, $live]) }}">@csrf<input type="hidden" name="seen" value="{{ $live->seen() }}"><button class="btn p">أوافق، وقد تأكدت أنه هو</button></form>
                @endif
            @endif
            <form method="POST" action="{{ route('users.recovery.end', [$u, $live]) }}">@csrf
                <fieldset><legend>أو أوقفه</legend><label class="us-wide"><span>لماذا؟</span><input class="inp" name="why" maxlength="500" required></label></fieldset>
                <button class="btn">أوقف الاسترداد وافتح الحساب كما كان</button>
            </form>
        </div>
    @elseif ($why)
        <p class="flash wn" role="note">{{ $why }}</p>
    @else
        <form class="us-form" method="POST" action="{{ route('users.recovery.open', $u) }}">@csrf
            <fieldset><legend>افتح استرداداً</legend>
                <p class="us-wide sub">يُغلق الحساب فوراً وتنتهي جلساته، ويُخبَر صاحبُه وبيده رابطٌ يوقفه.</p>
                <label class="us-wide"><span>ما الذي حدث؟ <b class="req">*</b></span><textarea class="inp" name="reason" rows="2" minlength="10" maxlength="500" required>{{ old('reason') }}</textarea></label>
                <label class="us-wide"><span>كيف تأكدت أنه هو؟ <b class="req">*</b></span><textarea class="inp" name="checked" rows="2" minlength="10" maxlength="500" required>{{ old('checked') }}</textarea><small>رأيته، أو كلّمته على رقمٍ تعرفه من قبل. الرسالة والبريد لا يكفيان: من أخذ الحساب يرسلهما.</small></label>
            </fieldset>
            <button class="btn p">افتح الاسترداد وأغلق الحساب</button>
        </form>
    @endif
    @if ($past->isNotEmpty())
        <aside class="us-side"><section class="us-reach"><h3>ما سبق</h3><ul>
            @foreach ($past as $r)<li>{{ $r->created_at?->format('Y-m-d') }}: {{ $r->says() }}. فتحه {{ $who($r->opened_by) }}@if ($r->approved_by)، ووافق {{ $who($r->approved_by) }}@endif @if ($r->ended_reason). {{ $r->ended_reason }}@endif</li>@endforeach
        </ul></section></aside>
    @endif
</div>
@endsection
