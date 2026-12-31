@extends('layouts.app')
@section('title', 'مراجعة المصادر')
@section('content')
@php $go = fn (array $x) => route('sourcereview.index', array_filter($x + ['company' => $company], fn ($v) => $v !== '' && $v !== null)); @endphp
<div class="lx-head" style="--mh:var(--petrol)">
    <span class="lx-ico" aria-hidden="true">🔗</span><div><h2>مراجعة المصادر</h2><p>ما قد يكون شيئاً واحداً، وما لا يتفق بين المتاجر وأودو وبوابات الدفع والبنك</p></div>
</div>

@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لم تُفعَّل «المصادر الخارجية» لأي شركة بعد. تُفعَّل لكل شركة من صفحة القدرات.' : 'لم تُفعَّل المصادر الخارجية لأيٍّ من شركاتك بعد. التفعيل للمالك.'])
@else
@if (count($companies) > 1)
<form method="GET" action="{{ route('sourcereview.index') }}" class="sl-ask" aria-label="اختيار الشركة">
    <input type="hidden" name="tab" value="{{ $tab }}">
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $company)>{{ $n }}</option>@endforeach</select></label>
    <button class="btn">عرض</button>
</form>
@endif
@php $waits = ['questions' => array_sum($asked), 'cases' => $counts['waiting']]; @endphp
<nav class="tabs" aria-label="ما الذي تراجعه">
    @foreach (\App\Http\Controllers\Web\SourceReviewController::TABS as $k => $n)<a class="tab {{ $k === $tab ? 'on' : '' }}" @if ($k === $tab) aria-current="true" @endif href="{{ $go(['tab' => $k]) }}">{{ $n }}@if ($waits[$k] ?? 0) <b>{{ $waits[$k] }}</b>@endif</a>@endforeach
</nav>
@if ($conflicts['all'] > 0)<p class="sl-note">قال مصدر شيئين مختلفين للحظة واحدة {{ \App\Support\Platform\Counted::of($conflicts['all'], 'time') }}. آخرها: @foreach ($conflicts['last'] as $x)<a href="{{ route('sourcereview.record', ['dataset' => $x['dataset'], 'source' => $x['source'], 'key' => $x['key']]) }}">{{ $x['dataset_label'] }} <bdi>{{ $x['key'] }}</bdi></a>@if (! $loop->last)، @endif @endforeach</p>@endif
@foreach (['many', 'links', 'why', 'seen'] as $k)@error($k)<p class="sl-note bad" role="alert">{{ $message }}</p>@enderror @endforeach
@include('sourcereview._' . $tab)
@endif
@endsection
