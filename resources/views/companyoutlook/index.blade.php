@extends('layouts.app')
@section('title', 'إلى أين نتجه')
@section('content')
@php $on = fn (string $d) => new \Illuminate\Support\HtmlString('<bdi dir="ltr">' . e($d) . '</bdi>'); $dated = fn (string $t) => new \Illuminate\Support\HtmlString(preg_replace('/\d{4}-\d{2}(-\d{2})?/', '<bdi dir="ltr">$0</bdi>', e($t))); $money = fn (?string $v, bool $sign = false) => $v === null ? '—' : \App\Support\Money\Money::group($v, $sign); $cur = $o['currency_label'] ?? ''; @endphp
<div class="lx-head" style="--mh:var(--azure)">
    <span class="lx-ico" aria-hidden="true">🧭</span><div><h2>إلى أين نتجه</h2><p>هل نصل، ومتى يضيق النقد، وماذا أفعل. ما حصل من أودو، وما نتوقعه موسومٌ بأساسه</p></div>
</div>
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لا شركةَ مفعَّلٌ لها «توقع المبيعات والنقد» أو «موازنة المؤشرات» بعد. يُفعَّلان لكلِّ شركةٍ من مركز القدرات، بعد ربطها بحساب أودو.' : 'لم يُفعَّل التوقعُ لأيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
<form method="GET" action="{{ route('companyoutlook.index') }}" class="sl-ask" aria-label="اختيار الشركة والرقم">
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $company)>{{ $n }}</option>@endforeach</select></label>
    <label>الرقم <select class="inp" name="basis" data-submit-on-change>@foreach ($o['bases'] as $k => $n)<option value="{{ $k }}" @selected($k === $o['basis'])>{{ $n }}</option>@endforeach</select></label>
    <button class="btn">عرض</button>
</form>
@include('companyoutlook._reach')
@if ($o['cash'])@include('companyoutlook._cash')@endif
@include('companyoutlook._do')
@foreach ($follow as $of => $next)
    @include('companysales._followup', ['action' => route('companyoutlook.followup', ['of' => $of]), 'reject' => route('companyoutlook.followup.reject', ['of' => $of]), 'fresh' => 'تابِع تدبيرَ النقد بمهمّة',
        'fuNo' => $loop->index, 'why' => $of === 'cash' ? 'اقترحها راصدُ النقد حين توقّع أن ينزل عن الحدّ. لا تُنشأ حتى تعتمدها.' : 'اقترحها راصدُ الموازنة حين تجاوزها المصروفُ أو توقّع تجاوزَها. لا تُنشأ حتى تعتمدها.'])
@endforeach
<section class="sl-src" aria-labelledby="olk-h4"><h3 id="olk-h4">كيف تُحسب</h3>
    <dl><div><dt>{{ $o['reach']['label'] }}</dt><dd>{{ rtrim($o['reach']['definition'], '.') }}.</dd></div>
        <div><dt>آخرُ يومٍ مكتمل</dt><dd>{{ $o['reach']['as_of'] ?? 'غيرُ معلوم' }}@if (($o['cash']['as_of'] ?? null) && $o['cash']['as_of'] !== $o['reach']['as_of'])، والدفاتر {{ $o['cash']['as_of'] }}@endif. وما بعده توقعٌ لا قياس.</dd></div>
        @if ($o['forecast_on'])<div><dt>الموسم</dt><dd>طريقةُ «العام الماضي» تحمل موسمَ السنة الميلاديّة. ورمضانُ ينتقل نحو 11 يوماً كلَّ سنة، ولا نعدّل له: متى وقع في المدى قلناه.</dd></div>@endif</dl></section>
@endif
@endsection
