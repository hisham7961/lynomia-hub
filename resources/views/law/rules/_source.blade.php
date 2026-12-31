{{-- مصدرٌ جديدٌ أو تعديلُه: $x أو null --}}
@php $o = fn (string $f, $was = null) => old('do') === 'source' && (string) old('source') === (string) $x?->id ? old($f) : $was; @endphp
<form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="source"><input type="hidden" name="pack" value="{{ $p->id }}">@if ($x)<input type="hidden" name="source" value="{{ $x->id }}">@endif
    <label>نوعُه<select class="inp" name="kind" required>@foreach (\App\Models\LawSource::KINDS as $k => $n)<option value="{{ $k }}" @selected($o('kind', $x?->kind) === $k)>{{ $n }}</option>@endforeach</select></label>
    <label class="wide">عنوانُه كما هو عند جهته<input class="inp" name="title" maxlength="300" value="{{ $o('title', $x?->title) }}" required></label>
    <label>رقمُه وسنتُه<input class="inp" name="reference" maxlength="120" value="{{ $o('reference', $x?->reference) }}"></label>
    <label>الجهةُ التي أصدرته<input class="inp" name="issuer" maxlength="200" value="{{ $o('issuer', $x?->issuer) }}"></label>
    <label>يومُ نشره<input class="inp mono" type="date" name="published_on" max="{{ today()->toDateString() }}" value="{{ $o('published_on', $x?->published_on?->toDateString()) }}"></label>
    <label class="wide">صفحتُه الرسمية<input class="inp" dir="ltr" name="url" maxlength="700" value="{{ $o('url', $x?->url) }}" placeholder="https://"></label>
    <button class="btn">احفظ المصدر</button></form>
