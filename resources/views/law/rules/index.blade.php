@extends('layouts.app')
@section('title', 'القواعد القانونية')
@section('content')
@php use App\Support\Law\Rules\RuleScope; use App\Support\Platform\Counted; $me = auth()->user(); @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">⚖️</span><div><h2>القواعد القانونية</h2><p>ما يلزم الكيانَ في دولته، بمصدره ومن راجعه. والدولةُ التي لا قواعدَ معتمدةً لها يُقال عنها: لا نعرف ما يلزم هنا.</p></div><div class="spacer"></div>@if (\App\Support\Law\Rules\Simulation::reads($me))<a class="btn ghost" href="{{ route('law.rules.entering') }}">قبل دخول دولة</a>@endif @if (\App\Support\Ai\Research\Law\LawDrafting::may(auth()->user()))<a class="btn ghost" href="{{ route('law.rules.drafting') }}">مساعدة الصياغة</a>@endif<a class="btn ghost" href="{{ route('law.rules.people') }}">المؤهَّلون لمراجعتها</a></div>
@if ($rows)
<div class="tblwrap"><table class="tbl"><thead><tr><th scope="col">الدولة</th><th scope="col">الحال</th><th scope="col">ما يسري اليوم</th><th scope="col">ما ينتظر</th></tr></thead><tbody>
    @foreach ($rows as $x)<tr><td><a href="{{ route('law.rules.pack', $x['pack']->id) }}">{{ $x['name'] }}</a></td>
        <td><span class="bdg {{ $x['open'] ? 'ok' : 'wn' }}">{{ $x['open'] ? 'يُحكم بها' : 'لا يُحكم بها بعد' }}</span></td>
        <td>{{ $x['rules'] ? Counted::of($x['rules'], 'rule') : 'لا قاعدةَ معتمدة' }}</td>
        <td><div class="lw-c">@if ($x['signed'])<span class="cb-l">{{ Counted::of($x['signed'], 'version') }} للاعتماد</span>@endif @if ($x['review'])<span class="cb-l">{{ Counted::of($x['review'], 'rule') }} للنظر</span>@endif @if (! $x['signed'] && ! $x['review'])—@endif</div></td></tr>@endforeach</tbody></table></div>
@else
    @include('partials.empty', ['art' => 'empty', 'text' => 'لم تُكتب قواعدُ أيِّ دولةٍ بعد. لا يأتي النظامُ بقانون: يكتبها أهلُه، ويوقّعها مؤهَّل، ويعتمدها شخصٌ ثانٍ.'])
@endif
@if (RuleScope::writes($me))
<section class="sl-src lw-c"><h3>ابدأ قواعدَ دولة</h3><form method="POST" action="{{ route('law.rules.act') }}" class="wq-invite">@csrf<input type="hidden" name="do" value="pack">
    <label>الدولة<select class="inp" name="country" id="f-country" required><option value="">اختر</option>@foreach ($countries as $k => $n)<option value="{{ $k }}" @selected(old('country') === $k)>{{ $n }}</option>@endforeach</select></label><button class="btn p">ابدأ</button></form></section>
@endif
@endsection
