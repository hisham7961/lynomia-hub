{{-- مسحُ ما استُورد من اتصال: يقول كم فيه ومن يتأثّر، ثم يُكتب الاسم. $purge من المتحكّم --}}
@php $pc = $purge['c']; $own = $pc->fromSettings(); @endphp
<form method="POST" action="{{ route('integrations.odoo.purge', $purge['id']) }}" class="od-ask" id="purge">
    @csrf
    <h4>مسحُ ما استُورد من «{{ $pc->name }}»</h4>
    <dl>@foreach ($purge['counts'] as $what => $n)<div><dt>{{ $what }}</dt><dd class="ltr">{{ number_format($n) }}</dd></div>@endforeach</dl>
    <p>{{ $own ? 'يُمسح المستوردُ وحدَه، ويبقى الاتصالُ الافتراضي وبطاقاتُه كما هي.' : ($pc->trashed() ? 'الاتصالُ محذوفٌ من قبل، وهذه بقيّةُ بياناته.' : 'يُمسح المستوردُ ويُحذف الاتصالُ ومفتاحُه.') }}
        @if ($purge['companies'])وتتوقّف أرقامُ {{ implode('، ', $purge['companies']) }}، وتقول شاشاتُها وتنبيهاتُها «المصدرُ حُذف».@endif
        @if ($purge['projects'])والمشاريعُ التي تستعمله ({{ $purge['projects'] }}) سترى «اتصال محذوف» حتى تختار غيرَه.@endif
        لا يُمسّ شيءٌ في أودو، ولا يُسترجع الممسوحُ إلا باستيرادٍ جديد.</p>
    @if ($purge['busy'])<div class="ferr" role="alert">استيرادٌ جارٍ من هذا الاتصال الآن، فلا يُمسح. أعد فتحَ هذه الصفحة بعد انتهائه (دقائق).</div>@endif
    @error('purge')<div class="ferr" role="alert">{{ $message }}</div>@enderror
    <label>للتأكيد اكتب اسمَ الاتصال: <b>{{ $pc->name }}</b><input class="inp" name="name" id="f-purge" required maxlength="120" autocomplete="off" autofocus></label>
    <div class="crow"><button class="btn danger" @disabled($purge['busy'])>{{ $own || $pc->trashed() ? 'امسح المستورد' : 'امسح المستوردَ واحذف الاتصال' }}</button><a class="btn ghost" href="{{ route('integrations.odoo') }}">إلغاء</a></div>
</form>
