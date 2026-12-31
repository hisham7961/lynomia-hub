{{-- سرُّ رسائل مصدر: يُنشأ هنا أو يُدخَل كما أعطاه المزوّد. المتغيّرات: $s المصدر، $d العنوان، $isOurs --}}
<form method="POST" action="{{ route('connect.source.door.secret', $s->id) }}" class="wq-invite" autocomplete="off">@csrf<input type="hidden" name="door" value="{{ $d['id'] }}"><input type="hidden" name="seen" value="{{ $d['seen'] }}">
    @unless ($isOurs)<label>سر التوقيع كما يعرضه المزود <input class="inp ltr" type="password" name="secrets[door]" autocomplete="new-password" required></label>@endunless
    @if ($d['code'] !== \App\Models\Connect\ConnectHook::WAITS)<label class="chk wide"><input type="checkbox" name="is_known" value="1"> قد يعرف غيرنا السر السابق، فلا يُقبل من الآن</label>@endif
    <button class="btn p sm">{{ $isOurs ? 'أنشئ سراً جديداً' : 'احفظ السر' }}</button>
</form>
