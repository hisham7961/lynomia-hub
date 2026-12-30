{{-- صفحةٌ واحدةٌ تُقرأ الآن وتُعرض. المتغيّرات: $p، $a --}}
<p class="sub">تُقرأ صفحة واحدة الآن وتُعرض عليك لتقارنها بما عند المزود. لا يُحفظ منها شيء.</p>
<form method="POST" action="{{ route('connect.account.test', $a->id) }}">@csrf
    <label>من أي مصدر <select class="inp" name="source"><option value="">أول مصدر أُسند</option>@foreach (array_filter($p['sources'], static fn ($s) => $s['is_given'] && $s['is_seen']) as $s)<option value="{{ $s['source']->id }}" @selected(old('source') === (string) $s['source']->id)>{{ $s['source']->name }}</option>@endforeach</select></label>
    <label>ماذا يُقرأ <select class="inp" name="dataset"><option value="">أول ما يقوله</option>@foreach ($p['reads'] as $key => $n)<option value="{{ $key }}" @selected(old('dataset') === $key)>{{ $n }}</option>@endforeach</select></label>
    <button class="btn p">اقرأ صفحة واحدة</button>
</form>
