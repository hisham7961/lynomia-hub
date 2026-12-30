@extends('layouts.app')
@section('title', 'تحرير قالب — ' . $tpl->name)
@section('content')
<div class="modhero" style="--mh:{{ hub_mod_look('contracts')['color'] }}">
    <span class="mhico">📑</span>
    <div>
        <h2>{{ $tpl->name }} <span class="bdg g">الإصدار {{ $tpl->version ?: 1 }}</span>
            @if ($tpl->archived_at)<span class="bdg wn">مؤرشف</span>@endif</h2>
    </div>
    <div class="spacer"></div>
    <div class="rh-acts">
        <a class="btn ghost sm" href="{{ route('esign.index') }}">← مركز التوقيع</a>
        <form method="POST" action="{{ route('esign.tpl.archive', $tpl->id) }}" class="inline">@csrf
            <button class="btn ghost sm" type="submit">{{ $tpl->archived_at ? 'استعادة' : 'أرشفة' }}</button>
        </form>
    </div>
</div>

<div class="wq-tpl">
    {{-- المكتبة بجانب الورقة: انقر فتُدرَج عند المؤشر --}}
    <div class="wq-libs">
        {{-- مكتبة المتغيرات: انقر تُدرَج عند المؤشر — لا أسماء تقنية تُحفظ غيباً --}}
        <div class="wq-lib">
            <h3>المتغيرات</h3>
            <input class="inp" id="varsearch" aria-label="ابحث في المتغيرات" placeholder="ابحث…">
            <div id="varlist" class="wq-scr">
                @foreach ($registry as $group => $vars)
                    <h4>{{ $group }}</h4>
                    @foreach ($vars as $v)
                        <button type="button" class="chip varchip" data-k="{{ $v['k'] }}"
                                title="{{ ($v['desc'] ?? '') }} — مثال: {{ $v['ex'] ?? '' }}{{ !empty($v['req']) ? ' (إلزامي)' : '' }}">{{ $v['label'] }}{!! !empty($v['req']) ? ' <b class="req">*</b>' : '' !!}</button>
                    @endforeach
                @endforeach
            </div>
        </div>
        {{-- مكتبة البنود (v2.123): إدراجٌ نسخٌ بالقيمة — تعديل المكتبة لا يمس وثيقة قديمة --}}
        @php $clauses = \App\Http\Controllers\Web\ContractActionsController::clauses(); @endphp
        <div class="wq-lib">
            <h3>مكتبة البنود</h3>
            <script type="application/json" id="clausedata">@json($clauses)</script>
            <div class="wq-scr">
                @forelse ($clauses as $i => $cl)
                    <div class="wq-cl">
                        <button type="button" class="chip clausechip" data-i="{{ $i }}"
                                title="{{ \Illuminate\Support\Str::limit($cl['body'], 140) }}">{{ $cl['name'] }}</button>
                        <form method="POST" action="{{ route('esign.clause.destroy') }}" class="inline"
                              data-confirm="حذف «{{ $cl['name'] }}» من المكتبة؟ الوثائق التي أُدرج فيها لا تتأثر.">
                            @csrf @method('DELETE')<input type="hidden" name="i" value="{{ $i }}">
                            <button class="lnk sub" aria-label="حذف البند">✕</button>
                        </form>
                    </div>
                @empty
                    <div class="wq-nil">لا بنود محفوظة — احفظ صيغك المعتمدة هنا لتدرجها بنقرة في أي قالب.</div>
                @endforelse
            </div>
            <details><summary class="sub pointer">＋ بند جديد</summary>
                <form method="POST" action="{{ route('esign.clause.store') }}">
                    @csrf
                    <input class="inp" name="name" required maxlength="120" aria-label="اسم البند" placeholder="اسم البند (سرية، إنهاء…)">
                    <textarea class="inp" name="body" required rows="4" maxlength="20000" aria-label="نص البند" placeholder="نص البند — المتغيرات {بين_أقواس} تعمل هنا أيضاً"></textarea>
                    <button class="btn sm">حفظ في المكتبة</button>
                </form>
            </details>
        </div>
    </div>
    <form method="POST" action="{{ route('esign.tpl.update', $tpl->id) }}" id="tplform" class="wq-sheet edit">
        @csrf @method('PUT')
        <label class="vh" for="tn">اسم القالب</label><input class="wq-ttl" id="tn" name="name" required maxlength="160" value="{{ $tpl->name }}">
        <div class="wq-two"><label>التصنيف<input class="inp" name="kind" maxlength="80" value="{{ $tpl->kind }}"></label>
            <label>وصف مختصر<input class="inp" name="descr" maxlength="300" value="{{ $tpl->descr }}"></label></div>
        {{-- محرر البنود المهيكلة: عنوان + نص لكل بند، إعادة ترتيب، وإدراج متغيرات برقاقة --}}
        <div id="blocks" data-init='@json($tpl->blocksOr())'></div>
        <input type="hidden" name="blocks" id="blocksjson">
        <button class="btn ghost sm" type="button" id="addblock">＋ بند جديد</button>
        <label class="wq-why">ما الذي تغيّر ولماذا؟ <small>اختياري، يُحفظ مع الإصدار</small><input class="inp" name="note" maxlength="300"></label>
        <footer><button class="btn p" type="submit">حفظ</button><button class="btn ghost" type="button" id="tplpreview">معاينة</button><small>يلقط إصداراً حين يتغيّر النص.</small></footer>
    </form>
    <aside><h3>الإصدارات</h3>
        @if ($versions->isNotEmpty())<ol class="wq-way">@foreach ($versions as $ver)<li class="done"><b>الإصدار {{ $ver->version }}</b><small>{{ $ver->note ?: 'بلا ملاحظة' }}</small><small class="mono">{{ $ver->created_at->format('m-d H:i') }}</small></li>@endforeach</ol>
        @else<p class="wq-nil">لا لقطات بعد — أول تعديل جوهري يلقط الإصدار الحالي.</p>@endif</aside>
</div>

<div class="modal" id="pvmodal" hidden>
    <div class="modalbox" style="max-width:760px">
        <button class="mclose" type="button" data-hide-target="#pvmodal" aria-label="إغلاق">✕</button>
        <div id="pvbody"></div>
    </div>
</div>
@endsection
