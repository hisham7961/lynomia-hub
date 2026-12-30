@extends('layouts.app')
@section('title', 'باني الحقول المخصصة')
@section('content')
<div class="hero">
    <div>
        <h2>🧩 باني الحقول المخصصة</h2>
        <div class="sub">حقلٌ تضيفه هنا يظهر فوراً في نموذج الوحدة وصفحة سجلّها</div>
    </div>
</div>

{{-- يسارٌ يختار الوحدة، ووسطٌ يُري الحقولَ كما ستظهر في النموذج، ثم صانعُ الحقل --}}
<form method="GET" class="rz-pick">
    <label for="rz-m">الوحدة</label>
    <select class="inp" id="rz-m" name="m" data-submit-on-change>
        <option value="">— اختر الوحدة —</option>
        @foreach (hub_modules() as $mk => $md)
            <option value="{{ $mk }}" @selected($module === $mk)>{{ $md['label'] }}</option>
        @endforeach
    </select>
    <noscript><button class="btn sm">عرض</button></noscript>
</form>
@if (! $module)
    @include('partials.empty', ['icon' => '🧩', 'text' => 'اختر وحدةً لترى حقولها المضافة وتزيد عليها'])
@else
<div class="rz-fields">
    <section class="rz-sheet" aria-labelledby="rz-fh">
        <header><h3 id="rz-fh">حقول «{{ hub_mod($module)['label'] }}» المضافة</h3><b>{{ count($fields) }}</b></header>
        <ul>
            @forelse ($fields as $f)
                @php $ft = $f['type'] ?? 'text'; @endphp
                <li>
                    <div><b>{{ $f['label'] }} @if (! empty($f['required']))<i class="req" title="إلزامي">*</i>@endif</b>
                        <small>{{ $types[$ft] ?? $ft }}{{ $ft === 'ref' ? ' ← ' . ($refs[$f['ref']] ?? $f['ref']) : '' }}، <bdi class="mono ltr">{{ $f['key'] }}</bdi></small></div>
                    <div class="rz-as {{ 'is-' . $ft }}" aria-hidden="true">@if (! empty($f['options']))@foreach ($f['options'] as $o)<span>{{ $o }}</span>@endforeach @endif</div>
                    <form method="POST" action="{{ route('fields.destroy', [$module, $f['key']]) }}" data-confirm="حذف الحقل من النماذج؟ القيم المخزنة تبقى.">
                        @csrf @method('DELETE')<button class="btn ghost xs" aria-label="حذف {{ $f['label'] }}">حذف</button>
                    </form>
                </li>
            @empty
                <li class="nil">لا حقول مضافة لهذه الوحدة بعد</li>
            @endforelse
        </ul>
    </section>
    <section class="rz-make ff" aria-labelledby="rz-nh">
        <h3 id="rz-nh">حقل جديد</h3>
        <form method="POST" action="{{ route('fields.store') }}">
            @csrf
            <input type="hidden" name="m" value="{{ $module }}">
            <div class="fg">
                <div class="fld fw"><label>اسم الحقل <b class="req">*</b></label>
                    <input class="inp" name="label" value="{{ old('label') }}" required maxlength="120" placeholder="مثال: رقم السجل التجاري">
                    @error('label')<span class="ferr">{{ $message }}</span>@enderror</div>
                <div class="fld"><label>النوع <b class="req">*</b></label>
                    <select class="inp" name="type">
                        @foreach ($types as $tk => $tl)<option value="{{ $tk }}" @selected(old('type') === $tk)>{{ $tl }}</option>@endforeach
                    </select></div>
                <div class="fld"><label>خيارات القائمة <span class="sub">(للقائمة فقط — مفصولة بفواصل)</span></label>
                    <input class="inp" name="options" value="{{ old('options') }}" placeholder="خيار أ، خيار ب، خيار ج">
                    @error('options')<span class="ferr">{{ $message }}</span>@enderror</div>
                <div class="fld"><label>نوع المرجع <span class="sub">(للمرجع فقط)</span></label>
                    <select class="inp" name="ref">
                        <option value=""></option>
                        @foreach ($refs as $rk => $rl)<option value="{{ $rk }}" @selected(old('ref') === $rk)>{{ $rl }}</option>@endforeach
                    </select>
                    @error('ref')<span class="ferr">{{ $message }}</span>@enderror</div>
                <div class="fld fw"><label class="chk"><input type="checkbox" name="required" value="1" @checked(old('required'))> حقل إلزامي</label></div>
            </div>
            <div class="formfoot"><button class="btn p">إضافة الحقل</button></div>
        </form>
        <small>للاستيراد من ملف: عنوانُ العمود <bdi class="mono ltr">cf_*</bdi></small>
    </section>
</div>
@endif
@endsection
