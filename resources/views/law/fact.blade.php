@extends('layouts.app')
@section('title', $kind['label'])
@section('content')
@php
    use App\Support\Law\Facts\{FactKey, FactShape};
    $at = ['of' => $of, 'id' => $x->getKey()]; $post = route('law.fact.save', $at); $back = route($of === 'entity' ? 'law.entity' : 'law.company', $x->getKey()) . '#' . ($row?->subject() ?? $key);
    $writes = in_array($do, ['new', 'change', 'correct'], true); $v = fn (string $f) => old("value.$f", $said[$f] ?? null);
    // التصحيحُ يبدأ من أيّام الصفِّ نفسِها، والتغييرُ يومُه جديد
    $from = $do === 'correct' ? $row->from() : ($do === 'new' && $row ? $row->from() : null); $until = $do === 'correct' && $row->superseded_by_id === null ? $row->to() : null;
    $ref = $do === 'correct' && $row->source_module && ! $src['hidden'] ? $row->source_module . ':' . $row->source_id : ($row ? null : hub_str(request()->query('source')));   // ومن جاء من صفحة محضرٍ يجده مختاراً
@endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🏛️</span><div><h2>{{ $kind['label'] }}</h2><p>{{ $name }}</p></div><div class="spacer"></div><a class="btn ghost" href="{{ $back }}">عُد إلى الملفّ</a></div>

@if ($row)
<ul class="sl-src lw-l">@include('law._fact', ['f' => $row, 'src' => $src, 'to' => null])@if ($by)<li><small>كتبها {{ $by }} في <bdi>{{ $row->created_at?->format('Y-m-d') }}</bdi></small></li>@endif</ul>
<nav class="tabs" aria-label="ما الذي حدث لها؟">@foreach ($does as $k => $x2)<a class="tab {{ $k === $do ? 'on' : '' }}" @if ($k === $do) aria-current="page" @endif href="{{ route('law.fact', $at + ['fact' => $row->id, 'do' => $k]) }}">{{ $x2[0] }}</a>@endforeach</nav>
@endif

<form method="POST" action="{{ $post }}" class="sl-next">@csrf<input type="hidden" name="do" value="{{ $do }}">@if ($row)<input type="hidden" name="fact" value="{{ $row->id }}">@endif <input type="hidden" name="key" value="{{ $key }}">
    <p>{{ $does[$do][1] }}</p>
    <div class="sl-task">
@if ($writes)
        @foreach ($kind['fields'] as $f => $spec)@php [$type, $label] = $spec; $must = $spec[2] ?? false; $n = "value[$f]"; @endphp
        @continue ($type === 'entity' && ! $entities)
        @if ($type === 'choice')<label>{{ $label }}<select class="inp" name="{{ $n }}" id="f-value.{{ $f }}" @required($must)><option value="">{{ $must ? 'اختر' : 'لا نعرف' }}</option>@foreach ($spec[3] as $k => $o)<option value="{{ $k }}" @selected((string) $v($f) === (string) $k)>{{ $o }}</option>@endforeach</select></label>
        @elseif ($type === 'country' || $type === 'entity' || $type === 'month')<label>{{ $label }}<select class="inp" name="{{ $n }}" id="f-value.{{ $f }}" @required($must)><option value="">{{ $must ? 'اختر' : ($type === 'entity' ? 'ليس مكتوباً عندنا' : 'لا نعرف') }}</option>@foreach (['country' => $countries, 'entity' => $entities, 'month' => FactShape::MONTHS][$type] as $k => $o)<option value="{{ $k }}" @selected((string) $v($f) === (string) $k)>{{ $o }}</option>@endforeach</select></label>
        @else<label class="{{ in_array($f, ['text', 'address', 'basis', 'evidence', 'need'], true) ? 'wide' : '' }}">{{ $label }}<input class="inp {{ $type === 'text' ? '' : 'mono' }}" name="{{ $n }}" id="f-value.{{ $f }}" value="{{ $v($f) }}" @required($must)
            @if ($type === 'date') type="date" @elseif ($type === 'email') type="email" dir="ltr" @elseif ($type === 'currency') dir="ltr" maxlength="12" placeholder="KWD" @elseif ($type === 'text') maxlength="500" @else inputmode="{{ in_array($type, ['percent', 'amount'], true) ? 'decimal' : 'numeric' }}" @endif></label>@endif
        @endforeach
    </div><div class="sl-task lw-src">
        <label>{{ $do === 'change' ? 'من أيِّ يومٍ تغيّرت؟' : 'من يوم' }}<input class="inp mono" type="date" name="from" id="f-from" value="{{ old('from', $from) }}" required></label>
        <label>إلى يوم، إن انتهت<input class="inp mono" type="date" name="to" id="f-to" value="{{ old('to', $until) }}"></label>
        @if ($sources)<label>المصدر في النظام<select class="inp" name="source" id="f-source"><option value="">بلا سجلّ</option>@foreach ($sources as $g => $rows)<optgroup label="{{ $g }}">@foreach ($rows as $k => $o)<option value="{{ $k }}" @selected(old('source', $ref) === $k)>{{ $o }}</option>@endforeach</optgroup>@endforeach</select></label>@endif
        <label class="wide">من أين عُرفت؟<input class="inp" name="note" id="f-note" maxlength="500" value="{{ old('note', $do === 'correct' ? $row->source_note : null) }}" placeholder="مثل: قالها فلان في اجتماع يوم كذا، أو البند 4 من العقد"></label>
        @if ($do === 'correct')<label class="wide">ما الخطأ الذي تصحّحه؟<input class="inp" name="reason" id="f-reason" maxlength="500" value="{{ old('reason') }}" required></label>@endif
        @if (($kind['by'] ?? '') === FactKey::PAPER)<p class="wq-nil wide">ما كُتب بلا وثيقةٍ يبقى في «ما لا نعرفه» حتى تُربط وثيقتُه.</p>@endif
@elseif ($do === 'end')
        <label>آخرُ يومٍ لها<input class="inp mono" type="date" name="last_day" id="f-last_day" min="{{ $row->from() }}" value="{{ old('last_day') }}" required></label>
        <label class="wide">لماذا انتهت؟<input class="inp" name="note" maxlength="500" value="{{ old('note') }}"></label>
@elseif ($do === 'withdraw')
        <label class="wide">لماذا تُسحب؟<input class="inp" name="reason" id="f-reason" maxlength="500" value="{{ old('reason') }}" required></label>
@endif
    </div>
    @if ($why !== null)<p class="sl-note">{{ $why }}</p>@else<p><button class="btn p">{{ ['new' => 'احفظها', 'change' => 'احفظ التغيير', 'correct' => 'احفظ التصحيح', 'end' => 'أنهِها', 'withdraw' => 'اسحبها', 'verify' => 'تحقّقتُ منها'][$do] }}</button></p>@endif
</form>
@endsection
