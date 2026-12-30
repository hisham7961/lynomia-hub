{{-- تُعرض مرّةً: تُسحب من الجلسة وهي تُعرض، وتحديثُ الصفحة لا يعيدها --}}
@extends($client ? 'layouts.portal' : 'layouts.app')
@section('title', 'رموز الاسترداد')
@section('content')
<section class="pf-codes">
    @if ($first)<p class="pf-done">✅ فُعّل التحقق بخطوتين، وسيُطلب رمزه عند كل دخول.</p>@endif
    <h2>احفظ رموز الاسترداد الآن</h2>
    <p class="sub">إن ضاع هاتفك تدخل بواحد من هذه الرموز بدل رمز التطبيق. كل رمز يعمل مرة واحدة. احفظها في غير هاتفك: لن تظهر مرة أخرى بعد مغادرة هذه الصفحة.@unless ($first) وقائمتك السابقة لم تعد تعمل.@endunless</p>
    <ol id="spare-codes" class="mono ltr">@foreach ($codes as $c)<li>{{ $c }}</li>@endforeach</ol>
    <div class="pf-row">
        <button class="btn p" type="button" data-copy-from="#spare-codes" data-copied="✓ نُسخت" data-copy-failed="تعذّر النسخ. اطبعها أو اكتبها">نسخ الرموز</button>
        <button class="btn" type="button" data-print>طباعة</button>
        <a class="btn ghost" href="{{ route('profile.edit') }}">حفظتها، العودة إلى ملفي</a>
    </div>
</section>
@endsection
