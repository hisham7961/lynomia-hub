@extends('layouts.app')
@section('title', 'قناة الفريق')
@section('content')
@php
    $me = auth()->id();
    $tabs = [
        'all' => ['📜 الكل', null],
        'me'  => ['🔔 ما ذكرني', $pulse['mine'] ?? 0],
        'pin' => ['📌 المثبّت', $pulse['pinned'] ?? 0],
    ];
@endphp

<div class="tk-top"><h2>قناة الفريق</h2><p>ما يهمّ الجميع، و<code>@ الاسم</code> يصل صاحبَه إشعاراً</p></div>

<div class="fd-page">
<main class="fd-main">
<div class="fd-comp">
    <span class="cv-ava {{ 'h-' . \App\Support\Platform\Modules\Face::hue((string) $me) }}"><span>{{ mb_substr(auth()->user()->name ?? '؟', 0, 1) }}</span></span>
    <form method="POST" action="{{ route('comments.store') }}" enctype="multipart/form-data">
        @csrf
        <input type="hidden" name="module" value="feed">
        <label class="vh" for="fd-body">نص المنشور</label>
        <textarea class="inp" id="fd-body" name="body" rows="2" required maxlength="4000"
                  placeholder="بمَ تُخبر الفريق يا {{ \Illuminate\Support\Str::of(auth()->user()->name ?? '')->explode(' ')->first() }}؟"></textarea>
        <div class="fd-tools">
            @include('partials.mention_pick')
            <label class="btn ghost sm pointer">📎 مرفق<input type="file" name="att" class="vh"></label>
            <span class="fd-sp"></span>
            <button class="btn p sm" type="submit">نشر</button>
        </div>
        @error('body')<div class="err">{{ $message }}</div>@enderror
    </form>
</div>

@php $reactions = \App\Http\Controllers\Web\CommentController::reactionsFor($posts->getCollection()); @endphp
@forelse ($posts as $c)
    <article class="fd-post tk-talk {{ $c->pinned ? 'pinned' : '' }}">
        @include('partials._comment', ['c' => $c, 'users' => $users, 'depth' => 0,
                                       'reactions' => $reactions, 'presence' => $presence])
    </article>
@empty
    <div class="fd-post"><div class="empty"><span class="big">
        @if ($tab === 'me') 🔔 @elseif ($tab === 'pin') 📌 @else 📣 @endif</span>
        @if ($tab === 'me')
            لم يذكرك أحدٌ بعد — من ذَكَرك في منشورٍ ظهر هنا وأتاك إشعار.
        @elseif ($tab === 'pin')
            لا منشور مثبّت — ثبّت الإعلان الذي يجب ألّا ينزل مع الوقت.
        @else
            لا منشورات بعد — افتتح القناة بإعلانك الأول 🎉
        @endif
    </div></div>
@endforelse

@include('partials.pagination', ['paginator' => $posts])
</main>

{{-- نبض القناة: قناةٌ يهجرها الفريق تُقال بالأرقام لا تُخفى --}}
<aside class="fd-side">
    <nav class="fd-tabs" aria-label="ما يُعرض">
    @foreach ($tabs as $key => [$label, $n])
        <a class="{{ $tab === $key ? 'on' : '' }}" @if ($tab === $key) aria-current="page" @endif
           href="{{ route('feed') }}{{ $key === 'all' ? '' : '?t=' . $key }}">{{ $label }}@if ($n)<span>{{ $n }}</span>@endif</a>
    @endforeach
    </nav>
    <p class="fd-pulse">🗓 هذا الأسبوع <span><b>{{ $pulse['week'] }}</b> منشوراً</span> من <span><b>{{ $pulse['people'] }}</b> مشاركاً</span>، و<span><b>{{ $pulse['pinned'] }}</b> مثبّت</span></p>
</aside>
</div>
<script @cspNonce>
(function () {
    var ta = document.getElementById('fd-body');
    if (! ta) return;
    ta.addEventListener('input', function () {
        ta.style.height = 'auto'; ta.style.height = Math.min(220, ta.scrollHeight) + 'px';
    });
})();
</script>
@endsection
