@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'تقارير للمراجعة')
@section('content')
<div class="hero">
    <div>
        <h2>📥 تقارير للمراجعة</h2>
        <div class="sub">اقبل أو اطلب تنقيحاً يصل الموظفَ بملاحظتك. القبولُ لا يمسّ الساعات.</div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn ghost sm" href="{{ route('reports.index') }}">📊 مركز التقارير</a>
        @if (\App\Support\Ai\Reports\DigestAccess::canUse(auth()->user()))<a class="btn ghost sm" href="{{ route('reports.projects') }}">📁 تقارير حسب المشروع</a>@endif
    </div>
</div>

<div class="pe-seg2">
    <a class="btn {{ $status==='pending'?'':'ghost' }} sm" href="{{ route('reports.review', ['status'=>'pending','scope'=>request('scope')]) }}">بانتظار المراجعة</a>
    <a class="btn {{ $status==='needs_revision'?'':'ghost' }} sm" href="{{ route('reports.review', ['status'=>'needs_revision','scope'=>request('scope')]) }}">يحتاج تنقيحاً</a>
    <a class="btn {{ $status==='accepted'?'':'ghost' }} sm" href="{{ route('reports.review', ['status'=>'accepted','scope'=>request('scope')]) }}">مقبول</a>
    <span class="gap"></span>
    {{-- نطاق الطابور (الجولة 1 · F7): مديرُ المشروع يفتح على «مشاريعي» لا على ضجيج النطاق كلّه --}}
    <a class="btn {{ ($mineOnly ?? false)?'':'ghost' }} sm" href="{{ route('reports.review', ['status'=>$status,'scope'=>'mine']) }}">مشاريعي</a>
    <a class="btn {{ ($mineOnly ?? false)?'ghost':'' }} sm" href="{{ route('reports.review', ['status'=>$status,'scope'=>'all']) }}">كل نطاقي</a>
</div>

<div class="pe-desk">
        @php $wHid = fn (string $k) => FieldMask::hidden('updates', $k); @endphp
        @forelse ($items as $w)
            <article>
                <header><i aria-hidden="true">{{ mb_substr($names[$w->created_by] ?? '؟', 0, 1) }}</i><div><b>{{ $names[$w->created_by] ?? '—' }}</b>
                    <small>@if ($wHid('workDate'))اليوم {{ FieldMask::TEXT }}@else عن {{ optional($w->work_date)->format('Y-m-d') }}، قُدِّم {{ optional($w->submitted_at)->format('m-d H:i') }}@endif</small></div>
                    <span class="mono">{{ $wHid('hours') ? 'الساعات محجوبة' : ($w->hours ? number_format((float)$w->hours,1) . ' س' : '—') }}</span></header>
                <p>{{ $wHid('done') ? 'نص الإنجاز ' . FieldMask::TEXT : \Illuminate\Support\Str::limit($w->done, 220) }}</p>
                <small>{{ $wHid('projectId') ? 'المشروع محجوب' : ($w->project ? FieldMask::title('projects', $w->project) : 'داخليّ') }}@if ($w->task)، {{ FieldMask::title('tasks', $w->task) }}@endif</small>
                @if ($w->progress !== null)<div class="prog" style="--v:{{ min(100, max(0, (float) $w->progress)) }}%"><i></i>{{ (float)$w->progress }}٪</div>@endif
                <footer>
                    @php
                        $isPending = $w->review_status === null || $w->review_status === \App\Support\Workforce\ReportReview::PENDING;
                    @endphp
                    {{-- القرارُ من الطابور نفسِه (الجولة 1 · F7): مديرُ المشروع بلا hr:v كان
                         بلا أيّ سبيلِ فعلٍ — الرابطُ الوحيدُ «مراجعة ↗» خلفَ بوّابةِ HR فيعطيه 403 --}}
                    @if (($canAct[(string) $w->id] ?? false) && $isPending)
                        <form method="post" action="{{ route('reports.review.act', $w->id) }}" style="display:inline-flex;gap:4px">
                            @csrf
                            <button class="btn xs" name="action" value="accept">✅ قبول</button>
                            <button class="btn ghost xs" name="action" value="needs_revision"
                                    data-prompt-field="feedback" data-prompt="ما المطلوب تحسينُه؟ (يصل الموظفَ نصاً)">✏️ تنقيح</button>
                            <input type="hidden" name="feedback" value="">
                        </form>
                    @endif
                    @if (($days[(string) $w->id] ?? null) && hub_can(auth()->user(), 'hr', 'v'))
                        <a class="btn ghost xs" href="{{ route('reports.day', $days[(string) $w->id]) }}">اليوم كاملاً ↗</a>
                    @endif
                </footer>
            </article>
        @empty
            <p class="pe-none">لا تقارير في هذه الحالة ضمن نطاقك.</p>
        @endforelse
</div>
<div style="margin-top:12px">{{ $items->links() }}</div>
@endsection
