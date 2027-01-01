{{-- بطاقة «مبيعات القنوات» من أودو — للمشاريع. يتوقع: $row --}}
@php
    $chCli = \App\Support\Ops\Odoo::forRow($row);
    $chList = (array) (((array) $row->meta)['odoo']['channels'] ?? []);
    $chMayE = \App\Support\Access\CompanyAuthority::byRole(auth()->user(), 'projects', 'e');
    // كل قناة تُجلب على حدة: فشلُ واحدةٍ لا يقتل الباقيات
    $chData = [];
    if ($chCli->ready()) {
        foreach ($chList as $chC) {
            try { $chData[$chC['key']] = ['ok' => true] + $chCli->channelStats($row->id, $chC); }
            catch (\Throwable $e) { $chData[$chC['key']] = ['ok' => false, 'err' => $e->getMessage()]; }
        }
    }
    // المجموعُ لكلِّ عملةٍ على حدة، ولا يُجمع أمرٌ مع فاتورة
    $chOk = array_filter($chData, fn ($d) => $d['ok']);
    $chSums = [];
    foreach ($chOk as $d) foreach ($d['totals'] as $cur => $v) $chSums[$cur] = (string) \Brick\Math\BigDecimal::of($chSums[$cur] ?? '0')->plus($v);
    $chMixed = count(array_unique(array_column($chOk, 'src'))) > 1;
    $chBars = \App\Support\Ops\Odoo::bars(array_map(fn ($d) => $d['totals'], $chOk));
    $chAllOk = $chData && ! in_array(false, array_column($chData, 'ok'), true);
@endphp
<section class="wq-box" id="chans"><h4>مبيعات القنوات من أودو @if ($chCli->id() !== 'default')<small>{{ $chCli->label() }}</small>@endif</h4>

    @if ($chCli->error())
        <div class="wq-say bad">{{ $chCli->error() }}</div>
    @elseif (! $chCli->ready())
        <p class="wq-nil">لم يُهيأ اتصال أودو بعد —
            @if (hub_is_owner())أكمل الافتراضي في <a href="{{ route('settings.edit') }}">الإعدادات</a> أو أضف خادماً من <a href="{{ route('integrations.odoo') }}">مركز التكاملات</a>.
            @else اطلب من المالك تهيئته.@endif</p>
    @elseif (! $chList)
        <p class="wq-nil">لا قنوات بيعٍ معرّفة لهذا المشروع —
            @if ($chMayE)<a href="{{ route('odoo.project', $row->id) }}">خصّص القنوات</a> (ترنديول، أمازون، نون، المتجر…) لتظهر مبيعاتُ كلٍّ منها هنا.
            @else تُعرَّف من صاحب صلاحية تعديل المشروع.@endif</p>
    @else
        <ul class="wq-lanes3">@foreach ($chList as $chC)
            @php $d = $chData[$chC['key']] ?? ['ok' => false, 'err' => 'لم تُجلب']; @endphp
            @if ($d['ok'])<li><span>{{ $chC['label'] }}</span><i class="r" style="--w:{{ $chBars[$chC['key']] ?? 0 }}%"></i><b class="mono">{{ \App\Support\Ops\Odoo::show($d['totals']) }}</b><small>{{ $d['count'] }} {{ $d['src'] === 'invoices' ? 'فاتورة' : 'أمر' }}{{ $d['approx'] ? '، تقريبي' : '' }}</small></li>
            @else<li class="late"><span>{{ $chC['label'] }}</span><i class="unk"></i><b>تعذّر</b><small>{{ \Illuminate\Support\Str::limit($d['err'], 60) }}</small></li>@endif
        @endforeach</ul>
        <div class="wq-do"><span class="wq-nil">@if ($chMixed)لا مجموعَ عامّاً: بعضُ القنوات أوامرُ بيعٍ وبعضُها فواتير، @elseif ($chAllOk)المجموع {{ \App\Support\Ops\Odoo::show($chSums) }}، @endif آخر جلب {{ collect($chData)->first()['at'] ?? now()->format('H:i') }}، تُخبأ ١٠ دقائق</span>
            @if ($chMayE)
                <form method="POST" action="{{ route('odoo.project.refresh', $row->id) }}">@csrf
                    <button class="btn ghost xs">تحديث الآن</button></form>
                <a class="btn ghost xs" href="{{ route('odoo.project', $row->id) }}">تخصيص القنوات</a>
            @endif
        </div>
    @endif
</section>
