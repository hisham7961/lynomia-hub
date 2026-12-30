@extends('layouts.app')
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
        @forelse ($items as $w)
            <article>
                <header><i aria-hidden="true">{{ mb_substr($names[$w->created_by] ?? '؟', 0, 1) }}</i><div><b>{{ $names[$w->created_by] ?? '—' }}</b>
                    <small>عن {{ optional($w->work_date)->format('Y-m-d') }}، قُدِّم {{ optional($w->submitted_at)->format('m-d H:i') }}</small></div>
                    <span class="mono">{{ $w->hours ? number_format((float)$w->hours,1) . ' س' : '—' }}</span></header>
                <p>{{ \Illuminate\Support\Str::limit($w->done, 220) }}</p>
                <small>{{ $w->project?->name ?: 'داخليّ' }}@if ($w->task)، {{ $w->task->title }}@endif</small>
                @if ($w->progress !== null)<div class="prog" style="--v:{{ min(100, max(0, (float) $w->progress)) }}%"><i></i>{{ (float)$w->progress }}٪</div>@endif
                <footer>
                    @php
                        $emp = \App\Support\Workforce\ReportReview::employeeOf($w);
                        $canAct = \App\Support\Workforce\ReportReview::canReview(auth()->user(), $w);
                        $isPending = $w->review_status === null || $w->review_status === \App\Support\Workforce\ReportReview::PENDING;
                    @endphp
                    {{-- القرارُ من الطابور نفسِه (الجولة 1 · F7): مديرُ المشروع بلا hr:v كان
                         بلا أيّ سبيلِ فعلٍ — الرابطُ الوحيدُ «مراجعة ↗» خلفَ بوّابةِ HR فيعطيه 403 --}}
                    @if ($canAct && $isPending)
                        <form method="post" action="{{ route('reports.review.act', $w->id) }}" style="display:inline-flex;gap:4px">
                            @csrf
                            <button class="btn xs" name="action" value="accept">✅ قبول</button>
                            <button class="btn ghost xs" name="action" value="needs_revision"
                                    data-prompt-field="feedback" data-prompt="ما المطلوب تحسينُه؟ (يصل الموظفَ نصاً)">✏️ تنقيح</button>
                            <input type="hidden" name="feedback" value="">
                        </form>
                    @endif
                    @if ($emp && hub_can(auth()->user(), 'hr', 'v'))
                        <a class="btn ghost xs" href="{{ route('reports.day', ['emp'=>$emp->id,'date'=>optional($w->work_date)->format('Y-m-d')]) }}">اليوم كاملاً ↗</a>
                    @endif
                </footer>
            </article>
        @empty
            <p class="pe-none">لا تقارير في هذه الحالة ضمن نطاقك.</p>
        @endforelse
</div>
<div style="margin-top:12px">{{ $items->links() }}</div>
@endsection
