@extends('layouts.app')
@section('title', $v['name'].' · النسخة '.$v['version'])
@section('content')
@php
    use App\Support\Connect\Shown\Clock;
    use App\Support\Platform\Counted;
@endphp
<div class="lx-head" style="--mh:var(--petrol)">
    <span class="lx-ico" aria-hidden="true">🧩</span><div><h2>{{ $v['name'] }} · النسخة {{ $v['version'] }}</h2><p>{{ $v['company'] }}</p></div>
    <span class="bdg {{ $v['tone'] }}">{{ $v['said'] }}</span>@if ($v['is_shared'])<span class="bdg">لكل الشركات</span>@endif
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('connectbuild.index') }}">كل الموصلات</a>
</div>
@if (! $v['is_as_written'])<p class="wq-say wn">نص هذه النسخة ليس ما سُلّم. لا يُقرأ بها ولا تُعتمد.</p>@endif
@if ($v['is_shared'] && $v['state'] !== 'in_force')<p class="wq-say wn">ما زالت مشتركة ولم تعد هي المعمول بها. لا تبدأ بها الشركات الأخرى حساباً جديداً.</p>@endif

<section class="sl-src" aria-labelledby="h-who"><h3 id="h-who">من كتبها ولماذا</h3><dl>
    <div><dt>السبب</dt><dd>{{ $v['because'] }}</dd></div>
    <div><dt>كتب فيها</dt><dd>{{ implode('، ', $v['authors']) ?: 'غير معروف' }}@if ($v['written_at'])<small class="sub">سُلّمت {{ Clock::at($v['written_at']) }}</small>@endif</dd></div>
    @if ($v['decided_at'])<div><dt>القرار</dt><dd>{{ $v['said'] }}: {{ $v['decided_by'] ?? 'غير معروف' }}<small class="sub">{{ Clock::at($v['decided_at']) }}@if ($v['decided_why']). {{ $v['decided_why'] }}@endif</small></dd></div>@endif
    <div><dt>جُرّبت على مثال</dt><dd>@forelse ($v['proven'] as $one){{ $one['dataset'] }}: فُهم {{ Counted::of($one['taken'], 'row') }}@if ($one['refused']) ولم يُفهم {{ Counted::of($one['refused'], 'row') }}@endif @if (! $loop->last)، @endif @empty لم تُجرَّب بعد @endforelse</dd></div>
    <div><dt>حسابات تقرأ بها</dt><dd>{{ $v['accounts'] ? Counted::of($v['accounts'], 'account') : 'لا شيء' }}</dd></div>
</dl></section>

<section class="sl-src" aria-labelledby="h-asks"><h3 id="h-asks">ما تسأله</h3><dl>
    <div><dt>الخوادم</dt><dd>@foreach ($v['asks']['hosts'] as $one)<bdi class="wq-fn" dir="ltr">{{ $one }}</bdi>@if (! $loop->last)، @endif @endforeach @if ($v['asks']['fills'])<small class="sub">جزء منها يُكتب لكل حساب: <bdi dir="ltr">{{ implode(', ', $v['asks']['fills']) }}</bdi></small>@endif</dd></div>
    <div><dt>الأسئلة</dt><dd>@foreach ($v['asks']['questions'] as $one)<div><bdi class="wq-fn" dir="ltr">{{ $one }}</bdi></div>@endforeach</dd></div>
    <div><dt>الصلاحيات</dt><dd>@forelse ($v['asks']['rights'] as $one)<bdi class="wq-fn" dir="ltr">{{ $one }}</bdi>@if (! $loop->last)، @endif @empty لم تُذكر @endforelse</dd></div>
</dl></section>

<section class="tc-form" id="difference" aria-labelledby="h-diff"><h3 id="h-diff">{{ $v['over'] ? 'ما تغيّر عن النسخة '.$v['over'] : 'كل ما فيها جديد' }} <small>الخوادم والأسئلة والصلاحيات أولاً</small></h3>
    @forelse ($v['difference'] as $what => $group)
    <details class="wq-more" @if (in_array($what, ['host', 'question', 'right', 'meaning'], true)) open @endif><summary>{{ $group['said'] }} ({{ count($group['those']) }})</summary>
        <div class="sl-src"><dl>@foreach ($group['those'] as $one)<div><dt>{{ $one['place'] }} <span class="bdg {{ ['added' => 'wn', 'removed' => 'bad'][$one['change']] ?? '' }}">{{ $one['said'] }}</span></dt>
            <dd>@if ($one['before'] !== null)<del class="cw-was"><bdi class="wq-fn" dir="auto">{{ $one['before'] }}</bdi></del>@endif @if ($one['now'] !== null)<ins class="cw-now"><bdi class="wq-fn" dir="auto">{{ $one['now'] }}</bdi></ins>@endif @if ($one['is_part'])<small class="sub">يُعرض الجزء الذي تغيّر وحده</small>@endif</dd></div>@endforeach</dl></div></details>
    @empty<p class="tc-none">لا فرق في ما تقوله.</p>@endforelse
</section>

@if ($v['may_turn_down'])
<section class="ai-form" id="decide" aria-labelledby="h-decide"><h3 id="h-decide">القرار</h3>
    @if ($v['may_approve'])
    <p class="tc-none">تعتمد ما تراه أعلاه بعينه. بعدها يُكتب لكل حساب مفتاحه، ويذهب إلى هذه الخوادم وحدها بعد أن يُسمح بها.</p>
    <form method="POST" action="{{ route('connectbuild.decide', $v['id']) }}" data-confirm="تصير هي المعمول بها">@csrf<input type="hidden" name="shown" value="{{ $v['shown'] }}"><button class="btn p" name="do" value="approve">اعتمد النسخة</button></form>
    @else<p class="tc-none">{{ $v['why_not'] }}</p>@endif
    <form method="POST" action="{{ route('connectbuild.decide', $v['id']) }}">@csrf<label>السبب <input class="inp" name="why" value="{{ old('why') }}" required maxlength="300"></label><button class="btn ghost" name="do" value="turn_down">{{ $v['is_own'] ? 'اسحب النسخة' : 'ارفض النسخة' }}</button></form>
</section>
@endif

@if ($v['may_go_on'])
<div class="wq-do">
    <form method="POST" action="{{ route('connectbuild.act', $v['id']) }}">@csrf<button class="btn sm" name="do" value="go_on">ابدأ نسخة بعدها</button></form>
    @if ($v['back_to'])<form method="POST" action="{{ route('connectbuild.act', $v['id']) }}" data-confirm="تعود النسخة {{ $v['back_to'] }} هي المعمول بها. والحسابات القائمة تبقى على نسختها">@csrf<button class="btn ghost sm" name="do" value="back">ارجع إلى النسخة {{ $v['back_to'] }}</button></form>@endif
    @if ($v['may_share'])<form method="POST" action="{{ route('connectbuild.act', $v['id']) }}" @if (! $v['is_shared']) data-confirm="تقرأ بها كل شركة مفعّلة" @endif>@csrf<button class="btn ghost sm" name="do" value="{{ $v['is_shared'] ? 'keep' : 'share' }}">{{ $v['is_shared'] ? 'أبقِها لشركتها' : 'شاركها مع كل الشركات' }}</button></form>@endif
    @if ($v['may_stop'])<form method="POST" action="{{ route('connectbuild.act', $v['id']) }}" data-confirm="يتوقف كل حساب عليها عن القراءة، ولا تُعاد">@csrf<button class="btn danger sm" name="do" value="stop">أوقف النسخة</button></form>@endif
</div>
@endif
@if ($v['state'] === 'in_force' && $v['may_go_on'])<p class="tc-none">لربط حساب به افتحه في <a href="{{ route('connect.provider', $v['key']) }}">دليل المزودين</a>.</p>@endif
@endsection
