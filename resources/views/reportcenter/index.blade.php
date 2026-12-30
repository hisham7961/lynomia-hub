@extends('layouts.app')
@section('title', 'التقارير')
@section('content')
@php $says = \App\Support\Reports\Schedule\ReportDispatch::SAYS; $R = \App\Support\Reports\Schedule\Recurrence::class; @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">📊</span><div><h2>التقارير</h2><p>اكتب سؤالك، وافتح التقريرَ الذي يجيبه</p></div></div>
<form method="GET" action="{{ route('reportcenter.index') }}" class="sl-ask rc-find" role="search"><label>عمَّ تسأل؟ <input class="inp" type="search" name="q" value="{{ $find }}" maxlength="120" placeholder="من لم يسدّد لنا؟"></label><button class="btn p">ابحث</button>
    @if ($find !== '')<a class="btn ghost" href="{{ route('reportcenter.index') }}">كلُّ التقارير</a>@endif</form>

@if ($plan)
@php $s = $plan['schedule']; $chosen = old('people', $s ? array_column($s['people'], 'id') : []); $fr = old('frequency', $s['frequency'] ?? 'monthly'); @endphp
<section class="sl-next" id="plan" aria-labelledby="rc-p"><h3 id="rc-p">متى يصل «{{ $plan['name'] }}»، ولمن؟</h3>
    <p class="sub">يصل كلَّ مستلمٍ إشعارٌ داخل Hub ورابط، بلا أرقامٍ في النصّ. ويُفحص حقُّه عند كلِّ إرسالٍ وحين يفتح. بتوقيت الكويت.</p>
    <form method="POST" action="{{ route('reportcenter.schedule', $plan['id']) }}" class="sl-task rc-plan">@csrf @method('PUT')
        <label>التكرار <select class="inp" name="frequency">@foreach ($R::ALL as $k => $n)<option value="{{ $k }}" @selected($k === $fr)>{{ $n }}</option>@endforeach</select></label>
        <label class="on-weekly">اليوم <select class="inp" name="weekday">@foreach ($R::DAYS as $k => $n)<option value="{{ $k }}" @selected((int) old('weekday', ($s['frequency'] ?? '') === 'weekly' ? $s['day'] : 7) === $k)>{{ $n }}</option>@endforeach</select></label>
        <label class="on-monthly">يوم الشهر <input class="inp" type="number" name="monthday" min="1" max="{{ $R::LAST_SAFE_DAY }}" value="{{ old('monthday', ($s['frequency'] ?? '') === 'monthly' ? $s['day'] : 3) }}"></label>
        <label>الساعة <select class="inp" name="hour" data-cf>@for ($i = 0; $i < 24; $i++)<option value="{{ $i }}" @selected((int) old('hour', $s['hour'] ?? 9) === $i)>{{ sprintf('%02d:00', $i) }}</option>@endfor</select></label>
        <fieldset class="wide rc-people"><legend>المستلمون، ممّن يفتح هذا التقريرَ اليوم</legend>@foreach ($people as $id => $n)<label class="chk"><input type="checkbox" name="people[]" value="{{ $id }}" @checked(in_array($id, (array) $chosen, true))> {{ $n }}</label>@endforeach</fieldset>
        @foreach (['frequency', 'day', 'monthday', 'hour', 'people', 'people.*'] as $k)@error($k)<p class="sl-note bad" role="alert">{{ $message }}</p>@enderror @endforeach
        <button class="btn p">ابدأ الإرسال</button><a class="btn ghost" href="{{ route('reportcenter.index') }}">لاحقاً</a></form>
</section>
@endif

@if ($find === '' && $saved)
<section class="sl-why" aria-labelledby="rc-m"><h3 id="rc-m">محفوظاتي</h3>
    <ul class="rc-list">@foreach ($saved as $x)<li>
        <div><b>@if ($x['open'])<a href="{{ $x['url'] }}">{{ $x['name'] }}</a>@else{{ $x['name'] }}@endif</b><small>{{ $x['open'] ? $x['title'] . '، ' . $x['about'] : 'لم يعد يفتح لحسابك' }}</small>
            @if ($s = $x['schedule'])
            <small>@if ($s['active']){{ $s['words'] }}. القادم <bdi dir="ltr">{{ $s['next'] }}</bdi>@if (in_array($s['status'], ['failed', 'waiting'], true)). <span @class(['bad' => $s['status'] === 'failed'])>{{ $says[$s['status']] }}</span>@endif
                @else{{ $s['status'] === 'owner_lost' ? $says['owner_lost'] : 'الإرسالُ متوقّف' }}@endif</small>
            @if ($s['active'])<small>{{ implode('، ', array_map(fn ($p) => $p['name'] . ($p['last'] && $p['last'] !== 'sent' ? ' (' . $says[$p['last']] . ')' : ''), $s['people'])) ?: 'لا مستلمَ باقٍ' }}</small>@endif
            @endif</div>
        <div class="rc-acts">@if ($x['open'])@if ($x['fixed'])<small>فترتُه ثابتةٌ فلا يُجدول</small>@else<a class="btn ghost sm" href="{{ route('reportcenter.index', ['plan' => $x['id']]) }}#plan">{{ $x['schedule'] ? 'عدّل الموعد' : 'جدوله' }}</a>@endif @endif
            @if ($x['schedule'] && $x['schedule']['active'])<form method="POST" action="{{ route('reportcenter.schedule.stop', $x['id']) }}">@csrf @method('DELETE')<button class="btn ghost sm">أوقف الإرسال</button></form>@endif
            <form method="POST" action="{{ route('reportcenter.saved.destroy', $x['id']) }}" data-confirm="حذف «{{ $x['name'] }}»{{ $x['schedule'] ? ' وموعده' : '' }}؟">@csrf @method('DELETE')<button class="btn ghost sm">احذف</button></form></div></li>@endforeach</ul>
</section>
@endif
@if ($find === '' && $received)
<section class="sl-why" aria-labelledby="rc-r"><h3 id="rc-r">يصلني من زملائي</h3>
    <ul class="rc-list">@foreach ($received as $x)<li><div><b>{{ $x['name'] }}</b><small>من {{ $x['from'] }}، {{ $x['words'] }}</small></div><div class="rc-acts"><form method="POST" action="{{ route('reportcenter.received.leave', $x['id']) }}">@csrf @method('DELETE')<button class="btn ghost sm">لا ترسله إليّ</button></form></div></li>@endforeach</ul></section>
@endif
@if ($find === '' && count($files))
<section class="sl-why" id="files" aria-labelledby="rc-f"><h3 id="rc-f">ملفّاتي</h3><p class="sub">تبقى يوماً، والحقُّ يُفحص عند كلِّ تنزيل.</p>
    <ul class="rc-list">@foreach ($files as $x)@php $open = in_array($x->id, $opens, true); @endphp<li><div><b>{{ $open ? $x->title : 'ملفُّ تقرير' }}</b><small>@if (! $open)لم يعد يفتح لحسابك@elseif ($x->status === 'ready')جاهز، وسطورُه {{ number_format($x->rows) }}@elseif ($x->status === 'stopped'){{ $x->reason }}@else يُجهَّز: {{ number_format($x->rows) }} من {{ number_format($x->total) }}@endif، <bdi dir="ltr">{{ $x->created_at->format('Y-m-d H:i') }}</bdi></small></div>
        @if ($open && $x->status === 'ready')<div class="rc-acts"><a class="btn ghost sm" href="{{ route('reportcenter.file', $x->id) }}">نزّل</a></div>@endif</li>@endforeach</ul></section>
@endif

@if (! $reports)@include('partials.empty', ['text' => $find === '' ? 'لا تقاريرَ تفتح لحسابك بعد. تظهر هنا بقدر ما تراه من وحدات Hub.' : 'لا تقريرَ يجيب «' . $find . '» ممّا يفتح لحسابك. جرّب كلمةً أخرى: ربح، ذمم، مبيعات، مخزون.'])@endif
@foreach ((! $asks ? \App\Support\Reports\ReportCatalogue::GROUPS : ['' => 'الأقربُ إلى سؤالك']) as $g => $name)
@php $of = $g === '' ? $reports : array_filter($reports, fn ($d) => $d->group === $g); @endphp
@if ($of)<section class="rc-group" aria-labelledby="rc-g{{ $g }}"><h3 id="rc-g{{ $g }}">{{ $name }}</h3>
    <div class="rc-grid">@foreach ($of as $d)<a href="{{ $d->url() }}"><b>{{ $d->question }}</b><span>{{ $d->title }}</span><small>{{ $d->source }}</small></a>@endforeach</div></section>@endif
@endforeach
@endsection
