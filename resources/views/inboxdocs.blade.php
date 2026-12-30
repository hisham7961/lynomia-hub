@extends('layouts.app')
@section('title', 'صندوق الوثائق')
@section('content')
<div class="lx-head" style="--mh:var(--sky)"><span class="lx-ico">📥</span><div><h2>صندوق الوثائق الوارد</h2><p>ارفع أولاً وصنّف لاحقاً</p></div></div>
<div class="wq-inb">
<aside>
    <form class="wq-slot" method="POST" action="{{ route('inboxdocs.store') }}" enctype="multipart/form-data">@csrf
        <label for="upf">ضع ورقةً في الصندوق</label><input class="inp" id="upf" type="file" name="file" required>
        <label class="vh" for="upn">ملاحظة عن الوثيقة</label><input class="inp" id="upn" name="note" placeholder="من أين وصلت؟ ما هي؟ (اختياري)" maxlength="390">
        <button class="btn p">ارفعها إلى الوارد</button>
        @error('file')<span class="ferr">{{ $message }}</span>@enderror
    </form>
    <nav class="wq-trs" aria-label="حالة الوثائق">@foreach (['وارد' => 'تنتظر التصنيف', 'مصنف' => 'صُنّفت'] as $tab => $say)<a class="{{ $st === $tab ? 'on' : '' }}" @if ($st === $tab) aria-current="page" @endif href="{{ route('inboxdocs.index', ['st' => $tab]) }}"><b>{{ $counts[$tab] ?? 0 }}</b><span>{{ $tab }}<small>{{ $say }}</small></span></a>@endforeach</nav>
</aside>
<div>
<ul class="wq-pile">
@forelse ($rows as $doc)
    <li>
        <span class="wq-th" aria-hidden="true"><b>{{ strtoupper(\Illuminate\Support\Str::limit(pathinfo($doc->orig, PATHINFO_EXTENSION) ?: 'ملف', 5, '')) }}</b></span>
        <div class="wq-fi"><a href="{{ route('file.show', $doc->path) }}" target="_blank" rel="noopener"><b>{{ $doc->orig }}</b></a>
            <p>{{ number_format($doc->size / 1024, 0) }} KB، رفعها {{ $users[$doc->uploaded_by] ?? '؟' }} {{ $doc->created_at->diffForHumans() }}</p>
            @if ($doc->note)<p>«{{ $doc->note }}»</p>@endif
            @if ($doc->status === 'مصنف')
                <p>صنّفها {{ $users[$doc->classified_by] ?? '؟' }}
                    @if ($doc->module)<span class="bdg g">{{ hub_mod($doc->module)['label'] ?? $doc->module }}</span>@endif
                    @if ($doc->record_id && $doc->module)<a class="bdg" href="{{ route('m.show', [$doc->module, $doc->record_id]) }}">فتح السجل</a>@endif
                    @if ($doc->kind)<span class="bdg">{{ $doc->kind }}</span>@endif @if ($doc->party)<span class="bdg">{{ $doc->party }}</span>@endif
                    @if ($doc->doc_date)<span class="bdg">{{ $doc->doc_date->format('Y-m-d') }}</span>@endif
                    {{-- النص نفسه يفرّق لا اللون وحده --}}
                    @if ($doc->expiry)<span class="bdg {{ $doc->expiry->isPast() ? 'bad' : 'wn' }}">{{ $doc->expiry->isPast() ? 'منتهية منذ ' : 'تنتهي ' }}{{ $doc->expiry->format('Y-m-d') }}</span>@endif</p>
            @endif
            <div class="wq-fa"><a href="{{ route('file.show', ['path' => $doc->path, 'dl' => 1]) }}" title="تنزيل الوثيقة باسمها الأصلي">تحميل</a>
                @if (hub_is_owner())<form method="POST" action="{{ route('inboxdocs.destroy', $doc->id) }}" data-confirm="حذف الوثيقة؟">@csrf @method('DELETE')<button>حذف</button></form>@endif</div>
        </div>
        @if ($doc->status === 'وارد')
            <details class="wq-peek"><summary>صنّف الوثيقة</summary>
                <form method="POST" action="{{ route('inboxdocs.classify', $doc->id) }}" class="wq-sort">
                    @csrf
                    <div class="crow">
                        <select class="inp" aria-label="الوحدة" name="module">
                            <option value="">— الوحدة (اختياري)</option>
                            @foreach ($modules as $mk => $ml)<option value="{{ $mk }}">{{ $ml }}</option>@endforeach
                        </select>
                        <input class="inp" aria-label="اسم السجل" name="record" placeholder="اسم السجل داخل الوحدة (اختياري)" maxlength="160">
                        <select class="inp" aria-label="الشركة" name="company_id">
                            <option value="">— الشركة</option>
                            @foreach ($companies as $cid => $cn)<option value="{{ $cid }}">{{ $cn }}</option>@endforeach
                        </select>
                    </div>
                    <div class="crow">
                        <input class="inp" aria-label="الجهة" name="party" placeholder="الجهة: مورد/عميل/وزارة…" maxlength="150">
                        <input class="inp" aria-label="نوع الوثيقة" name="kind" placeholder="النوع: فاتورة/عقد/رخصة…" maxlength="50">
                        <label class="sub">تاريخها <input class="inp" type="date" name="doc_date"></label>
                        <label class="sub">تنتهي <input class="inp" type="date" name="expiry"></label>
                        <button class="btn sm">حفظ التصنيف</button>
                    </div>
                    @error('module')<span class="ferr">{{ $message }}</span>@enderror
                    @error('record')<span class="ferr">{{ $message }}</span>@enderror
                </form>
            </details>
        @endif
    </li>
@empty
    <li class="z">{{ $st === 'وارد' ? 'لا وثائق بانتظار التصنيف' : 'لا وثائق مصنفة بعد' }}</li>
@endforelse
</ul>
{{ $rows->links('partials.pagination') }}
</div>
</div>
@endsection
