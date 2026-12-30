@extends('layouts.app')
@section('title', 'تقارير حسب المشروع')
@section('content')
<div class="hero">
    <div>
        <h2>📁 تقارير حسب المشروع <span class="bdg i">🤖 ذكاء اصطناعي</span></h2>
        <div class="sub">ملخّصٌ دوريٌّ لكلِّ مشروعٍ من تقاريره اليوميّة.</div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        @if (hub_can(auth()->user(), 'hr', 'v'))<a class="btn ghost sm" href="{{ route('reports.index') }}">📊 مركز التقارير</a>@endif
        @if (\App\Support\Workforce\ReportReview::canReviewAny(auth()->user()))<a class="btn ghost sm" href="{{ route('reports.review') }}">📥 تقارير للمراجعة</a>@endif
    </div>
</div>

@if ($why)
    <div class="pe-say"><span class="bdg wn">متوقّف</span> <span class="sub">{{ $why }}</span></div>
@endif

<form method="get" class="pe-ask">
    <label>المشروع<br>
        <select name="project" class="in" data-submit-on-change="filled">
            <option value="">— اختر مشروعاً —</option>
            @foreach ($options as $oid => $oname)
                <option value="{{ $oid }}">{{ $oname }}</option>
            @endforeach
        </select>
    </label>
    <button class="btn sm">فتح الملخّص</button>
    @if ($waiting > 0)<span class="sub">{{ $waiting }} مشروعاً له تقاريرُ حديثةٌ ينتظر أوّلَ ملخّص</span>@endif
</form>

    @if ($masked)
        @include('partials.empty', ['text' => 'الملخّصاتُ محجوبةٌ عنك: بعضُ حقول التقارير اليوميّة محجوبةٌ في دورك.', 'icon' => '🔒'])
    @else
    <div class="pe-news">
        @forelse ($digests as $dg)
            @php
                $pid = (string) $dg->project_id;
                $behind = isset($latest[$pid]) && $dg->covered_until && $latest[$pid] > $dg->covered_until->format('Y-m-d H:i:s');
                $ov = (string) (((array) $dg->sections)['overview'] ?? '');
                $ovNames = $ov === '' ? [] : \App\Support\Ai\Reports\DigestAccess::names((array) $dg->members);
            @endphp
            <article><h3><a href="{{ route('reports.projects.show', $pid) }}">{{ $names[$pid] ?? '—' }}</a></h3>
                <p>{{ $ov === '' ? '—' : \Illuminate\Support\Str::limit(\App\Support\Ai\Reports\DigestAccess::text($ov, (array) $dg->members, $ovNames), 420) }}</p>
                <footer>{{ (int) $dg->reports_count }} تقريراً، {{ optional($dg->generated_at)->format('Y-m-d H:i') ?: '—' }}
                    @if ($dg->status === 'failed')<span class="bdg bad">أخفق ({{ $dg->error_code }})</span>
                    @elseif ($behind || $dg->status === 'stale')<span class="bdg wn">بانتظار التحديث</span>
                    @else<span class="bdg ok">محدَّث</span>@endif
                </footer></article>
        @empty
            @include('partials.empty', ['text' => 'لا ملخّصاتَ بعد لمشاريعَ في نطاقك', 'icon' => '🤖'])
        @endforelse
    </div>
    @endif
@endsection
