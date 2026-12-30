{{-- بطاقة أودو الذكية — يتوقع: $module $row.
     الحلُّ لكل سجل: forRow يقرأ اختيارَ الخادم من meta['odoo']['conn'] —
     الشركات والعملاء بلا اختيارٍ يبقون على الافتراضي بشفافية --}}
@php
    $ocli = \App\Support\Ops\Odoo::forRow($row);
    $odooOk = $ocli->ready();
    $meta = (array) $row->meta;
    $opid = (int) ($meta['odoo_partner_id'] ?? 0);
    $canE = hub_can(auth()->user(), $module, 'e');
    $stats = $err = $results = null;
    if ($ocli->error()) {
        $err = $ocli->error();
    } elseif ($odooOk && $opid) {
        try { $stats = $ocli->stats($opid); }
        catch (\Throwable $e) { $err = $e->getMessage(); }
    } elseif ($odooOk && $canE && ($oq = trim(hub_str(request('odoo_q')))) !== '') {
        try { $results = $ocli->partners($oq); }
        catch (\Throwable $e) { $err = $e->getMessage(); }
    }
@endphp
<section class="wq-box" id="odoo"><h4>أودو — محاسبة (عرض فقط) @if ($ocli->id() !== 'default')<small>{{ $ocli->label() }}</small>@endif @if ($opid)<small>مربوط: {{ $meta['odoo_partner_name'] ?: '#' . $opid }}</small>@endif</h4>

    @unless ($odooOk)
        @if ($ocli->error())
            {{-- اتصالٌ معيّن لكنه ميت: السببُ يُقال — لا إيحاءَ بأن التهيئة ناقصة --}}
            <div class="wq-say bad">{{ $ocli->error() }}</div>
        @else
            <p class="wq-nil">لم يُهيأ الربط بعد — {{ hub_is_owner() ? 'أدخل بيانات خادم أودو من' : 'اطلب من المالك تهيئته في' }}
                @if (hub_is_owner())<a href="{{ route('settings.edit') }}">الإعدادات، ربط أودو</a>@else الإعدادات @endif
                — وستمتلئ هذه البطاقة بمبيعات وفواتير هذا السجل تلقائياً.</p>
        @endif
    @else
        @if ($err)<div class="wq-say bad">{{ $err }}</div>@endif

        @if ($stats)
            @php $odTop = max(1, $stats['sales'], $stats['invoiced'], $stats['residual'], $stats['bills']); @endphp
            <ul class="wq-lanes3">
                @foreach ([['sales', 'مبيعات مؤكدة', $stats['salesN'] . ' أمر', 'k'], ['invoiced', 'فواتير صادرة', $stats['invoicedN'], 'r'], ['residual', 'غير محصل', null, 'c'], ['bills', 'فواتير موردين', $stats['billsN'], 'k']] as [$k, $t, $n, $c])
                    <li><span>{{ $t }}</span><i class="{{ $c }}" style="--w:{{ round(max(0, $stats[$k]) / $odTop * 100) }}%"></i><b class="mono">{{ number_format($stats[$k], 0) }}</b>@if ($n !== null)<small>{{ $n }}</small>@endif</li>
                @endforeach
            </ul>
            <div class="wq-do"><span class="wq-nil">آخر جلب {{ $stats['at'] }}، تُخبأ ١٠ دقائق{{ ($stats['approx'] ?? false) ? '، الأرقام تقريبية (تجاوز حد الجلب)' : '' }}</span>
                @if ($canE)
                    <form method="POST" action="{{ route('odoo.refresh', [$module, $row->id]) }}">@csrf<button class="btn ghost xs">تحديث الآن</button></form>
                    <form method="POST" action="{{ route('odoo.unlink', [$module, $row->id]) }}" data-confirm="فك ربط هذا السجل بأودو؟">@csrf<button class="btn ghost dn xs">فك الربط</button></form>
                @endif
            </div>
        @elseif (! $opid)
            @if ($canE)
                <p class="wq-nil">اربط هذا السجل بشريكه في أودو لعرض مبيعاته وفواتيره هنا:</p>
                <form method="GET" action="{{ url()->current() }}#odoo" class="wq-do">
                    <input class="inp" name="odoo_q" value="{{ hub_str(request('odoo_q')) }}" placeholder="ابحث باسم العميل في أودو…" aria-label="اسم العميل في أودو">
                    <button class="btn sm">بحث في أودو</button>
                </form>
                @if (is_array($results))
                    <ul class="wq-ppl">@forelse ($results as $p)<li><b>{{ $p['name'] }}</b><small><bdi>{{ is_string($p['email'] ?? null) ? $p['email'] : '' }}</bdi> معرف #{{ $p['id'] }}</small>
                        <form method="POST" action="{{ route('odoo.link', [$module, $row->id]) }}">@csrf<input type="hidden" name="pid" value="{{ $p['id'] }}"><input type="hidden" name="pname" value="{{ $p['name'] }}"><button class="btn p xs">ربط</button></form></li>
                        @empty<li class="z">لا نتائج بهذا الاسم في أودو</li>@endforelse</ul>
                @endif
                <details class="wq-more"><summary>أو أدخل معرف الشريك يدوياً</summary>
                    <form method="POST" action="{{ route('odoo.link', [$module, $row->id]) }}" class="wq-do">
                        @csrf
                        <input class="inp ltr" type="number" name="pid" placeholder="Partner ID" min="1" aria-label="معرف الشريك" required>
                        <button class="btn sm">ربط بالمعرف</button>
                    </form>
                </details>
            @else
                <p class="wq-nil">السجل غير مربوط بأودو بعد — الربط يتطلب صلاحية تعديل.</p>
            @endif
        @endif
    @endunless
</section>
