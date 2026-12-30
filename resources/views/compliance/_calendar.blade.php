{{-- تقويمُ العمل كما كتبه المالك. $cal: الشركةُ وبلدُها والناتجُ منهما --}}
@php
    use App\Support\Insights\Duties\WorkDays;
    $mine = hub_is_owner(auth()->user());
    $d = $cal['days'];
    $lists = ['company' => ['لهذه الشركة', $cal['own']]] + ($cal['country'] === '' ? [] : ['country' => ['لكلِّ شركات ' . $cal['country'], $cal['wide']]]);
@endphp
<p class="wq-say"><b>أثرُه على مواعيد الالتزامات وحدَها.</b> لا يغيّر الإجازاتِ ولا الدوامَ ولا الرواتب. والنظامُ لا يعرف عطلةً ولا مدّةً نظامية: ما هنا كتبه المالك.</p>
<dl class="wq-facts"><div><dt>نهاية الأسبوع</dt><dd>{{ $d->weekend === null ? 'لم تُكتب' : implode('، ', array_map(fn ($x) => WorkDays::WEEK[$x], $d->weekend)) }}</dd></div>
    <div><dt>موعدٌ يقع في عطلة</dt><dd>{{ $d->rule === null ? 'لم تُختر قاعدة، فيبقى في يومه' : WorkDays::RULES[$d->rule] }}</dd></div>
    <div><dt>سنواتٌ اكتملت عطلُها</dt><dd>@forelse ($d->years as $y => $src)<span title="{{ $src }}">{{ $y }}</span>{{ $loop->last ? '' : '، ' }}@empty لا سنة. فلا يُجزم في يومٍ أهو يومُ عمل @endforelse</dd></div></dl>
<div class="wq-ws">@foreach ($lists as $for => [$label, $c])
<section class="wq-box"><h4>{{ $label }}</h4>
    @if (! $c || $c->daysOff->isEmpty())<p class="wq-nil">لا عطلةَ مكتوبة.</p>
    @else<ul class="cb-days">@foreach ($c->daysOff as $x)<li><span class="mono">{{ $x->day->toDateString() }}</span><b>{{ $x->name }}</b>@if ($mine)<form method="POST" action="{{ route('compliance.calendar') }}">@csrf<input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="for" value="{{ $for }}"><input type="hidden" name="do" value="drop"><input type="hidden" name="day" value="{{ $x->id }}"><button class="btn ghost xs" data-confirm="حذف «{{ $x->name }}» من {{ $x->day->toDateString() }}؟">احذفها</button></form>@endif</li>@endforeach</ul>@endif
    @if ($c)@foreach ($c->years as $y)<p class="wq-nil">عطلُ {{ $y->year }} مكتملة، من: {{ $y->source }}@if ($mine) <form method="POST" action="{{ route('compliance.calendar') }}" class="cb-in">@csrf<input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="for" value="{{ $for }}"><input type="hidden" name="do" value="unyear"><input type="hidden" name="year" value="{{ $y->year }}"><button class="btn ghost xs">لم تكتمل بعد</button></form>@endif</p>@endforeach @endif
    @if ($mine)
    <details class="wq-more"><summary>أضف عطلة</summary><form method="POST" action="{{ route('compliance.calendar') }}" class="wq-invite">@csrf<input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="for" value="{{ $for }}"><input type="hidden" name="do" value="add">
        <label>اسمُها<input class="inp" name="name" maxlength="160" required></label><label>من يوم<input class="inp mono" type="date" name="from" required></label><label>إلى يوم (إن امتدّت)<input class="inp mono" type="date" name="to"></label><button class="btn p">أضف العطلة</button></form></details>
    <details class="wq-more"><summary>نهاية الأسبوع والقاعدة</summary><form method="POST" action="{{ route('compliance.calendar') }}" class="wq-invite">@csrf<input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="for" value="{{ $for }}"><input type="hidden" name="do" value="week">
        <fieldset class="cb-week"><legend>أيّامُ نهاية الأسبوع</legend>@foreach (WorkDays::WEEK as $n => $x)<label class="chk"><input type="checkbox" name="weekend[]" value="{{ $n }}" @checked(in_array($n, (array) $c?->weekend, true))> {{ $x }}</label>@endforeach</fieldset>
        <label>موعدٌ يقع في عطلة<select class="inp" name="move_rule"><option value="">بلا قاعدة</option>@foreach (WorkDays::RULES as $k => $x)<option value="{{ $k }}" @selected($c?->move_rule === $k)>{{ $x }}</option>@endforeach</select></label><button class="btn p">احفظ</button></form></details>
    <details class="wq-more"><summary>أعلن اكتمال سنة</summary><form method="POST" action="{{ route('compliance.calendar') }}" class="wq-invite">@csrf<input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="for" value="{{ $for }}"><input type="hidden" name="do" value="year">
        <label>السنة<input class="inp mono" type="number" name="year" min="2020" max="2100" value="{{ now()->year }}" required></label><label>المرجعُ الذي نُقلت منه<input class="inp" name="source" maxlength="300" required></label><button class="btn p">أعلن اكتمالها</button></form></details>
    @endif
</section>@endforeach</div>
@if ($errors->any())<p class="sl-note bad" role="alert">{{ $errors->first() }}</p>@endif
@unless ($mine)<p class="wq-nil">يكتب التقويمَ مالكُ النظام.</p>@endunless
