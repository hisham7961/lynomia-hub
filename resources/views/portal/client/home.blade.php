@extends('layouts.portal')
@section('title', 'مساحة العميل')
@section('content')
@php $none = \App\Support\Collaboration\ClientPortalData::none(...); @endphp

<div class="po-hi">
    <div>
        <h2>أهلاً {{ auth()->user()->name }}</h2>
        <p>
            @if ($clients->isNotEmpty())
                {{ $clients->pluck('name')->join('، ') }}
            @else
                مساحتُك الخاصّة — تظهر هنا مشاريعُك ووثائقُك وفواتيرُك ما إن تتوفّر.
            @endif
        </p>
    </div>
    {{-- (الجولة 2 · G7) بابُ البلاغ في الترويسة — **حاضرٌ ولو كانت المساحةُ خاوية**:
         في المحاكاة توقّف نظامُ العميلِ فوجد فواتيرَ ومحادثاتٍ فارغةً ولا زرَّ بلاغ. --}}
    <a class="btn p" href="{{ route('portal.ticket.create') }}">🎫 أبلغ عن مشكلة</a>
</div>

@php
    // البوابةُ كلُّها خاويةٌ؟ رسالةٌ واحدةٌ صادقةٌ لا أصفارٌ مُلفّقة (§82)
    $anything = $engagements->isNotEmpty() || $projects->isNotEmpty()
        || $documents->isNotEmpty() || $invoices->isNotEmpty() || $conversations->isNotEmpty()
        || $tickets->isNotEmpty();
@endphp

@unless ($anything)
    <div class="cportal-empty">
        <h3>لا بيانات بعد</h3>
        <p>لم تُشارَك معك مشاريعُ أو وثائقُ أو فواتيرُ حتى الآن. سيصلك إشعارٌ حين تتوفّر.</p>
        <p>وإن واجهت عطلاً الآن فلا تنتظر:
            <a href="{{ route('portal.tickets') }}">افتح بلاغاً من «تذاكري»</a>.</p>
    </div>
@else
    {{-- الرحلة: من الاتفاق إلى الفاتورة، محطّةً بعد محطّة --}}
    <ol class="po-way">
        <li class="h-petrol {{ $engagements->isEmpty() ? 'none' : '' }}">
            <header><i aria-hidden="true">🤝</i><h3>ما اتّفقنا عليه</h3><a href="{{ route('portal.engagements') }}">كل الارتباطات</a></header>
            @forelse ($engagements as $e)
                <p><b>{{ \Illuminate\Support\Str::limit($e->name, 60) }}</b> <span class="bdg">{{ $e->status ?: $none('engagements', 'status') }}</span>
                    @if ($e->renewal)<small>يتجدّد {{ $e->renewal ? \Illuminate\Support\Str::of((string) $e->renewal)->substr(0, 10) : $none('engagements', 'renewal') }}</small>@endif</p>
            @empty<p class="none">لا بيانات بعد</p>@endforelse
        </li>
        <li class="h-aqua big {{ $projects->isEmpty() ? 'none' : '' }}">
            <header><i aria-hidden="true">📁</i><h3>ما نعمل عليه</h3><a href="{{ route('portal.projects') }}">كل المشاريع</a></header>
            @forelse ($projects as $p)
                <a class="po-job" href="{{ route('portal.project', $p->id) }}"><b>{{ \Illuminate\Support\Str::limit($p->name, 60) }}</b><em>{{ $p->progress !== null ? (int) round((float) $p->progress) . '٪' : $none('projects', 'progress') }}</em>
                    <span class="po-bar {{ $p->progress === null ? 'none' : '' }}" aria-hidden="true"><i style="--w:{{ max(0, min(100, (float) $p->progress)) }}%"></i></span>
                    <small>{{ $p->status ?: $none('projects', 'status') }}@if ($p->launch_exp)، الإطلاق المتوقّع {{ $p->launch_exp ? \Illuminate\Support\Str::of((string) $p->launch_exp)->substr(0, 10) : $none('projects', 'launch_exp') }}@endif</small></a>
            @empty<p class="none">لا بيانات بعد</p>@endforelse
        </li>
        <li class="h-violet {{ $documents->isEmpty() ? 'none' : '' }}">
            <header><i aria-hidden="true">📄</i><h3>ما سلّمناه من وثائق</h3><a href="{{ route('portal.documents') }}">كل الوثائق</a></header>
            @forelse ($documents as $d)
                <p><a href="{{ route('portal.document', $d->id) }}"><b>{{ \Illuminate\Support\Str::limit($d->name, 60) }}</b></a> <small>{{ $d->cat ?: '' }}</small></p>
            @empty<p class="none">لا بيانات بعد</p>@endforelse
        </li>
        <li class="h-azure {{ $invoices->isEmpty() ? 'none' : '' }}">
            <header><i aria-hidden="true">🧾</i><h3>فواتيرك</h3><a href="{{ route('portal.invoices') }}">كل الفواتير</a></header>
            @forelse ($invoices as $inv)
                <p><a href="{{ route('portal.invoice', $inv->id) }}"><b>{{ $inv->doc_no }}</b></a> <span class="bdg">{{ $inv->state ?: $none('fin', 'state') }}</span>
                    <small>{{ $inv->total === null ? $none('fin', 'total', '0.000') : number_format((float) $inv->total, 3) }} {{ $inv->currency ?: '' }}</small></p>
            @empty<p class="none">لا بيانات بعد</p>@endforelse
        </li>
    </ol>

    <div class="po-talk">
        {{-- تذاكري (الجولة 2 · G7/G5): البلاغُ وحالتُه في مكانٍ واحد --}}
        <section>
            <h3>بلاغاتك <a href="{{ route('portal.tickets') }}">كل التذاكر</a></h3>
            @forelse ($tickets as $t)
                <a href="{{ route('portal.ticket', $t->id) }}"><b>{{ \Illuminate\Support\Str::limit($t->subject, 60) }}</b> <span class="bdg {{ hub_tone((string) $t->status) }}">{{ $t->status ?: $none('tickets', 'status') }}</span></a>
            @empty
                <p>لا بلاغاتِ لك — <a href="{{ route('portal.ticket.create') }}">أبلغ عن مشكلة</a></p>
            @endforelse
        </section>
        <section>
            <h3>محادثاتك <a href="{{ route('portal.conversations') }}">كل المحادثات</a></h3>
            @forelse ($conversations as $c)
                <a href="{{ route('portal.conversation', $c->id) }}"><b>{{ \Illuminate\Support\Str::limit($c->title ?: 'محادثة', 60) }}</b></a>
            @empty<p>لا بيانات بعد</p>@endforelse
        </section>
    </div>
@endunless

@endsection
