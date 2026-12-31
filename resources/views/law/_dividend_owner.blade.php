{{-- للنموذجين عنوانٌ واحد، فيحمله ما أُرسل منهما --}}
<label>لمن؟<select class="inp" name="owner" @if ($mine) id="f-owner" @endif required><option value="">اختر</option>@foreach ($d['owners'] as $o)<option value="{{ $o['id'] }}" @selected(old('owner') === $o['id'])>{{ $say($o) }}</option>@endforeach</select></label>
