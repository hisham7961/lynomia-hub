@extends('layouts.app')
@section('title', 'رقابةُ الاتصالات')
@section('content')

<div class="tk-top"><h2>رقابةُ الاتصالات</h2><p>قراءةٌ لغرض الامتثال، بلا أثرٍ لدى أطرافها</p></div>

{{-- لافتةُ الوصول المُسجَّل — بابٌ ظاهرٌ لا خفيّ (§6) --}}
<div class="ov-seal"><b>وصولُ امتثالٍ — مُسجَّل.</b> <span>للقراءة فقط، وكلُّ فتحٍ يُكتَب بهويّتك وسببِك في سجل التدقيق.</span>
    <details><summary>ما الذي يُسجَّل؟</summary>هويّتك والسببُ ومعرّفُ المحادثة والعنوان ومعرّفُ الطلب. القراءةُ الرقابيّةُ لا تُغيّر حالةَ القراءة لدى الأطراف، ولا تخوّل تحريرَ رسالةٍ أو حذفَها.</details></div>

@if (session('err'))<div class="note wn">{{ session('err') }}</div>@endif

@if ($needReason)
    {{-- بلا سببٍ لا بيانات: نافذةُ السبب وحدَها — لا وصولٌ غيرُ مسجَّل --}}
    <form method="GET" action="{{ route('oversight.index') }}" class="ov-gate">
        <h3>سببُ الوصول الرقابيّ</h3>
        <p class="tk-hint">إلزاميٌّ ويُسجَّل مع كلِّ فتح.</p>
        <label class="lbl" for="ov-reason">السبب</label>
        <textarea class="inp" id="ov-reason" name="reason" required maxlength="400" rows="3"
               placeholder="مثال: تحقيقٌ في بلاغِ تسريبِ بياناتِ عميل — تذكرة #…"></textarea>
        <button class="btn p" type="submit">🛡️ ابدأ المسحَ الرقابيّ</button>
    </form>
@else
    {{-- السببُ الفعّالُ ظاهرٌ دائماً — يُحمَل في كلِّ فتحٍ ويُدقَّق به --}}
    <div class="ov-why">
        <span>💬 سببُ الوصول: {{ \Illuminate\Support\Str::limit($reason, 90) }}</span>
        <a class="btn ghost xs" href="{{ route('oversight.index') }}">✎ تغييرُ السبب</a>
    </div>

    @include('partials.cc.kpis', ['items' => $kpis])

    @include('partials.cc.tabs', ['tabs' => $tabs, 'active' => $active])

    <div class="ov-files">
        @include('partials.cc.findings', ['rows' => $rows,
            'empty' => 'لا محادثاتٍ ضمنَ نطاقك في هذا التبويب'])
    </div>
@endif

@endsection
