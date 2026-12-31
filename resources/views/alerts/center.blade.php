@extends('layouts.app')
@section('title', 'مركز التنبيهات')
@section('content')
{{-- (WP-6.3 · §9.3) حالةُ التنبيه لا سيلُ إشعاراته: صفٌّ واحد لكل شرطٍ حيّ —
     يظهر ويتكرّر ويُقرّ ويتعافى، وذاكرتُه تنجو من تقليم الإشعارات --}}
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>النظام</span><span aria-hidden="true">‹</span><b>مركز التنبيهات</b></nav>
        <h2>🔔 مركز التنبيهات</h2>
        <div class="sub">الإقرارُ يُسكِت الجرسَ، والعدّادُ يستمرّ حتى يزول الشرط. وما ينتهي قريباً في <a href="{{ route('alerts') }}">التنبيهات الزمنية</a></div>
    </div>
</div>

<div class="se-kp">@include('partials.cc.kpis', ['items' => [
    ['label' => 'مُطلقة الآن', 'value' => $kpi['triggered'], 'tone' => $kpi['triggered'] ? 'bad' : 'ok'],
    ['label' => 'حرجة غير متعافية', 'value' => $kpi['critical'], 'tone' => $kpi['critical'] ? 'bad' : 'ok'],
    ['label' => 'مُقَرٌّ بها', 'value' => $kpi['acknowledged'], 'tone' => $kpi['acknowledged'] ? 'wn' : 'ok'],
    ['label' => 'تعافت خلال ٧ أيام', 'value' => $kpi['resolved7'], 'tone' => 'ok'],
]])</div>

@php $acStatuses = ['triggered' => 'مُطلق', 'acknowledged' => 'مُقَرٌّ به', 'resolved' => 'تعافى']; @endphp
<div class="se-tools">
        <h3>التنبيهات <small>×N مراتُ الرصد في هذه النوبة، والتعافي آليٌّ كلَّ ٥ دقائق</small></h3>
        <form method="GET" class="se-flt">
            <label class="vh" for="st">تصفية بالحالة</label>
            <select class="inp" id="st" name="st" data-submit-on-change>
                <option value="">كل الحالات</option>
                @foreach ($acStatuses as $acK => $acL)
                    <option value="{{ $acK }}" @selected($st === $acK)>{{ $acL }}</option>
                @endforeach
            </select>
            <label class="vh" for="sev">تصفية بالشدّة</label>
            <select class="inp" id="sev" name="sev" data-submit-on-change>
                <option value="">كل الشدّات</option>
                @foreach (\App\Support\Platform\Severity::LEVELS as $acLv)
                    <option value="{{ $acLv }}" @selected($sev === $acLv)>{{ \App\Support\Platform\Severity::LABELS[$acLv] }}</option>
                @endforeach
            </select>
        </form>
    </div>
<ul class="au-bells">
    @forelse ($rows as $ai)
        <li class="{{ $ai->status }} {{ \App\Support\Platform\Severity::tone($ai->severity) }}">
            <div class="au-n"><b>×{{ max(1, (int) $ai->count) }}</b><span>{{ \App\Support\Platform\Severity::label($ai->severity) }}</span></div>
            <div><b>{{ $ai->title }}</b>
                <p>@if ($ai->rule_id && isset($ruleNames[$ai->rule_id]))القاعدة: {{ $ruleNames[$ai->rule_id] }}@if ($ai->subject)، @endif @endif @if ($ai->subject)الموضوع: <bdi class="mono ltr">{{ $ai->subject }}</bdi>@endif</p>
                @if (filled($ai->body ?? null))<p>{{ $ai->body }}</p>@endif
                @if (filled($ai->link ?? null))<p><a href="{{ hub_safe_url($ai->link) }}">افتح مصدر التنبيه</a></p>
                @elseif ($ai->rule_id === null && $ai->module && $ai->record_id && hub_mod($ai->module))<p><a href="{{ route('m.show', [$ai->module, $ai->record_id]) }}">افتح السجلّ</a></p>@endif
                @if ($escalated->has($ai->id))<p>صُعّد {{ \Illuminate\Support\Carbon::parse($ai->escalated_at)->diffForHumans() }} إلى: {{ $escalated[$ai->id] ?: 'حسابٍ لم يعد موجوداً' }}</p>@endif
                {{-- عمرُ النوبة ثلاثُ محطات: أُطلق ← أُقرّ ← تعافى --}}
                <ol><li class="on">{{ $acStatuses['triggered'] }} <small>{{ \Illuminate\Support\Carbon::parse($ai->first_at)->diffForHumans() }}</small></li>
                    <li class="{{ $ai->acknowledged_at ? 'on' : '' }}">{{ $acStatuses['acknowledged'] }} <small>{{ $ai->acknowledged_at ? \Illuminate\Support\Carbon::parse($ai->acknowledged_at)->diffForHumans() : '—' }}</small></li>
                    <li class="{{ $ai->resolved_at ? 'on' : '' }}">{{ \App\Support\Ops\AlertFindings::endedUnrecovered($ai) ? 'أُغلق بلا تعافٍ' : $acStatuses['resolved'] }} <small>{{ $ai->resolved_at ? \Illuminate\Support\Carbon::parse($ai->resolved_at)->diffForHumans() : 'آخر رصد ' . \Illuminate\Support\Carbon::parse($ai->last_at)->diffForHumans() }}</small></li></ol></div>
            <div class="se-act">
                @if (! empty($isOwner))
                    @if ($ai->status === 'triggered')
                        <form method="POST" action="{{ route('alerts.ack', $ai->id) }}">@csrf
                            <button class="btn sm" type="submit" title="يُسكِت الجرسَ ويُبقي العدّاد">👁️ إقرار</button>
                        </form>
                    @endif
                    @if ($ai->incident_id)
                        <a class="btn ghost sm" href="{{ route('m.show', ['incidents', $ai->incident_id]) }}">🚨 الحادثة</a>
                    @elseif ($ai->status !== 'resolved' && ($ai->rule_id !== null || $ai->company_id === null))
                        <form method="POST" action="{{ route('alerts.incident', $ai->id) }}">@csrf
                            <button class="btn ghost sm" type="submit">🚨 افتح حادثة</button>
                        </form>
                    @endif
                @endif
            </div>
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => ($st !== '' || $sev !== '') ? 'لا تنبيهات بهذه التصفية' : 'لا تنبيهات نافذية بعد — تُكتب حين تُطلِق قاعدةٌ ذاتُ مصدرٍ مسمّى (تُنشأ من وحدة «قواعد التنبيه» بحقلَي المصدر والنافذة)، والتقييمُ كلَّ ٥ دقائق'])</li>
    @endforelse
</ul>
{{ $rows->links('partials.pagination') }}
@endsection
