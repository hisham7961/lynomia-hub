{{-- تعديلُ بندٍ ودليلُه. يتوقع $x و$post --}}
@php use App\Support\Insights\Decisions\Evidence; $mine = old('key') === $x['key']; @endphp
<div class="wq-do">
<details class="wq-more" @if ($mine && old('do') === 'evidence') open @endif><summary>أسند دليلاً</summary>@include('partials.evidence_form', ['do' => 'evidence', 'key' => $x['key']])</details>
<details class="wq-more"><summary>عدّل</summary>
    <form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="points"><input type="hidden" name="key" value="{{ $x['key'] }}"><input type="hidden" name="kind" value="{{ $x['kind'] }}"><input type="hidden" name="place" value="{{ $x['place'] }}">
        <label>البند<textarea class="inp" name="text" rows="2" maxlength="1000" required>{{ $mine && old('do') === 'points' ? old('text') : $x['text'] }}</textarea></label><button class="btn p">احفظ البند</button></form>
    @foreach ($x['evidence']['rows'] as $e)<form method="POST" action="{{ $post }}" class="wq-do">@csrf<input type="hidden" name="do" value="withdraw_evidence"><input type="hidden" name="key" value="{{ $x['key'] }}"><input type="hidden" name="evidence" value="{{ $e['id'] }}"><button class="btn ghost sm" data-confirm="سحب هذا الدليل؟">اسحب «{{ \Illuminate\Support\Str::limit((string) ($e['label'] ?: $e['statement'] ?: $e['url']), 30) }}»</button></form>@endforeach
    <form method="POST" action="{{ $post }}" class="wq-do">@csrf<input type="hidden" name="do" value="drop"><input type="hidden" name="part" value="points"><input type="hidden" name="key" value="{{ $x['key'] }}"><button class="btn ghost sm" data-confirm="حذف هذا البند من المسودة؟">احذف البند</button></form></details>
</div>
