{{-- رموزُ الاسترداد: كم بقي، وإصدارُ قائمةٍ جديدة. الرموزُ نفسُها لا تُقرأ هنا --}}
@php $left = \App\Support\Security\RecoveryCodes::left($u); @endphp
<div class="pf-spare">
    <h4>رموز الاسترداد</h4>
    <p class="sub">@if ($left === 0)<b class="wn">ليس لديك رموز استرداد.</b> إن ضاع هاتفك فلن تدخل حتى يُطفئ لك مسؤول النظام التحقق بخطوتين.@else{{ \App\Support\Security\RecoveryCodes::leftSays($u) }}. تدخل بواحد منها إن لم يكن هاتفك معك، وكل رمز يعمل مرة واحدة.@endif</p>
    <form method="POST" action="{{ route('profile.2fa.codes') }}">
        @csrf
        <div class="pf-row">
            <input class="inp ltr @error('codes_code') err @enderror" name="code" aria-label="رمز التطبيق الحالي" placeholder="رمز التطبيق الحالي" maxlength="6" inputmode="numeric" autocomplete="one-time-code" required>
            <button class="btn sm {{ $left === 0 ? 'p' : 'ghost' }}" type="submit" @if ($left > 0) data-confirm="القائمة الجديدة تُبطل رموزك السابقة كلها. أتصدرها؟" @endif>{{ $left === 0 ? 'إصدار رموز استرداد' : 'إصدار قائمة جديدة' }}</button>
        </div>
        @error('codes_code')<span class="ferr">{{ $message }}</span>@enderror
    </form>
</div>
