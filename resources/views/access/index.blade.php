@extends('layouts.app')
@section('title', 'تشخيص الوصول')
@section('content')
@component('partials.pagehead', ['icon' => '🔎', 'title' => 'تشخيص الوصول', 'crumb' => 'النظام',
    'sub' => 'ماذا يرى هذا الموظف، ولماذا؟ من محرّك الصلاحية نفسه لا من قائمةٍ مخزّنة'])
    <a class="btn ghost sm" href="{{ route('roles.index') }}">🎭 الأدوار</a>
@endcomponent

{{-- القرار محسوبٌ حيّاً من PermissionInspector عند الاختيار --}}
<div class="ax-who">
    <form method="GET">
        <label for="user">اختر مستخدماً</label>
        <select class="inp" id="user" name="user" data-submit-on-change>
            <option value="">— اختر —</option>
            @foreach ($users as $u)
                <option value="{{ $u->id }}" @selected($selected && (string) $selected->id === (string) $u->id)>{{ $u->name }}{{ ['client' => '، عميل', 'adviser' => '، مستشار من الخارج'][$u->account_type] ?? '' }}</option>
            @endforeach
        </select>
    </form>
</div>

@if (! $selected)
    <div class="ax-none">اختر شخصاً لترى ما يبلغه فعلاً، وما حُجب عنه وسببَ حجبه.</div>
@else
    <section class="ax-id lead">
        <i aria-hidden="true">{{ mb_substr(preg_replace('/[^\p{L}]+/u', '', $selected->name) ?: '؟', 0, 1) }}</i>
        <div><h3>{{ $selected->name }}</h3>
            <dl>
                <div><dt>الحساب</dt><dd>{{ $scope['account_type'] }}</dd></div>
                <div><dt>الدور</dt><dd>{{ $scope['role'] }}</dd></div>
                @if ($scope['is_owner'])<div><dt>الملكية</dt><dd class="ok">مالك — وصولٌ كامل</dd></div>@endif
                <div><dt>الشركات</dt><dd>{{ $scope['companies'] }}</dd></div>
                <div><dt>العملاء</dt><dd>{{ $scope['clients'] }}</dd></div>
                <div><dt>المشاريع</dt><dd>{{ $scope['project_scope'] }}</dd></div>
                <div><dt>الحالة</dt><dd class="{{ $scope['status'] === 'نشط' ? 'ok' : 'bad' }}">{{ $scope['status'] }}</dd></div>
            </dl></div>
    </section>

    {{-- فحصٌ نقطيّ: وحدة+عمليّة ⇒ سلسلةُ الأبواب التي مرّ بها القرار (§59) --}}
    <section class="ax-q">
        <form method="GET">
            <input type="hidden" name="user" value="{{ $selected->id }}">
            <label for="op">هل يستطيع</label>
            <select class="inp" id="op" name="op">
                @foreach ($ops as $ok => $olabel)<option value="{{ $ok }}" @selected($probeOp === $ok)>{{ $olabel }}</option>@endforeach
            </select>
            <label for="module">في</label>
            <select class="inp" id="module" name="module">
                @foreach ($modules as $mk => $md)
                    <option value="{{ $mk }}" @selected($probeModule === $mk)>{{ $md['label'] ?? $mk }} ({{ $mk }})</option>
                @endforeach
            </select>
            <button class="btn p" type="submit">افحص</button>
        </form>
        @if ($probe)
            <p class="ax-v {{ $probe['allowed'] ? '' : 'no' }}">{{ $probe['reason'] }}</p>
            <ol class="ax-ch">
                @foreach ($probe['chain'] as $step)
                    <li class="{{ $step['ok'] ? '' : 'no' }}"><b>{{ $step['step'] }}<span class="vh"> {{ $step['ok'] ? 'مرّ' : 'توقّف' }}</span></b><small>{{ $step['detail'] }}</small></li>
                @endforeach
            </ol>
        @endif
    </section>

    <div class="ax-h"><h3>الصلاحيّة الفعّالة بالوحدات</h3><span class="ax-lg" aria-hidden="true"><span class="h-sky">عرض</span><span class="h-teal">إضافة</span><span class="h-amber">تعديل</span><span class="h-coral">حذف</span></span></div>
    @include('access._matrix')

    @if ($added)
    <div class="ax-h"><h3>ما زِيد له في شركاتٍ بعينها</h3><small>فوق دوره، وليس في غيرها</small></div>
    <ul class="ax-f">
        @foreach ($added as $g)
            <li class="on"><div><b>{{ $g['ops'] }}</b> <span class="sub">في {{ $g['module_label'] }}</span><small>«{{ $g['company'] }}» {{ $g['until'] }}، منحه {{ $g['by'] }}</small></div></li>
        @endforeach
    </ul>
    @endif

    {{-- معاينة التنقّل (§60): مرئيّ مقابل مخفيّ بسببه --}}
    <div class="ax-h"><h3>ما يظهر في قائمته</h3><small>مرئيّ {{ count($nav['visible']) }}، مخفيّ {{ count($nav['hidden']) }}</small></div>
    <div class="ax-chips">
        @forelse ($nav['visible'] as $v)<span title="{{ $v['key'] }}">{{ $v['label'] }}</span>@empty<span>لا وحداتٍ مرئيّة</span>@endforelse
    </div>
    @if (count($nav['hidden']))
    <details class="ax-hid"><summary>المخفيّة وأسبابُها ({{ count($nav['hidden']) }})</summary>
        <ul>@foreach ($nav['hidden'] as $h)<li><b title="{{ $h['key'] }}">{{ $h['label'] }}</b><small>{{ $h['state'] }}: {{ $h['reason'] }}</small></li>@endforeach</ul>
    </details>
    @endif

    @include('access._fineperms', ['fine' => $fine, 'flags' => $flags])
@endif
@endsection
