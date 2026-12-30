@extends('layouts.app')
@section('title', 'الأدوار والصلاحيات')
@section('content')
@component('partials.pagehead', ['icon' => '🎭', 'title' => 'الأدوار والصلاحيات', 'crumb' => 'النظام',
    'sub' => 'كل دورٍ مفتاح: كل سنٍّ مجموعة، وطولُه بقدر ما يفتح منها'])
    <a class="btn ghost sm" href="{{ route('access.index') }}">🔎 تشخيص الوصول</a>
    <a class="btn p sm" href="{{ route('roles.create') }}">＋ دور جديد</a>
@endcomponent
@php
    use App\Http\Controllers\Web\RoleController as RC;
    $groups = RC::groupedModules();
@endphp
<div class="rk">
@foreach ($roles as $r)
    @php
        $x = $reach[$r->id];
        $flags = is_array($r->flags) ? $r->flags : (json_decode($r->flags ?? '[]', true) ?: []);
        $on = array_keys(array_filter($flags));
        $mx = is_array($r->matrix) ? $r->matrix : (json_decode($r->matrix ?? '[]', true) ?: []);
    @endphp
    <article class="rk-k {{ $r->is_owner ? 'rk-own' : '' }}">
        <div class="rk-key" aria-hidden="true"><span class="rk-bow"></span>
            <span class="rk-shaft">@foreach ($groups as $gl => $g)
                @php $ks = array_keys($g['items']); $sees = $r->is_owner ? count($ks) : count(array_filter($ks, fn ($k) => ! empty($mx[$k]['v']))); $writes = $r->is_owner || count(array_filter($ks, fn ($k) => ! empty($mx[$k]['e']) || ! empty($mx[$k]['a']))); @endphp
                <i style="--p:{{ round($sees / max(1, count($ks)) * 100) }}" data-w="{{ $writes ? 1 : 0 }}" title="{{ $gl }}: {{ $sees }} من {{ count($ks) }}{{ $sees && ! $writes ? '، قراءة فقط' : '' }}"></i>@endforeach</span>
        </div>
        <header><h3>{{ $r->name }}</h3><p>{{ $r->is_owner ? 'مالك النظام' : ($r->scope === 'all' ? 'كل النظام' : 'حسب المشروع') }}، {{ $r->users_count ? $r->users_count . ' مستخدم' : 'بلا مستخدمين' }}</p></header>
        @if ($x['owner'])
            <p class="sub">يفتح كل شيء: يتجاوز المصفوفة والرايات كلها، فلا يُعدَّل ولا يُحذف.</p>
        @else
            <dl class="rk-n">
                <div><dt>يرى</dt><dd>{{ $x['v'] }}</dd></div><div><dt>يعدّل</dt><dd>{{ $x['e'] }}</dd></div><div><dt>يحذف</dt><dd>{{ $x['d'] }}</dd></div>
                @if ($x['fields'])<div><dt>قيد حقل</dt><dd>{{ $x['fields'] }}</dd></div>@endif
            </dl>
        @endif
        @if ($on)<ul class="rk-f">@foreach ($on as $f)<li class="{{ in_array($f, RC::RISKY_FLAGS, true) ? 'hot' : '' }}">{{ RC::FLAGS[$f] ?? $f }}</li>@endforeach</ul>@endif
        @unless ($r->is_owner)
            <footer>
                <a class="btn p sm" href="{{ route('roles.edit', $r) }}">تعديل</a>
                <a class="btn ghost sm" href="{{ route('access.role', $r) }}">معاينة</a>
                <form class="inline" method="POST" action="{{ route('roles.clone', $r) }}">@csrf<button class="btn ghost sm">استنسخ</button></form>
                <form class="inline" method="POST" action="{{ route('roles.destroy', $r) }}" data-confirm="حذف الدور؟">@csrf @method('DELETE')<button class="btn ghost sm dn">حذف</button></form>
            </footer>
        @endunless
    </article>
@endforeach
</div>
<p class="rk-hint">السنُّ الأزرق قراءةٌ بلا كتابة. أسرع طريقٍ لدورٍ جديد: استنسخ أقرب دورٍ قائم، أو ابدأ من <a href="{{ route('roles.create') }}">قالبٍ جاهز</a>.</p>

{{-- ═══ السؤالُ المقلوب: مَن يكتب في كلِّ وحدة؟ (M-F12) ═══
     **والعددُ وحدَه لا يُفرَز**: يُقسَم الضيّقُ ثلاثَ سلالٍ، وكلُّ صنفٍ مع دليله كي يقدر القارئُ أن يخالف. --}}
@php
    $thin = $coverage->where('thin', true);
    $tot  = $coverage->first()['total'] ?? 0;
    $tri = collect($triage ?? []);
    $cls = ['blocked' => ['معطَّلةٌ فعلاً', 'تُستعمل وكتّابُها واحد أو اثنان: هذه وحدها تستحقّ قراراً'],
            'guarded' => ['ضيقُها حارس', 'بنيةٌ أو سجلٌّ حسّاس، والضيقُ مقصود'],
            'idle' => ['لا تُستعمل', 'فارغة بعد، فتوسيعُها لا يغيّر شيئاً']];
    $ord = ['blocked' => 0, 'guarded' => 1, 'idle' => 2];
@endphp
<section class="rk-cov">
    <h3>من يكتب في كل وحدة</h3>
    <p class="sub">{{ $thin->count() }} من {{ $coverage->count() }} وحدة لا يكتب فيها إلا واحدٌ أو اثنان، من أصل {{ $tot }} موظفاً غير موقوف.</p>
    @if ($tri->count())
        <div class="rk-tri">
            @foreach ($cls as $k => [$lbl, $why])<div class="{{ $k === 'blocked' && $tri->where('class', $k)->count() ? 'blocked' : '' }}"><b>{{ $tri->where('class', $k)->count() }}</b><span>{{ $lbl }}</span><small>{{ $why }}</small></div>@endforeach
        </div>
        @if ($tri->where('class', 'blocked')->count())<p class="sub">للتوسيع: <code class="mono ltr">php artisan hub:roles-widen-core-work "اسم الدور"</code></p>@endif
    @endif
    <ul class="rk-ls">
    @foreach ($coverage->sortBy(fn ($c, $mk) => $ord[$tri[$mk]['class'] ?? ''] ?? 3) as $mk => $c)
        @php $t = $tri[$mk] ?? null; $dots = min(12, max($c['viewers'], $c['writers'])); @endphp
        <li>
            <div><b title="{{ $mk }}">{{ $c['label'] }}</b>@if ($c['thin'])<em class="{{ $t['class'] ?? '' }}">{{ $t ? $cls[$t['class']][0] ?? 'ضيّقة' : 'ضيّقة' }}</em>@endif</div>
            <div class="rk-pp">@for ($i = 0; $i < $dots; $i++)<i class="{{ $i < $c['writers'] ? 'w' : '' }}" aria-hidden="true"></i>@endfor<span>يكتب {{ $c['writers'] }}، يقرأ {{ $c['viewers'] }}</span></div>
            <small>@if ($t){{ $t['why'] }}@if ($c['writer_roles']). @endif @endif{{ $c['writer_roles'] ? 'تمنحها: ' . implode('، ', $c['writer_roles']) : 'لا دور يمنح الكتابة' }}</small>
        </li>
    @endforeach
    </ul>
</section>
@endsection
