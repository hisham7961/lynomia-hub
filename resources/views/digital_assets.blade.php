@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'الأصول الرقمية')
@section('content')
@php
    $v = $d['vault']; $ops = $d['ops'];
    // ما حُجب عن القارئ يُقال «محجوب» في موضعه — لا صفرٌ ولا «لا شيء»
    $hid = $d['hid'];
    $say = fn (string $k, $shown) => isset($hid[$k]) ? 'محجوب' : $shown;
    $not = fn (string $k) => isset($hid[$k]) ? '<p class="wq-nil">لا يشمل المحجوبَ عن دورك: ' . e(implode('، ', $hid[$k])) . '</p>' : '';
    $reusedCount = collect($v['reused'])->sum(fn ($g) => count($g));
    $urgentOwners = collect($d['ownership'])->filter(fn ($o) => $o['urgent']);
    $prodNoBk = collect($ops['dbNoBackup'])->where('prod', true)->count()
              + collect($ops['dbStaleBackup'])->where('prod', true)->count();
@endphp

<div class="lx-head" style="--mh:{{ hub_mod_look('accounts')['color'] }}">
    <span class="lx-ico">🔐</span><div><h2>الأصول الرقمية</h2><p>فُحصت {{ \Illuminate\Support\Carbon::parse($d['at'])->diffForHumans() }}، والنتيجة أعدادٌ لا قيمُ أسرار</p></div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('digital.assets') }}?fresh=1">أعد الفحص</a>
</div>
<ul class="wq-facts2">
    <li class="{{ $urgentOwners->count() ? 'late' : '' }}">@if (isset($hid['urgent']))<b>محجوب</b>أصولٌ بيد مَن غادر @else <b>{{ $urgentOwners->sum('n') }}</b>أصولٌ بيد مَن غادر، {{ $urgentOwners->count() }} حساباً غير نشط @endif</li>
    <li class="{{ $reusedCount ? 'late' : '' }}">@if (isset($hid['secrets']))<b>محجوب</b>أسرارٌ مكرَّرة @else <b>{{ $reusedCount }}</b>أسرارٌ مكرَّرة، {{ count($v['reused']) }} قيمةً تفتح أكثر من باب @endif</li>
    <li class="{{ count($v['weak']) ? 'soon' : '' }}"><b>{{ $say('secrets', count($v['weak'])) }}</b>أسرارٌ ضعيفة من {{ $v['total'] }} سرّاً</li>
    <li class="{{ $prodNoBk ? 'late' : (count($ops['dbStaleBackup']) ? 'soon' : '') }}"><b>{{ $say('backups', count($ops['dbNoBackup']) + count($ops['dbStaleBackup'])) }}</b>نسخٌ متقادمة@if (! isset($hid['backups']) && ! isset($hid['prod']))، {{ $prodNoBk }} منها على الإنتاج @endif</li>
    <li><b>{{ isset($hid['cost']) ? 'محجوب' : number_format($ops['yearlyCost'], 0) }}</b>كلفة الاشتراكات {{ $currency }}@if (! isset($hid['subs']))، {{ count($ops['subsSoon']) }} تنتهي قريباً @endif</li>
</ul>
{{-- الملكية والمغادرة: حلقةُ مفاتيح لكل شخص --}}
<section><header class="wq-h"><h3>من يملك ماذا</h3>@if (! isset($hid['urgent']))<small>غير النشطين أولاً</small>@endif</header>
{!! $not('owners') !!}
<ul class="wq-hold wide">
@forelse ($d['ownership'] as $uid => $o)
    <li class="{{ $o['urgent'] ? 'late' : '' }}"><b>{{ $o['name'] }}</b><em>{{ $o['status'] }}</em><span>{{ $o['n'] }} بيده</span>
        <ul>@foreach (collect($o['items'])->take(8) as $it)<li><a href="{{ route('m.show', [$it['module'], $it['id']]) }}">{{ $it['kind'] }}: {{ \Illuminate\Support\Str::limit($it['label'], 34) }}</a></li>@endforeach @if ($o['n'] > 8)<li>و{{ $o['n'] - 8 }} غيرها</li>@endif</ul></li>
@empty<li class="z">{{ isset($hid['owners']) ? 'لا أصول مرتبطة بأشخاص في ما تراه' : 'لا أصول مرتبطة بأشخاص بعد — اضبط «صاحب الحساب» و«المستخدم المسؤول» لتظهر هنا' }}</li>@endforelse
</ul></section>
{{-- البريد: ما يسقط معه --}}
<section><header class="wq-h"><h3>ما يسقط مع كل صندوق بريد</h3></header>
{!! $not('mail') !!}
<ul class="wq-blast">
@forelse ($d['mail'] as $m)
    <li class="{{ $m['blast'] > 3 ? 'late' : '' }}"><div class="wq-core"><a class="mono ltr" href="{{ route('m.show', ['emails', $m['id']]) }}">{{ $m['address'] }}</a><small>{{ $m['owner'] ?? 'بلا مسؤول' }}، {{ $m['twofa'] === null ? 'التحقّقُ الثنائيّ محجوب' : ($m['twofa'] ? 'بتحقّق ثنائي' : 'بلا تحقّق ثنائي') }}</small></div><b>{{ $m['blast'] }}</b>
        <ul>@foreach ($m['logins'] as $x)<li><a href="{{ route('m.show', ['accounts', $x['id']]) }}">دخول: {{ \Illuminate\Support\Str::limit($x['label'], 26) }}</a></li>@endforeach
            @foreach ($m['recovers'] as $x)<li><a href="{{ route('m.show', ['emails', $x['id']]) }}">استرداد: {{ $x['label'] }}</a></li>@endforeach
            @foreach ($m['vaults'] as $x)<li><a href="{{ route('m.show', ['vault', $x['id']]) }}">سرّ: {{ \Illuminate\Support\Str::limit($x['label'], 24) }}</a></li>@endforeach</ul></li>
@empty<li class="z">{{ isset($hid['mail']) ? 'لا اعتمادَ في ما تراه' : 'لا صندوق بريدٍ يعتمد عليه شيءٌ مسجَّل بعد' }}</li>@endforelse
</ul></section>
<section><header class="wq-h"><h3>صحة الخزنة</h3></header><div class="wq-facets">
    <div><h3>مكرَّرة <small>{{ $say('secrets', count($v['reused'])) }}</small></h3><ul>@forelse ($v['reused'] as $g)<li><span>@foreach ($g as $x)<a href="{{ route('m.show', ['vault', $x['id']]) }}">{{ \Illuminate\Support\Str::limit($x['title'], 28) }}</a>@if (! $loop->last) = @endif @endforeach</span><small>{{ count($g) }} بنفس السرّ، دوّرها جميعاً</small></li>@empty<li class="z">{{ isset($hid['secrets']) ? FieldMask::TEXT : 'لا تكرار' }}</li>@endforelse</ul></div>
    <div><h3>ضعيفة <small>{{ $say('secrets', count($v['weak'])) }}</small></h3><p class="wq-nil">ثمانية محارف فأقل، أو بلا تنوّع</p><ul>@forelse (array_slice($v['weak'], 0, 12) as $x)<li><a href="{{ route('m.show', ['vault', $x['id']]) }}">{{ \Illuminate\Support\Str::limit($x['title'], 34) }}</a><small>{{ $x['type'] ?: '—' }}</small></li>@empty<li class="z">{{ isset($hid['secrets']) ? FieldMask::TEXT : 'لا ضعف مرصود' }}</li>@endforelse</ul></div>
    <div><h3>بلا تدوير ٦ أشهر <small>{{ count($v['stale']) }}</small></h3><ul>@forelse (array_slice($v['stale'], 0, 12) as $x)<li><a href="{{ route('m.show', ['vault', $x['id']]) }}">{{ \Illuminate\Support\Str::limit($x['title'], 34) }}</a><small>منذ {{ $x['days'] }} يوماً</small></li>@empty<li class="z">كلها محدَّثة</li>@endforelse</ul></div>
    <div><h3>يتيمة <small>{{ $say('orphan', count($v['orphan'])) }}</small></h3><p class="wq-nil">بلا شركةٍ ولا مشروعٍ ولا تطبيقٍ ولا خادم</p><ul>@forelse (array_slice($v['orphan'], 0, 12) as $x)<li><a href="{{ route('m.show', ['vault', $x['id']]) }}">{{ \Illuminate\Support\Str::limit($x['title'], 40) }}</a></li>@empty<li class="z">{{ isset($hid['orphan']) ? FieldMask::TEXT : 'كلها مربوطة' }}</li>@endforelse</ul></div>
    <div><h3>من كشف سرّاً (٣٠ يوماً) <small>{{ count($d['reveals']) }}</small></h3><ul>@forelse ($d['reveals'] as $r)<li><span>{{ $r['uname'] ?? '—' }}: {{ \Illuminate\Support\Str::limit((string) $r['name'], 30) }}</span><small><bdi class="mono">{{ $r['ip'] }}</bdi> {{ \Illuminate\Support\Carbon::parse($r['created_at'])->diffForHumans() }}</small></li>@empty<li class="z">لا كشوفات مسجَّلة</li>@endforelse</ul></div>
</div></section>
<section><header class="wq-h"><h3>البنية والحسابات</h3></header><div class="wq-facets">
    <div><h3>قواعد بلا نسخةٍ حديثة <small>{{ $say('backups', count($ops['dbNoBackup']) + count($ops['dbStaleBackup'])) }}</small></h3><ul>@forelse (array_merge($ops['dbNoBackup'], $ops['dbStaleBackup']) as $x)<li><span><a href="{{ route('m.show', ['dbs', $x['id']]) }}">{{ $x['name'] }}</a>@if ($x['prod']) <span class="bdg bad">إنتاج</span>@endif</span><small>{{ array_key_exists('days', $x) ? ($x['days'] === null ? 'بلا تاريخ آخر نسخة' : 'آخر نسخة منذ ' . $x['days'] . ' يوماً') : 'بلا سياسة نسخ' }}</small></li>@empty<li class="z">{{ isset($hid['backups']) ? FieldMask::TEXT : 'كل القواعد منسوخة حديثاً' }}</li>@endforelse</ul></div>
    <div><h3>ما يعتمد على كل خادم وقاعدة <small>{{ count($d['infra']) }}</small></h3>{!! $not('infra') !!}<ul>@forelse (array_slice($d['infra'], 0, 12) as $x)<li><span><a href="{{ route('m.show', [$x['module'], $x['id']]) }}">{{ $x['name'] }}</a> <small>{{ $x['kind'] }}{{ isset($x['env']) && $x['env'] ? '، ' . $x['env'] : '' }}</small></span><b>{{ $x['blast'] }}</b><small>@forelse ($x['deps'] as $k => $n){{ $k }}: {{ $n }} @empty {{ isset($hid['infra']) ? 'لا شيء في ما تراه' : 'لا شيء مرتبطٌ به' }} @endforelse</small></li>@empty<li class="z">{{ isset($hid['infra']) ? 'لا شيء في ما تراه' : 'لا خوادم ولا قواعد مسجَّلة' }}</li>@endforelse</ul></div>
    <div><h3>اشتراكات تنتهي <small>{{ $say('subs', count($ops['subsSoon'])) }}</small></h3><ul>@forelse (array_slice($ops['subsSoon'], 0, 12) as $x)<li><a href="{{ route('m.show', ['accounts', $x['id']]) }}">{{ \Illuminate\Support\Str::limit($x['label'], 32) }}</a><small class="{{ $x['days'] < 0 ? 'late' : ($x['days'] < 15 ? 'soon' : '') }}">{{ $x['at'] }}، {{ $x['days'] < 0 ? 'انتهى منذ ' . abs($x['days']) . ' يوماً' : 'بعد ' . $x['days'] . ' يوماً' }}</small></li>@empty<li class="z">{{ isset($hid['subs']) ? FieldMask::TEXT : 'لا اشتراكات تقترب' }}</li>@endforelse</ul></div>
    @foreach ([['حساباتٌ ناقصة الحماية', 'accounts', 5, 26, 'كل الحسابات مكتملة', [['accountsNoOwner', 'بلا صاحب'], ['accountsNoSecret', 'بلا سرٍّ في الخزنة'], ['accountsNoTwofa', 'غير موثّق']]], ['صناديق بريدٍ ناقصة', 'emails', 6, 60, 'كل الصناديق محميّة', [['mailNoTwofa', 'بلا تحقّق ثنائي'], ['mailNoRecovery', 'بلا بريد استرداد']]]] as [$h, $mod, $take, $len, $none, $sets])
        <div><h3>{{ $h }}</h3><ul>@php $any = false; @endphp @foreach ($sets as [$k, $lbl])@if (isset($hid[$k]))@php $any = true; @endphp<li><span>{{ $lbl }}</span><b>محجوب</b></li>@elseif (count($ops[$k]))@php $any = true; @endphp<li><span>{{ $lbl }}</span><b>{{ count($ops[$k]) }}</b><small>@foreach (array_slice($ops[$k], 0, $take) as $x)<a href="{{ route('m.show', [$mod, $x['id']]) }}">{{ \Illuminate\Support\Str::limit($x['label'], $len) }}</a>@if (! $loop->last)، @endif @endforeach</small></li>@endif @endforeach @unless ($any)<li class="z">{{ $none }}</li>@endunless</ul></div>
    @endforeach
</div></section>
<details class="wq-panel"><summary>كيف يتّسع الجواب؟</summary><div class="wq-pb"><p class="wq-nil">كل ما فوق من حقولٍ تملؤها أصلاً: «صاحب الحساب» و«المستخدم المسؤول» و«البريد الاحتياطي» و«آخر نسخة احتياطية» و«انتهاء الاشتراك»، وربطِ أسرار الخزنة بمشاريعها وخوادمها. التكرار يُكشف بمقارنة بصماتٍ داخل الخادم لا تخرج ولا تُخزَّن، والضعف بالطول والتركيب.</p></div></details>
@endsection
