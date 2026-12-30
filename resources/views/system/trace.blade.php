@extends('layouts.app')
@section('title', 'أثر الطلب')
@section('content')
@include('partials.pagehead', ['icon' => '🧵', 'title' => 'أثر الطلب', 'crumb' => 'النظام',
    'sub' => 'كلُّ ما كتبه طلبٌ واحد عبر الطبقات — تدقيقٌ وأخطاءٌ ورسائلُ وويبهوك وإشعارات، بمعرّفه الواحد'])

{{-- معرّفٌ واحد وخطٌّ واحد: كلُّ طبقةٍ كتبت شيئاً محطةٌ عليه بوقتها --}}
<header class="rz-rid">
    <bdi class="mono ltr">{{ $rid }}</bdi>
    @if ($external)<span class="bdg wn" title="أرسله العميلُ في X-Request-Id — لا يُفترَض تفرّدُه ولا يُشتقّ منه تخويل">خارجي</span>@endif
    @if ($rows)<span>{{ count($rows) }} أثر</span>@endif
    @unless ($isOwner)<small>تُعرض قيودُ التدقيق ضمن نطاقك فقط، وبقيةُ مصادر الأثر للمالك.</small>@endunless
</header>
@if ($kpis)
    @include('partials.cc.kpis', ['items' => $kpis])
@endif
<ol class="rz-hop">
    @forelse ($rows as $row)
        <li class="{{ 't-' . \App\Support\Platform\Severity::tone($row['severity']) }}">
            <time class="mono ltr">{{ $row['at'] }}</time><i aria-hidden="true"></i>
            <div>@if (! empty($row['url']))<a href="{{ $row['url'] }}">{{ $row['title'] }}</a>@else<b>{{ $row['title'] }}</b>@endif
                @if (! empty($row['why']))<p>{{ $row['why'] }}</p>@endif
                <small>{{ \App\Support\Ops\Correlation::KINDS[$row['kind']] ?? $row['kind'] }}، {{ \App\Support\Platform\Severity::label($row['severity']) }}@if (! empty($row['meta']['ip'])), <bdi class="mono ltr">{{ $row['meta']['ip'] }}</bdi>@endif</small></div>
        </li>
    @empty
        <li class="nil">@include('partials.empty', ['icon' => '🧵', 'text' => 'لا أثرَ محفوظاً لهذا المعرّف — معرّفٌ مجهول، أو طلبٌ لم يكتب شيئاً، أو أثرٌ قلّمه الاحتفاظ'])</li>
    @endforelse
</ol>
@if ($rows)<p class="sub">يُعرض حتى {{ \App\Support\Ops\Correlation::LIMIT }} صفٍّ من كل مصدر، الأقدمُ أولاً.</p>@endif
@endsection
