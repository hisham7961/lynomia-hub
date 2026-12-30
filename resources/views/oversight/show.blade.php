@extends('layouts.app')
@section('title', 'رقابة: ' . ($conv->title ?: $kindLbl))
@section('content')
@php
    $roleLabels = ['owner' => 'مالك', 'moderator' => 'مشرف', 'member' => 'عضو', 'guest' => 'ضيف'];
@endphp

<div class="tk-top"><h2>{{ $conv->title ?: $kindLbl }}</h2><p>{{ $kindLbl }}، {{ $members->count() }} عضواً، {{ $count }} رسالة</p>
    <a class="btn ghost sm" href="{{ route('oversight.index', ['reason' => $reason]) }}">كل المحادثات</a></div>

{{-- لافتةُ الوصول المُسجَّل — هذه القراءةُ نفسُها دُوّنت في سجل التدقيق (§6) --}}
<div class="ov-seal"><b>وصولُ امتثالٍ — مُسجَّل.</b> <span>💬 سببُ الوصول: {{ $reason }}</span>
    <details><summary>ما الذي سُجّل؟</summary>معرّفك والسبب ومعرّفُ المحادثة والعنوان ومعرّفُ الطلب. قراءةٌ رقابيّةٌ للقراءة فقط — لم تُحرّك إيصالَ قراءةِ أحد، ولا تخوّل تحريرَ رسالةٍ أو حذفَها.</details></div>

@php $at = fn ($v) => $v instanceof \Carbon\CarbonInterface ? $v->format('Y-m-d H:i') : $v; @endphp
<div class="ov-page">
    {{-- محضرٌ لا محادثة: الوقتُ في الهامش، والقولُ في السطر --}}
    <ol class="ov-min">
        @forelse ($items as $m)
            <li class="{{ ! empty($m['deleted']) ? 'del' : '' }}">
                <time class="mono ltr">{{ ! empty($m['at']) ? $at($m['at']) : '' }}</time>
                <div><b>{{ $m['who'] }}</b>
                    @if (! empty($m['pinned']))<span class="bdg" title="مثبّتة">📌 مثبّتة</span>@endif
                    @if (! empty($m['deleted']))<span class="bdg bad" title="سُحبت الرسالة">🗑️ محذوفة</span>@endif
                    <p>{{ $m['body'] }}</p>
                    @foreach ($m['replies'] ?? [] as $rp)
                        <blockquote><b>{{ $rp['who'] }}</b>
                            @if (! empty($rp['deleted']))<span class="bdg bad">محذوفة</span>@endif
                            @if (! empty($rp['at']))<time class="mono ltr">{{ $at($rp['at']) }}</time>@endif
                            <p>{{ $rp['body'] }}</p></blockquote>
                    @endforeach
                </div>
            </li>
        @empty
            <li><div>@include('partials.empty', ['text' => 'لا رسائلَ في هذه المحادثة', 'icon' => '💬'])</div></li>
        @endforelse
    </ol>

    <aside class="cv-crew">
        <h3>الأعضاء <span class="bdg g">{{ $members->count() }}</span></h3>
        @forelse ($members as $mem)
            <div class="cv-p">
                <span class="cv-ava {{ 'h-' . \App\Support\Platform\Modules\Face::hue((string) $mem->user_id) }}"><span>{{ mb_substr($mem->user?->name ?? '؟', 0, 1) }}</span></span>
                <b>{{ $mem->user?->name ?? 'مستخدم محذوف' }}</b>
                <span class="bdg">{{ $roleLabels[$mem->role] ?? $mem->role }}</span>
            </div>
        @empty
            <p class="tk-hint">لا أعضاء مسجّلين</p>
        @endforelse
        <p class="tk-hint">لا نشرَ ولا ردَّ ولا تحرير ولا حذف. كلُّ فتحٍ مُدوَّنٌ في <a href="{{ route('audit.index') }}">سجل التدقيق</a>.</p>
    </aside>
</div>

@endsection
