@extends('layouts.app')
@section('title', 'سياسات الذكاء')
@section('content')

{{-- ═══ السياساتُ — طبقةُ تضييقٍ لا نظامَ صلاحيّاتٍ موازٍ ═══

     الوصولُ الفعليّ = تخويلُ Hub ∩ سياسةُ الذكاء.
     فصفٌّ هنا **يمنع ما يُسمَح به، ولا يمنح ما يُمنَع منه أبداً**. --}}

<div class="tk-top"><h2>سياساتُ الذكاء</h2><p>الوصولُ الفعليّ = تخويلُ Hub ∩ السياسة. {{ $rules->where('enabled', true)->count() }} صفٍّ فاعل</p></div>

@include('ai._sections')

@if ($rules->isEmpty())
    <div class="empty">
        <b>لا سياسةَ مكتوبة.</b>
        <div class="sub">ولا تضييقَ إذاً: كلُّ ما يُصرَّح به في Hub يمرّ. أضِف صفّاً أدناه لتبدأ الحوكمة.</div>
    </div>
@else
@php($pName = collect($providers)->pluck('label', 'id'))
@php($mName = collect($models)->pluck('litellm_model_name', 'id'))
<ol class="pl-rules" aria-label="الصفوف مرتّبةً بالأولويّة">
    @foreach ($rules as $r)
        @php($deny = $r->effect === \App\Support\Ai\Governance\AiPolicy::DENY)
        <li class="{{ $deny ? 'deny h-coral' : 'h-teal' }} {{ $r->enabled ? '' : 'off' }}">
            <b class="pl-verb">{{ $deny ? 'منع' : 'سماح' }}</b>
            <div>
                <h3>{{ $r->label }}</h3>
                {{-- القاعدةُ جملةٌ: على من، وفي ماذا، وبأيِّ سقف --}}
                <p>على <span>{{ $r->scope_type }}@if ($r->scope_id) <bdi class="mono">{{ $r->scope_id }}</bdi>@endif</span>
                    @if ($r->purpose) لغرض <span class="mono ltr">{{ $r->purpose }}</span>@endif
                    @if ($r->provider_id) من مزوّد <span title="{{ $r->provider_id }}">{{ $pName[$r->provider_id] ?? $r->provider_id }}</span>@endif
                    @if ($r->model_id) بنموذج <span class="mono ltr" title="{{ $r->model_id }}">{{ $mName[$r->model_id] ?? $r->model_id }}</span>@endif
                    @if (! $r->purpose && ! $r->provider_id && ! $r->model_id) في <span>كلُّ الأبعاد</span>@endif
                    @if ($r->allow_generation === false)، <span>لا توليد</span>@endif
                    @if ($r->allow_tools === false)، <span>بلا أدوات</span>@endif
                    @if ($r->max_output_tokens)، <span>مخرَج ≤ {{ $r->max_output_tokens }}</span>@endif
                    @if ($r->max_calls_per_request)، <span>نداءات ≤ {{ $r->max_calls_per_request }}</span>@endif</p>
                @if ($r->notes)<p class="tk-hint">{{ $r->notes }}</p>@endif
                <small><span class="mono ltr">{{ $r->key }}</span>، أولويّة {{ $r->priority }}، {{ $r->enabled ? 'فاعل' : 'مُعطَّل' }}</small>
            </div>
            @if ($canManage)
            <div class="pv-do">
                <form method="POST" action="{{ route('ai.policies.toggle', $r) }}">@csrf
                    <button class="btn ghost sm">{{ $r->enabled ? '⏸️ تعطيل' : '▶️ تفعيل' }}</button></form>
                <form method="POST" action="{{ route('ai.policies.destroy', $r) }}"
                      data-confirm-native="إزالةُ السياسة «{{ $r->label }}»؟">
                    @csrf @method('DELETE')
                    <button class="btn ghost sm danger">🗑️ إزالة</button></form>
            </div>
            @endif
        </li>
    @endforeach
</ol>
@endif

@if ($canManage)
<div class="ai-form">
    <h3>صفٌّ جديد</h3>
    <div class="tk-hint">
        <b>اتركِ البُعدَ فارغاً ليعني «أيُّ قيمة»</b> لا «لا قيمة». وصفُّ «اسمح»
        يُسمّي نموذجاً يجعل بُعدَ النماذجِ قائمةَ سماحٍ لهذا النطاق.
    </div>
    <form method="POST" action="{{ route('ai.policies.store') }}">@csrf
        <div class="row">
            <label>المفتاح
                <input name="key" required pattern="[a-z0-9._-]+" class="mono ltr"
                       placeholder="no-expensive-models"></label>
            <label>الاسم المعروض
                <input name="label" required maxlength="191" placeholder="منعُ النماذجِ الغالية"></label>
            <label>الأثر
                <select name="effect">
                    <option value="allow">سماح</option>
                    <option value="deny">منع</option>
                </select></label>
            <label>النطاق
                <select name="scope_type">
                    @foreach (\App\Support\Ai\Governance\AiPolicy::SCOPES as $sc)
                        <option value="{{ $sc }}">{{ $sc }}</option>
                    @endforeach
                </select></label>
            <label>معرّفُ النطاق
                <input name="scope_id" class="mono ltr" placeholder="يُترَك فارغاً مع «global»"></label>
        </div>
        <div class="row">
            <label>الغرض
                <select name="purpose">
                    <option value="">أيُّ غرض</option>
                    @foreach ($profiles as $pf)
                        <option value="{{ $pf->key }}">{{ $pf->label }} ({{ $pf->key }})</option>
                    @endforeach
                </select></label>
            <label>المزوّد
                <select name="provider_id">
                    <option value="">أيُّ مزوّد</option>
                    @foreach ($providers as $pv)
                        <option value="{{ $pv->id }}">{{ $pv->label }}</option>
                    @endforeach
                </select></label>
            <label>النموذج
                <select name="model_id">
                    <option value="">أيُّ نموذج</option>
                    @foreach ($models as $md)
                        <option value="{{ $md->id }}">{{ $md->litellm_model_name }}</option>
                    @endforeach
                </select></label>
        </div>
        <div class="row">
            <label>سقفُ رموزِ المخرَج
                <input name="max_output_tokens" type="number" min="1" max="100000"
                       placeholder="بلا سقفٍ من السياسة"></label>
            <label>سقفُ نداءاتِ الطلب
                <input name="max_calls_per_request" type="number" min="1" max="100"
                       placeholder="بلا سقفٍ من السياسة"></label>
            <label>الأولويّة
                <input name="priority" type="number" min="0" max="9999" value="100"></label>
            <label class="row">
                <input type="hidden" name="allow_generation" value="1">
                <input type="checkbox" name="allow_generation" value="0"> امنع التوليد</label>
            <label class="row">
                <input type="hidden" name="allow_tools" value="1">
                <input type="checkbox" name="allow_tools" value="0"> امنع الأدوات</label>
        </div>
        <label>السبب — <span class="mut">يُعرَض للمستخدمِ حين يُمنَع</span>
            <input name="notes" maxlength="1000" placeholder="موقوفٌ حتّى مراجعةِ الكلفة"></label>
        <div><button class="btn p">➕ أضِف السياسة</button></div>
    </form>
</div>
@endif

<details class="tk-more"><summary>كيف تُحكَّم الصفوف؟</summary>
    <p><b>المنعُ يغلب:</b> صفُّ منعٍ واحدٌ يمنع مهما قابله من «اسمح» ومهما كانت أولويّتُه. والأصغرُ رقماً أسبق.</p>
    <p><b>قائمةُ سماحٍ عند أوّلِ تسمية:</b> إن سمّى صفُّ «اسمح» نموذجاً، صار بُعدُ النماذجِ قائمةَ سماحٍ — <b>وما ليس فيها ممنوع</b>. وبُعدٌ لم يُسمَّ لا يُضيَّق.</p>
    <p><b>الأشدُّ يفوز:</b> سقفانِ متطابقانِ يُنتجان الأصغر — <b>والتضييقُ اتّجاهٌ واحد</b>.</p>
    <p><b>والسياسةُ لا تمنح صلاحيّةً لا يملكها صاحبُها أصلاً</b>. وبلا صفٍّ واحدٍ يعمل النظامُ كما كان حرفاً.</p>
</details>

@endsection
