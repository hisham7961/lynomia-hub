{{-- السجلُّ الأمنيّ الموحَّد: تصنيفٌ قانونيّ واحد فوق التدقيق ورادار المنع — لا جدولَ ثانٍ --}}
<section class="se-sec" id="secevents">
    <header><h3>السجل الأمني الموحّد <small>٧ أيام</small></h3>
        <form method="GET">
            <label class="vh" for="ev">تصفية بالحدث</label>
            <select class="inp" id="ev" name="ev" data-submit-on-change>
                <option value="">كل الأحداث ({{ array_sum($eventCounts) }})</option>
                @foreach (\App\Support\Security\SecurityEvents::CODES as $code => [$label, $sev])
                    <option value="{{ $code }}" @selected($eventCode === $code)>{{ $label }} · {{ $code }}@if (isset($eventCounts[$code])) ({{ $eventCounts[$code] }})@endif</option>
                @endforeach
            </select>
        </form></header>
    <nav class="se-codes" aria-label="أكثر الأحداث">
        @foreach (array_slice($eventCounts, 0, 8, true) as $code => $n)
            @php [$lbl, $sev] = \App\Support\Security\SecurityEvents::CODES[$code]; @endphp
            <a class="{{ \App\Support\Security\SecurityEvents::SEVERITY_TONE[$sev] }}" href="{{ route('security.index', ['ev' => $code]) }}#secevents" title="{{ $code }}" @if ($eventCode === $code) aria-current="true" @endif>{{ $lbl }} <b>{{ $n }}</b></a>
        @endforeach
    </nav>
    <ol class="se-log">
        @forelse ($events as $e)
            <li class="{{ $e['tone'] }}"><time>{{ \Illuminate\Support\Carbon::parse($e['at'])->diffForHumans() }}</time>
                <span><b>{{ $e['label'] }}</b> {{ $e['user'] ?? ($e['user_id'] ? 'مستخدم محذوف' : 'زائرٌ غير مستخدم') }}
                    <small>{{ $e['name'] }}@if ($e['module'])، {{ hub_mod($e['module'])['label'] ?? $e['module'] }}@endif</small></span>
                <bdi class="mono ltr">{{ $e['code'] }}@if (! empty($e['request_id']))<small title="معرّف الطلب">{{ $e['request_id'] }}</small>@endif</bdi>
                <span><bdi class="mono ltr">{{ $e['ip'] ?: '—' }}</bdi>
                {{-- §42.9 اكتشافٌ سياقيّ: صفُّ الحدث ← تفصيلُه القائم (security.event). الحارسُ يُعاد فحصُه في المتحكّم. --}}
                @if (! empty($e['id']))<a class="btn ghost xs" href="{{ route('security.event', [$e['source'], $e['id']]) }}" title="تفصيل الحدث الأمنيّ">عرض</a>@endif</span></li>
        @empty
            <li class="se-calm">لا أحداث أمنية{{ $eventCode ? ' من هذا النوع' : '' }} خلال ٧ أيام.</li>
        @endforelse
    </ol>
</section>
