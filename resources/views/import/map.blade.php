@extends('layouts.app')
@section('title', 'مطابقة الأعمدة — ' . $def['label'])
@section('content')
@include('partials.pagehead', ['icon' => '🔗', 'title' => 'مطابقة أعمدة الملف بحقول ' . $def['label'],
    'crumb' => $def['label'], 'crumbUrl' => route('m.index', $module),
    'sub' => number_format($total) . ' صف في الملف'])
<ol class="rz-way" aria-label="خطوات الاستيراد"><li class="done"><i aria-hidden="true"></i>الملف</li><li class="now" aria-current="step"><i aria-hidden="true"></i>المطابقة</li><li><i aria-hidden="true"></i>النتيجة</li></ol>
{{-- عمودُ الملف يمينٌ وحقلُه يسار، وبينهما وصلةٌ: خضراءُ إن طُوبق، ومنقّطةٌ إن يُتجاهل --}}
<form method="POST" action="{{ route('m.import.run', $module) }}">
    @csrf
    <p class="rz-note">طوبقت الأعمدةُ المتشابهة تلقائياً. العمودُ بلا حقلٍ يُتجاهل.</p>
    <ul class="rz-map">
        @foreach ($headers as $i => $h)
            <li>
                <div class="rz-col"><b>{{ $h !== '' ? $h : 'عمود ' . ($i + 1) }}</b>
                    <small>{{ \Illuminate\Support\Str::limit(collect($sample)->pluck($i)->filter()->implode('، '), 50) ?: 'بلا بيانات في العيّنة' }}</small></div>
                <i class="rz-wire" aria-hidden="true"></i>
                <div class="rz-to"><select class="inp" name="map[{{ $i }}]" aria-label="حقلُ العمود {{ $h !== '' ? $h : $i + 1 }}">
                                <option value="">— تجاهل —</option>
                                @foreach ($def['fields'] as $f)
                                    @continue(in_array($f['type'], ['file', 'img', 'sec'], true))
                                    <option value="{{ $f['key'] }}" @selected(($auto[$i] ?? '') === $f['key'])>{{ $f['label'] }}{{ ! empty($f['required']) ? ' *' : '' }}{{ $f['type'] === 'ref' ? ' (بالاسم)' : '' }}</option>
                                @endforeach
                </select></div>
            </li>
        @endforeach
    </ul>
    <div class="formfoot">
        <button class="btn p" type="submit">استيراد {{ number_format($total) }} صف</button>
        <a class="btn ghost" href="{{ route('m.import', $module) }}">ملف آخر</a>
    </div>
</form>
@endsection
