@use('App\Support\Platform\Modules\FieldMask')
{{-- مسار الشراء — يتوقع: $row (Purchase) --}}
@php
    // الحالةُ المحجوبة لا تُقرأ من مسارها ولا من أزراره
    $puNoSt = FieldMask::hidden('purchases', 'status');
    $st = $puNoSt ? '' : ($row->status ?? 'مسودة');
    $meta = (array) $row->meta;
    $canE = hub_can(auth()->user(), 'purchases', 'e');
    $canApprove = hub_approver() || hub_can(auth()->user(), 'purchases', 'approve');
    $puNo = $st === 'بانتظار الاعتماد' && $canApprove ? \App\Support\Platform\TwoPeople::whyNot(auth()->user(), $row) : null;
@endphp
@php $puW = ['مسودة', 'بانتظار الاعتماد', 'معتمد', 'أُرسل للمورد', 'مستلم']; $puI = array_search($st, $puW, true); @endphp
<section class="wq-box"><h4>مسار الشراء @if ($puNoSt)<small>المرحلة {{ FieldMask::TEXT }}</small>@elseif ($puI === false)<span class="bdg {{ hub_tone($st) }}">{{ $st }}</span>@endif @if ($row->pay_state && ! FieldMask::hidden('purchases', 'payState'))<small>{{ $row->pay_state }}</small>@endif</h4>
    @unless ($puNoSt)<ol class="wq-way flat">@foreach ($puW as $i => $sx)<li class="{{ $puI !== false && $i < $puI ? 'done' : ($i === $puI ? 'now' : '') }}"><b>{{ $sx }}</b></li>@endforeach</ol>@endunless
    <div class="wq-do">
        <a class="btn ghost sm" href="{{ route('purchases.doc', $row->id) }}">أمر الشراء (طباعة / PDF)</a>
        @if ($canE && ! $row->trashed())
            @if ($st === 'مسودة')
                <form method="POST" action="{{ route('purchases.act', $row->id) }}">@csrf<input type="hidden" name="do" value="submit"><button class="btn p sm">إرسال للاعتماد</button></form>
            @endif
            @if ($puNo)
                <span class="sub">{{ $puNo }}</span>
            @elseif ($st === 'بانتظار الاعتماد' && $canApprove)
                <form method="POST" action="{{ route('purchases.act', $row->id) }}">@csrf<input type="hidden" name="do" value="approve"><button class="btn p sm">اعتماد</button></form>
            @endif
            @if ($st === 'معتمد')
                <form method="POST" action="{{ route('purchases.act', $row->id) }}">@csrf<input type="hidden" name="do" value="send"><button class="btn p sm">إرسال للمورد</button></form>
            @endif
            @if ($st === 'أُرسل للمورد')
                <form method="POST" action="{{ route('purchases.act', $row->id) }}">@csrf<input type="hidden" name="do" value="receive"><button class="btn p sm">تسجيل الاستلام</button></form>
            @endif
            @if ($st === 'مستلم')
                @if (! empty($meta['bill_id']))
                    <a class="btn ghost sm" href="{{ route('m.show', ['fin', $meta['bill_id']]) }}">فاتورتها</a>
                @else
                    <form method="POST" action="{{ route('purchases.act', $row->id) }}">@csrf<input type="hidden" name="do" value="bill"><button class="btn p sm">فاتورة المورد</button></form>
                @endif
                <form method="POST" action="{{ route('purchases.act', $row->id) }}" data-confirm="تسجيل المستند كمرتجع؟">@csrf<input type="hidden" name="do" value="return"><button class="btn ghost dn sm">مرتجع</button></form>
            @endif
        @endif
    </div>
    @if ($st !== 'مستلم' && ! $puNoSt)<p class="wq-nil">بعد الاستلام تدخل فاتورةُ المورد المالية تلقائياً.</p>@endif</section>
