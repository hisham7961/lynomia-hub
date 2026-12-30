@extends('layouts.app')
@section('title', 'استيراد — ' . $def['label'])
@section('content')
@include('partials.pagehead', ['icon' => '📥', 'title' => 'استيراد إلى ' . $def['label'],
    'crumb' => $def['label'], 'crumbUrl' => route('m.index', $module),
    'back' => route('m.index', $module), 'backLabel' => $def['label']])
<ol class="rz-way" aria-label="خطوات الاستيراد"><li class="now" aria-current="step"><i aria-hidden="true"></i>الملف</li><li><i aria-hidden="true"></i>المطابقة</li><li class="next"><i aria-hidden="true"></i>النتيجة</li></ol>
<form class="rz-drop" method="POST" action="{{ route('m.import.map', $module) }}" enctype="multipart/form-data">
    @csrf
    <span class="rz-grid" aria-hidden="true">@for ($i = 0; $i < 12; $i++)<i></i>@endfor</span>
    <div>
        <h3><label for="rz-file">ملف CSV أو Excel</label></h3>
        <p>السطرُ الأول عناوينُ الأعمدة.</p>
        <input class="inp" id="rz-file" type="file" name="file" accept=".csv,.txt,.xlsx" required>
        @error('file')<div class="ferr">{{ $message }}</div>@enderror
        <div class="rz-do">
            <button class="btn p" type="submit">التالي: مطابقة الأعمدة</button>
            <a class="btn ghost" href="{{ route('m.index', $module) }}">إلغاء</a>
        </div>
    </div>
    <p class="rz-tip">الحقولُ المرجعية كالشركة يُكتب فيها <b>الاسم كما هو في النظام</b>، ويُحلّ تلقائياً.</p>
</form>
@endsection
