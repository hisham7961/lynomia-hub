{{-- ذكرُ زملاء: مربّعاتٌ مسمّاة بدل `<select multiple size=1>` الذي كان يعرض «0 selected» ولا يُفهم. $users: معرّف⇐اسم --}}
<details class="mpick">
    <summary class="btn ghost sm">@ اذكر زميلاً</summary>
    <div class="mpick-list" role="group" aria-label="ذكر زملاء (اختياري)">
        @forelse (collect($users)->except(auth()->id()) as $uid => $name)
            <label class="chk"><input type="checkbox" name="mention[]" value="{{ $uid }}"> {{ $name }}</label>
        @empty
            <span class="sub">لا زملاء في نطاقك</span>
        @endforelse
    </div>
</details>
