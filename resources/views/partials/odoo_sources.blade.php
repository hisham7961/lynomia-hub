{{-- الاستيرادُ من أودو: شركاتُ كلِّ حساب، وربطُها، وتفعيلُها، وحالُها — للمالك (الشاشةُ كلُّها له) --}}
@php $hubCos = \App\Models\Company::query()->orderBy('name_ar')->orderBy('id')->get(['id', 'name_ar'])->keyBy('id'); $caps = \App\Http\Controllers\Web\OdooSourceController::CAPABILITIES; @endphp
<section class="tc-plain" id="sources">
    <h3>الاستيرادُ من أودو إلى Hub <small>نسخةٌ للقراءة تُحدَّث كلَّ ربع ساعة: مبيعاتُ الشركات المفعَّلة، ودفاترُها ومخزونُها لما فُعّل له منها</small></h3>
    <p><a class="btn ghost xs" href="{{ route('sources.quality') }}">جودةُ ما استُورد</a></p>
    @error('sources')<div class="ferr" role="alert">{{ $message }}</div>@enderror
    @if ($rows->isEmpty())
        <p class="tc-none">الاستيرادُ من الخوادم المضافة أعلاه لا من الاتصال الافتراضي. أضف حسابَ أودو خادماً لتربط شركاته.</p>
    @endif
    @foreach ($rows as $c)
        @php $st = $sources['rows'][$c->id]; @endphp
        <div class="tc-form">
            <h3>{{ $c->name }} <small>{{ count($st['companies']) ? 'اربط كلَّ شركةٍ في أودو بشركتها في Hub، ثم فعّلها' : 'لم تُكتشف شركاتُه بعد' }}</small></h3>
            <div class="crow">
                <form method="POST" action="{{ route('integrations.odoo.discover', $c->id) }}" class="inline">@csrf
                    <button class="btn ghost xs" @disabled(! $c->active)>{{ count($st['companies']) ? 'حدّث قائمة الشركات' : 'اكتشف الشركات' }}</button></form>
                @if ($st['ready'] && $c->active)
                    <form method="POST" action="{{ route('integrations.odoo.sync', $c->id) }}" class="inline">@csrf
                        <button class="btn ghost xs">استورد الآن</button></form>
                @endif
                @if (! $c->active)<span class="bdg bad">الاتصال معطّل</span>@endif
            </div>
            @if (count($st['companies']))
                <ul class="tc-pairs">
                    @foreach ($st['companies'] as $s)
                        @php $hub = $s->company_id ? $hubCos->get($s->company_id) : null; $isOn = $hub && in_array($hub->id, $sources['on'], true); @endphp
                        <li>
                            <b>{{ $s->name }}</b><small class="mono ltr">{{ $s->currency_code ?: '—' }} · #{{ $s->odoo_id }}</small>
                            @if ($isOn)<span class="bdg ok">المبيعات</span>@foreach ($sources['extra'] as $k => $onFor)@if (in_array($hub->id, $onFor, true))<span class="bdg ok">{{ $caps[$k] }}</span>@endif @endforeach
                            @elseif ($hub)<span class="bdg wn">مربوطة، غيرُ مفعَّلة</span>@else<span class="bdg wn">غيرُ مربوطة</span>@endif
                            <form method="POST" action="{{ route('integrations.odoo.map', $s->id) }}" class="crow">@csrf
                                <select class="inp" name="company_id" aria-label="شركةُ Hub المقابلة لـ{{ $s->name }}">
                                    <option value="">— غيرُ مربوطة —</option>
                                    @foreach ($hubCos as $h)<option value="{{ $h->id }}" @selected($s->company_id === $h->id)>{{ $h->name_ar }}</option>@endforeach
                                </select>
                                <button class="btn ghost xs">احفظ الربط</button>
                            </form>
                            @if ($hub)
                                <form method="POST" action="{{ route('integrations.odoo.feature') }}" class="crow">@csrf
                                    <input type="hidden" name="company_id" value="{{ $hub->id }}">
                                    <input class="inp" name="reason" required maxlength="300" placeholder="السبب" aria-label="سببُ التفعيل أو الإيقاف لشركة {{ $hub->name_ar }}">
                                    @foreach ($isOn ? $caps : array_slice($caps, 0, 1) as $k => $cap)
                                        @php $was = $k === \App\Support\Sources\MirrorScope::FEATURE ? $isOn : in_array($hub->id, $sources['extra'][$k] ?? [], true); @endphp
                                        <button class="btn ghost xs{{ $was ? ' danger' : '' }}" name="switch" value="{{ $k }}:{{ $was ? 0 : 1 }}">{{ $was ? 'أوقف' : 'فعّل' }} {{ $cap }}</button>
                                    @endforeach
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
            @if ($st['ready'])
                <div class="tblwrap"><table class="tbl">
                    <thead><tr><th>ما يُستورد</th><th>الحال</th><th>مكتملٌ حتى</th><th>لم يُحفظ بعد</th></tr></thead>
                    <tbody>
                        @foreach ($st['entities'] as $e)
                            <tr>
                                <td>{{ $e['label'] }}</td>
                                <td><span class="bdg {{ $e['tone'] }}">{{ $e['state'] }}</span>@if ($e['error'])<div class="sub">{{ $e['error'] }}</div>@endif</td>
                                <td>@if ($e['through'])<span class="ltr">{{ $e['through']->format('Y-m-d H:i') }}</span>@else—@endif</td>
                                <td>{{ $e['held'] ? $e['held'] . ' — تُعاد محاولتُها كلَّ مرّة' : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table></div>
            @endif
        </div>
    @endforeach
</section>
