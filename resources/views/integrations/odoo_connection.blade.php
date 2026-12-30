{{-- بطاقةُ اتصال: الخادمُ، وحالُه، ولمن هو، وما يلزم أن يُعرف عنه، ثم أفعالُه. $id خادمٌ أو default، و$c صفُّه (null: الافتراضيُّ قبل أوّل اختبار) --}}
@php
    $own = $id === 'default';
    [$name, $url, $db] = $own ? ['الافتراضي', $dflt->host(), $dflt->database()] : [$c->name, $c->url, $c->db];
    $route = $routes->get($id);
    $dest = $route?->origin();
    $card = $c !== null ? \App\Support\Sources\Odoo\ConnectionCard::of($c, $route)
        : ['tone' => $defaultReady ? 'ok' : 'wn', 'state' => $defaultReady ? 'مكتمل' : 'ناقص', 'lines' => ($clear = \App\Support\Ops\Odoo::clearKeyWarning($url)) ? [['tone' => 'bad', 'text' => $clear]] : []];
    $wire = ['ok' => 't-ok', 'wn' => 't-wn off', 'bad' => 't-bad off', 'g' => 't-g off'][$card['tone']];
    $was = fn (string $field, $value) => old('_form') === $id ? old($field) : $value;
@endphp
<article class="{{ $wire }}">
    <div class="from"><b>{{ $name }}</b><small class="mono ltr">{{ \App\Support\Sources\Odoo\OdooAddress::shown($url) ?: '—' }}</small><small class="mono ltr">{{ $db ?: '—' }}</small>@if ($c?->protocol)<small>{{ \App\Support\Ops\Odoo::PROTOCOLS[$c->protocol] ?? $c->protocol }}</small>@endif</div>
    <div class="cable"><span><span class="bdg {{ $card['tone'] === 'g' ? 'bad' : $card['tone'] }}">{{ $card['state'] }}</span></span></div>
    <div class="to">@if ($own)<b>كل ما لم يختر خادماً</b><small>من مشاريع النظام</small>@else<b>{{ $uses[$id] ? 'مشاريعُه: ' . $uses[$id] : 'لا مشروعَ اختاره' }}</b>@if ($c->notes)<small>{{ \Illuminate\Support\Str::limit($c->notes, 60) }}</small>@endif @endif</div>
    <div class="say">
    @foreach ($card['lines'] as $l)<p @class(['txt-bad' => $l['tone'] === 'bad'])>@if (in_array($l['tone'], ['bad', 'wn'], true))⚠️ @endif{{ $l['text'] }}</p>@endforeach
    @if ($route?->allowed_at)
        <p>يبلغ <bdi class="mono ltr">{{ $dest }}</bdi> داخل شبكةٍ خاصة (<bdi class="mono ltr">{{ implode(', ', $route->addressList()) }}</bdi>) بإذن {{ $route->allower?->name ?? 'مالكٍ سابق' }} في <bdi dir="ltr">{{ $route->allowed_at->format('Y-m-d') }}</bdi>، والسبب: {{ $route->reason }}<br>رقمُ الإذن في سجلّ التدقيق: <bdi class="mono ltr">{{ $route->id }}</bdi>@if ($route->fingerprint)<br>بصمةُ شهادته الخاصة (SHA-256): <bdi class="mono ltr">{{ strtoupper(implode(':', str_split($route->fingerprint, 2))) }}</bdi>@endif</p>
    @elseif ($route && $allow !== $id)
        <p>⚠️ خادمُه داخل شبكةٍ خاصة: <bdi class="mono ltr">{{ $dest }}</bdi>. {{ $route->reason }} راجع وجهتَه وائذن بها لهذا الاتصال وحدَه.</p>
    @endif
    </div>
    <div class="crow">
        @if ($own)
            <a class="btn ghost xs" href="#dflt">⚙️ إدارته أدناه</a>
        @else
            <form method="POST" action="{{ route('integrations.odoo.test', $id) }}" class="inline">@csrf
                <button class="btn ghost xs">🔌 اختبار</button></form>
            <form method="POST" action="{{ route('integrations.odoo.toggle', $id) }}" class="inline">@csrf
                <button class="btn ghost xs">{{ $c->active ? '⏸ تعطيل' : '▶️ تفعيل' }}</button></form>
        @endif
        @if ($route?->allowed_at)
            <form method="POST" action="{{ route('integrations.odoo.route.close', $id) }}" class="inline" data-confirm="إغلاق الوجهة الخاصة لاتصال «{{ $name }}»؟ يُرفض النداءُ التالي إليها.">
                @csrf @method('DELETE')
                <button class="btn ghost xs danger">أغلق الوجهةَ الخاصة</button></form>
        @elseif ($route && $allow !== $id)
            <a class="btn xs" href="{{ route('integrations.odoo', ['allow' => $id]) }}">راجع الوجهة</a>
            <form method="POST" action="{{ route('integrations.odoo.route.close', $id) }}" class="inline">@csrf @method('DELETE')
                <button class="btn ghost xs">ألغِ الطلب</button></form>
        @endif
        @unless ($own)
            <form method="POST" action="{{ route('integrations.odoo.destroy', $id) }}" class="inline"
                  data-confirm="حذف اتصال «{{ $c->name }}»؟ المشاريع المرتبطة به سترى «اتصال محذوف» حتى تختار غيره.">
                @csrf @method('DELETE')
                <button class="btn ghost xs danger" aria-label="حذف الربط" title="حذف الربط">🗑</button>
            </form>
        @endunless
    </div>
    @unless ($own)
        <details class="edit" @if (old('_form') === $id) open @endif>
            <summary class="btn ghost xs">✏️ تعديل</summary>
            <form method="POST" action="{{ route('integrations.odoo.update', $id) }}">
                @csrf @method('PUT')
                <input type="hidden" name="_form" value="{{ $id }}">
                @if (old('_form') === $id && $errors->any())<div class="ferr">{{ $errors->first() }}</div>@endif
                <label>الاسم<input class="inp" name="name" value="{{ $was('name', $c->name) }}" required maxlength="120"></label>
                <label>الرابط<input class="inp ltr" name="url" value="{{ $was('url', $c->url) }}" required maxlength="300" dir="ltr"></label>
                <label>القاعدة<input class="inp ltr" name="db" value="{{ $was('db', $c->db) }}" required maxlength="120" dir="ltr"></label>
                <label>مستخدم القراءة<input class="inp ltr" name="username" value="{{ $was('username', $c->username) }}" required maxlength="200" dir="ltr"></label>
                <label>مفتاح API <span class="sub">(فارغٌ = يبقى المخزون، ويلزم إن بدّلت الخادم)</span>
                    <input class="inp ltr" type="password" name="key" value="" maxlength="500" dir="ltr" placeholder="••••" autocomplete="new-password"></label>
                <label>ملاحظات<input class="inp" name="notes" value="{{ $was('notes', $c->notes) }}" maxlength="2000"></label>
                @include('integrations.odoo_details')
                <button class="btn">حفظ</button>
            </form>
        </details>
    @endunless
    @includeWhen($route && ! $route->allowed_at && $allow === $id, 'integrations.odoo_allow')
    @includeWhen(! $own && ($purge['id'] ?? null) === $id, 'integrations.odoo_purge')
</article>
