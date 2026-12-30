{{-- أزرارُ الحسم — نسخةٌ واحدةٌ تستعملها العمليّةُ المحميّةُ وطلبُ العمل معاً --}}
@if (\App\Support\Platform\TwoPeople::blocks(auth()->user(), $row))
    <p class="sub">{{ \App\Support\Platform\TwoPeople::WHY }}.</p>
@else
<div class="apact">
    <form method="POST" action="{{ route('approvals.approve', $row->id) }}"
          data-confirm="{{ $confirm ?? 'اعتماد الطلب؟' }}">
        @csrf<input type="hidden" name="seen" value="{{ $row->version }}">
        <button class="btn p" type="submit">{{ $verb ?? '✓ اعتماد' }}</button>
    </form>
    <form method="POST" action="{{ route('approvals.reject', $row->id) }}" class="apno">
        @csrf<input type="hidden" name="seen" value="{{ $row->version }}">
        <input class="inp" name="note" placeholder="سبب الرفض (اختياري)" aria-label="سبب الرفض">
        <button class="btn danger" type="submit">✕ رفض</button>
    </form>
</div>
@endif
