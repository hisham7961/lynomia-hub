{{-- الاسمُ وما كُتب للحساب. تغييرُ ما كُتب ينهي الصلاحيةَ التي أُعطيت للمكان الأوّل. المتغيّرات: $p، $a --}}
<form method="POST" action="{{ route('connect.account.change', $a->id) }}">@csrf<input type="hidden" name="seen" value="{{ $a->lock_version }}">
    <label>اسم الحساب عندكم <input class="inp" id="f-name" name="name" value="{{ old('name', $a->name) }}" maxlength="120" required></label>
    @if ($p['asks']['settings'] ?? [])
        @include('connect._settings', ['fields' => $p['asks']['settings'], 'is' => (array) $a->settings])
        @if (! in_array($a->state, ['draft', 'validated'], true))<p class="sub hint">تغيير غير الاسم ينهي الصلاحية الحالية: أُعطيت للمكان الذي كُتب أولاً. وتقف القراءة حتى تُمنح من جديد.</p>@endif
    @endif
    <button class="btn p">احفظ</button>
</form>
