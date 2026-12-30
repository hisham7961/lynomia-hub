@extends('layouts.app')
@section('title', 'السياسات والإقرارات')
@section('content')
@php
    $tot = ['n' => count($board), 'full' => 0, 'pend' => 0];
    foreach ($board as $b) { if ($b['state']['pct'] >= 100) $tot['full']++; $tot['pend'] += $b['state']['pending']; }
@endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('policies')['color'] }}">
    <span class="lx-ico">📜</span>
    <div><h2>السياسات والإقرارات</h2><p><b>{{ $tot['n'] }}</b> يلزمها إقرار، <b>{{ $tot['full'] }}</b> اكتملت، <b class="{{ $tot['pend'] ? 'txt-bad' : '' }}">{{ $tot['pend'] }}</b> إقراراً معلّقاً</p></div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('m.index', 'policies') }}">جدول السياسات</a>
    <a class="btn ghost sm" href="{{ route('m.index', 'kb') }}">قاعدة المعرفة</a>
    <a class="btn ghost sm" href="{{ route('m.index', 'policyacks') }}">سجل الإقرارات</a>
</div>
@forelse ($board as $b)
    @php $r = $b['row']; $st = $b['state']; $mk = $b['module']; $mine = collect($st['pendingRows'])->firstWhere('user', auth()->user()->name); @endphp
    <article class="wq-roll {{ $st['total'] && ! $st['pending'] ? 'full' : '' }}">
        <div class="wq-pol">
            <small>{{ $b['label'] }}، نسخة <b class="mono">{{ $st['ver'] }}</b></small>
            <h3><a href="{{ route('m.show', [$mk, $r->id]) }}">{{ $r->title }}</a></h3>
            <p>{{ $r->cat ?: '—' }}@if ($r->eff_date ?? null)<br>سريان {{ substr((string) $r->eff_date, 0, 10) }}@endif
                @if ($r->review_date ?? null)<br>مراجعة {{ substr((string) $r->review_date, 0, 10) }}@endif
                @if ($r->project_id ?? null)<br>مشروع: {{ hub_ref_labels('projects', [$r->project_id])[$r->project_id] ?? '—' }}@endif
                @if ($r->announced_at ?? null)<br>أُعلن {{ \Illuminate\Support\Carbon::parse($r->announced_at)->diffForHumans() }}@endif</p>
            <div class="wq-do">
                @if ($mine)
                    <form method="POST" action="{{ route('acks.ack', [$mk, $r->id]) }}" data-confirm="أقرّ بأنك قرأت «{{ \Illuminate\Support\Str::limit($r->title, 40) }}» نسخة {{ $st['ver'] }}؟">
                        @csrf<button class="btn sm">أقرّ بقراءتها</button></form>
                @endif
                @if (hub_can(auth()->user(), $mk, 'e'))
                    <form method="POST" action="{{ route('acks.announce', [$mk, $r->id]) }}" data-confirm="إبلاغ كل من يعنيهم بهذه النسخة وفتح إقرارٍ معلّق لكلٍّ منهم؟">
                        @csrf<button class="btn ghost sm">أبلغ من يعنيهم</button></form>
                @endif
                @if (hub_can(auth()->user(), 'contracts', 'a'))
                    <a class="btn ghost sm" href="{{ route('esign.index', ['link' => $mk . ':' . $r->id, 'title' => $r->title . ' — إقرار نسخة ' . $st['ver']]) }}">اطلب توقيعاً إلكترونياً</a>
                @endif
            </div>
        </div>
        <div class="wq-names">
            @if (! $st['total'])
                <p class="wq-say wn">لم يُعلَن بعد، فلا أحد يعرف بوجوده. الإبلاغ يفتح لكلٍّ إقراراً باسمه.</p>
            @else
                <p class="wq-count"><b>{{ $st['pct'] }}٪</b> أقرّ {{ $st['done'] }} من {{ $st['total'] }}@if ($st['pending'])، ولم يُقِر {{ $st['pending'] }}@endif</p>
                <ul>
                    @foreach ($st['pendingRows'] as $d)<li><b>{{ $d['user'] }}</b><i>بانتظار إقراره</i></li>@endforeach
                    @foreach ($st['doneRows'] as $d)<li class="ok"><b>{{ $d['user'] }}</b><i>{{ $d['signed'] ? 'وقّع' : 'أقرّ' }}@if ($d['at']) {{ \Illuminate\Support\Carbon::parse($d['at'])->format('Y-m-d H:i') }}@endif</i></li>@endforeach
                </ul>
            @endif
        </div>
    </article>
@empty
    <div class="wq-first"><span class="wq-env" aria-hidden="true"></span><p><b>لا سياسة ولا مقالٍ عليه «إقرار إلزامي»</b>فعّل الخانة على السياسة أو المقال ليظهر هنا.</p></div>
@endforelse
<details class="wq-panel"><summary>كيف تعمل حلقة الإقرار؟</summary>
    <ol class="wq-pb wq-way">
        <li><b>تُعلَن</b><small>يصل إشعارٌ لكل من يعنيهم ويُفتح لكلٍّ إقرارٌ معلّق باسمه.</small></li>
        <li><b>تُقَرّ</b><small>يُحفظ الإقرار بنسخته ووقته وعنوان الشبكة والجهاز.</small></li>
        <li><b>تتحدّث النسخة</b><small>تُوسم الإقرارات السابقة «منتهية بتحديث النسخة» ولا تُمحى، ويُعاد الإبلاغ تلقائياً.</small></li>
        <li><b>المخاطَبون</b><small>كل النشطين، أو أعضاء مشروع السياسة إن رُبطت بمشروع، أو منسوبو شركتها. ومن يريد توقيعاً رسمياً يطلبه على السجل نفسه.</small></li>
    </ol></details>
@endsection
