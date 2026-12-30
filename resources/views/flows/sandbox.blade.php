@extends('layouts.app')
@section('title', 'تجربة مسار — ' . $flow->name)
@section('content')
<div class="toolbar">
    <a class="btn ghost sm" href="{{ route('flows.index', ['m' => $flow->module]) }}">→ المسارات</a>
</div>
<div class="hero">
    <div>
        <h2>🧪 تجربة المسار: {{ $flow->name }}</h2>
        <div class="sub">
            شاهد ما <b>سيحدث</b> على سجل حقيقي. <b>لا إشعار يُرسل ولا مهمة تُنشأ ولا حقل يُكتب</b>.
        </div>
    </div>
    <span class="bdg {{ $flow->enabled ? 'ok' : 'g' }}">{{ $flow->enabled ? 'مفعّل' : 'معطّل' }}</span>
</div>

<div class="tc-probe">
    <form method="GET" action="{{ route('flows.sandbox', $flow->id) }}" class="filters">
        <label class="lbl" for="rid">اختر سجلاً من «{{ $def['label'] }}» (أحدث ٢٠)</label>
        <select class="inp" id="rid" name="rid" data-submit-on-change>
            <option value="">— اختر سجلاً للتجربة —</option>
            @foreach ($recent as $row)
                <option value="{{ $row->id }}" @selected($record && $record->id === $row->id)>
                    {{ \Illuminate\Support\Str::limit($row->{$display} ?? $row->id, 50) }}
                </option>
            @endforeach
        </select>
        <noscript><button class="btn sm">تجربة</button></noscript>
    </form>
    @if ($recent->isEmpty())
        <div class="sub" style="margin-top:8px">لا سجلات في هذه الوحدة بعد — أضف سجلاً ثم جرّب المسار عليه.</div>
    @endif
</div>

@if (! $result)
    <section class="tc-last"><h3>محطات المسار</h3>@include('flows._track', ['flow' => $flow, 'mark' => []])</section>
@else
    <div class="tc-verdict {{ $result['ok'] ? 'go' : 'halt' }}"><i aria-hidden="true">{{ $result['ok'] ? '✓' : 'Ⅱ' }}</i>
        <div><small>على «{{ $result['record'] }}»</small>
        @if ($result['ok'])<b>نعم، سيعمل هذا المسار على هذا السجل</b><span>الإجراءات أدناه تُنفَّذ فعلياً عند الحدث الحقيقي.</span>
        @else<b>لن يعمل على هذا السجل</b><span>لم تتحقق كل الشروط، والسبب عند البوابة المغلقة.</span>@endif</div></div>
    {{-- بواباتٌ يمرّ منها السجل ثم ما يقع بعدها --}}
    <ol class="tc-gates">
        @if ($result['statusWhy'])<li class="{{ $result['statusMatch'] ? 'pass' : 'stop' }}"><i aria-hidden="true">{{ $result['statusMatch'] ? '✓' : '✕' }}</i><div><b>مطابقة الحالة: {{ $result['statusMatch'] ? 'مرّ' : 'توقّف' }}</b><span>{{ $result['statusWhy'] }}</span></div></li>@endif
        <li class="{{ ! $result['condWhy'] || $result['condPass'] ? 'pass' : 'stop' }}"><i aria-hidden="true">{{ ! $result['condWhy'] || $result['condPass'] ? '✓' : '✕' }}</i><div><b>الشرط: {{ ! $result['condWhy'] || $result['condPass'] ? 'مرّ' : 'توقّف' }}</b><span>{{ $result['condWhy'] ?: 'بلا شرط — يعمل على كل سجل يطابق الحدث' }}</span></div></li>
        <li class="head"><div><b>{{ $result['ok'] ? 'ما سيحدث' : 'ما كان سيحدث لو تحقق الشرط' }}</b><span>القوالب محلولة بقيم هذا السجل الفعلية.</span></div></li>
        @forelse ($result['actions'] as $a)
            <li class="{{ $result['ok'] ? 'act' : 'act ghosted' }}"><i aria-hidden="true">{{ $a['icon'] }}</i><div><b>{{ $a['label'] }}</b><span class="pre">{{ $a['detail'] }}</span></div></li>
        @empty
            <li class="head"><div><span>لا إجراءات مُعرّفة على هذا المسار.</span></div></li>
        @endforelse
    </ol>
    @unless ($result['ok'])<p class="sub">لن تُنفَّذ هذه الإجراءات على السجل الحالي لأن الشرط لم يتحقق. جرّب سجلاً آخر.</p>@endunless
@endif
<script src="{{ asset('js/pages-tech.js') }}?v={{ config('hub.version') }}" defer></script>
@endsection
