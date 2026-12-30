{{-- أزرارُ الحسم — نسخةٌ واحدةٌ تستعملها العمليّةُ المحميّةُ وطلبُ العمل معاً.
     `seen_digest` بصمةُ ما عُرض هنا: صفحةُ الطلب تمرّر بصمةَ ما عرضته كلِّه، وغيرُها بصمةَ المحتوى --}}
@php $apSeen = $digest ?? \App\Support\Platform\Approvals\ApprovalContent::digest($row); @endphp
@if (\App\Support\Platform\TwoPeople::blocks(auth()->user(), $row))
    <p class="sub">{{ \App\Support\Platform\TwoPeople::WHY }}.</p>
@else
<div class="apact">
    <form method="POST" action="{{ route('approvals.approve', $row->id) }}"
          data-confirm="{{ $confirm ?? 'اعتماد الطلب؟' }}">
        @csrf<input type="hidden" name="seen" value="{{ $row->version }}"><input type="hidden" name="seen_digest" value="{{ $apSeen }}">
        <button class="btn p" type="submit">{{ $verb ?? '✓ اعتماد' }}</button>
    </form>
    <form method="POST" action="{{ route('approvals.reject', $row->id) }}" class="apno">
        @csrf<input type="hidden" name="seen" value="{{ $row->version }}"><input type="hidden" name="seen_digest" value="{{ $apSeen }}">
        <input class="inp" name="note" placeholder="سبب الرفض (اختياري)" aria-label="سبب الرفض">
        <button class="btn danger" type="submit">✕ رفض</button>
    </form>
</div>
@endif
