@extends('layouts.app')
@section('title', 'عنوان رسائل '.$source->name)
@section('content')
<div class="lx-head" style="--mh:var(--petrol)">
    <span class="lx-ico" aria-hidden="true">✉️</span><div><h2>{{ $made->address ? 'عنوان رسائل' : 'سر رسائل' }} «{{ $source->name }}»</h2><p>انسخ ما هنا الآن. لا يظهر مرة أخرى بعد مغادرة الصفحة</p></div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('connect.source', $source->id) }}#messages">عُد إلى المصدر</a>
</div>
<section class="tc-form" aria-labelledby="h-copy"><h3 id="h-copy">أضفه عند المزود</h3>
    @if ($how)<p class="hint">{{ $how }}</p>@endif
    @foreach (['العنوان' => $made->address, 'السر' => $made->secret] as $name => $its)@if ($its !== null)
    <div class="wq-link"><b>{{ $name }}</b><code class="mono ltr">{{ $its }}</code><button class="btn sm" type="button" data-copy="{{ $its }}" data-copied="✓ نُسخ">نسخ</button></div>
    @endif @endforeach
    <p class="tc-none">{{ $made->address ? 'إن ضاع العنوان فأغلقه وأنشئ غيره.' : 'السر السابق يبقى مقبولاً مدة يومين، إلا إن قلت إن غيرنا قد يعرفه.' }}</p>
</section>
@if ($made->hook->state === \App\Models\Connect\ConnectHook::WAITS)
<section class="tc-form" aria-labelledby="h-secret"><h3 id="h-secret">ثم أدخل السر الذي يعطيه المزود <small>لا تُقبل رسالة قبل ذلك</small></h3>
    @include('connect._secret', ['s' => $source, 'd' => ['id' => $made->hook->id, 'seen' => $made->hook->lock_version, 'code' => $made->hook->state], 'isOurs' => false])
</section>
@endif
@endsection
