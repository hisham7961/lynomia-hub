@extends('layouts.app')
@section('title', 'نشاط — ' . $u->name)
@section('content')
@include('partials.pagehead', ['icon' => '🕵️', 'title' => $u->name, 'crumb' => 'نشاط الموظفين', 'crumbUrl' => route('activity.index'),
    'sub' => 'آخر ١٤ يوماً', 'back' => route('activity.index'), 'backLabel' => 'كل الموظفين'])

{{-- مخاطر النشاط الأمني — بطاقة منفصلة تماماً عن أرقام العمل (WP-7.1، spec §46):
     الدرجة من Risk::activity وحده، بمكونات معلنة لا صندوق أسود، ولا تدخل في أي شاشة أداء --}}
<section class="au-risk {{ $risk['tone'] }}">
    <div class="au-dial"><b>{{ $risk['score'] }}<small>/100</small></b><span>نسبة الشك بالمستخدم<br>{{ $risk['tone'] === 'bad' ? 'مرتفعة — راجع التفاصيل' : ($risk['tone'] === 'wn' ? 'متوسطة — راقب' : 'طبيعية') }}</span></div>
    <div><h3>مخاطر النشاط الأمني <small>معزولة عن أرقام الأداء</small></h3>
        <dl>
            <div><dt>معدل التلاعب</dt><dd>{{ $risk['tamper'] }}%</dd><dd>{{ $risk['strange'] }} دخول شاذ و{{ $risk['failed'] }} محاولة فاشلة من {{ $risk['logins'] + $risk['failed'] }}</dd></div>
            <div><dt>التسجيل من أجهزة مختلفة</dt><dd>{{ $risk['devices'] }}</dd><dd>عبر {{ $risk['logins'] }} دخول و{{ $risk['ips'] }} عنوان شبكة</dd></div>
            <div class="{{ $risk['night_h'] > 0 ? 'hot' : '' }}"><dt>الساعات المريبة (٠٠–٠٦)</dt><dd>{{ $risk['night_h'] }}</dd><dd>ساعة بعد منتصف الليل</dd></div>
        </dl>
        <details><summary>مِمَّ تتكوّن نسبة الشك؟</summary><ul>@foreach ($risk['parts'] as $plabel => $pv)<li>{{ $plabel }} <b>{{ $pv }}</b></li>@endforeach</ul></details></div>
</section>

{{-- الجانب العملي: ساعات العمل وحدها — لا درجة أمنية هنا (فصل §46) --}}
<section class="se-sec">
    <header><h3>ساعات العمل الفعلية <small>من فتح الحساب</small></h3>
        <p><b>{{ $work['in_h'] }}</b> ساعات داخل الدوام ({{ $work['start'] }}–{{ $work['end'] }})، <b>{{ $work['out_h'] }}</b> ساعات خارج الدوام</p></header>
    @php $m = fn ($t) => round(((int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2)) / 14.4, 2); $ws = $m($work['start']); $we = $m($work['end']); @endphp
    <ul class="au-pres au-days" style="--a:{{ $ws }}%;--b:{{ $we }}%">
        <li class="au-hrs" aria-hidden="true"><span></span><i>@foreach ([0, 6, 12, 18, 24] as $h)<s>{{ $h }}:00</s>@endforeach</i></li>
        @forelse ($days as $d => $row)
            @php $f = $m(substr($row['first'], 11, 5)); $t = max($f + .8, $m(substr($row['last'], 11, 5))); @endphp
            <li><span><bdi class="mono ltr">{{ $d }}</bdi></span>
                <i class="au-day24"><s style="inset-inline-start:{{ $f }}%;width:{{ min(100 - $f, $t - $f) }}%"></s></i>
                <p><b>{{ $row['minutes'] }}</b> دقيقة نشاط <small><bdi class="mono ltr">{{ substr($row['first'], 11, 5) }}</bdi> ← <bdi class="mono ltr">{{ substr($row['last'], 11, 5) }}</bdi>، {{ $row['visits'] }} زيارة، {{ $row['actions'] }} فعل</small></p></li>
        @empty
            <li class="se-calm">لا نشاط مسجل بعد</li>
        @endforelse
    </ul>
    <p class="se-foot">الخلفيةُ الداكنة حدودُ الدوام من الإعدادات. دقائق النشاط سلالُ ٥ دقائق فيها استخدام فعلي، لا مجرد جلسة مفتوحة.</p>
</section>

<div class="se-duo">
    <section class="se-sec"><header><h3>الصفحات الأكثر زيارة</h3></header>
        <ul class="au-top">
            @php $mx = max(1, (int) collect($topPages)->max('c')); @endphp
            @foreach ($topPages as $p)<li style="--p:{{ round($p->c / $mx * 100) }}%"><bdi class="mono ltr">{{ $p->path }}</bdi><b>{{ $p->c }}</b></li>@endforeach
            @if (! count($topPages))<li class="se-calm">لا زيارات بعد</li>@endif
        </ul></section>

    <section class="se-sec"><header><h3>الأجهزة وعناوين الشبكة</h3></header>
        <ol class="se-mini">
            @foreach ($devices as $d)<li><bdi class="mono ltr">{{ \Illuminate\Support\Str::limit($d->device, 60) }}</bdi><span><bdi class="mono ltr">{{ $d->ip }}</bdi> · <bdi class="mono ltr">{{ substr($d->created_at, 5, 11) }}</bdi></span></li>@endforeach
            @if (! count($devices))<li class="se-calm">لم يُسجَّل دخولٌ من أي جهاز بعد</li>@endif
        </ol>
        @if (count($ips))<p class="au-ips">العناوين المعروفة:
            @foreach ($ips as $ip)<span class="bdg {{ $ip->hits >= 3 ? 'ok' : 'wn' }}" title="{{ $ip->hits >= 3 ? 'مكان معتاد' : 'عنوان جديد' }}"><bdi class="mono ltr">{{ $ip->ip }}</bdi> × {{ $ip->hits }}</span>@endforeach</p>@endif
        @if (count($suspects))
            <div class="se-warn"><b>دخول مريب ({{ $suspectsN }}){{ $suspectsN > 10 ? ' — معروضٌ منها الأحدثُ:' : ':' }}</b>
                <ul>@foreach ($suspects as $s)<li><bdi class="mono ltr">{{ $s->created_at }}</bdi> — <bdi class="mono ltr">{{ $s->ip }}</bdi></li>@endforeach</ul></div>
        @endif</section>
</div>

{{-- الأثر الخام مطويّ افتراضاً (spec §5.8): يُفتح عند حاجة تحقيق فقط — لا يُسكب --}}
<section class="se-sec">
    <header><h3>مسار التنقل داخل النظام</h3></header>
    @if (count($trail))
        <details class="au-trail"><summary class="btn ghost sm">عرض أثر الزيارات الخام ({{ $trailN }}){{ $trailN > 120 ? ' — معروضٌ منها الأحدثُ' : '' }}</summary>
            <ol tabindex="0" aria-label="أثر الزيارات">
                @foreach ($trail as $v)<li><bdi class="mono ltr">{{ substr($v->at, 5, 11) }}</bdi><bdi class="mono ltr">{{ $v->path }}</bdi></li>@endforeach
            </ol></details>
    @else
        <p class="se-calm">لا زيارات مسجلة بعد — يتجمّع المسار تلقائياً مع استخدام النظام</p>
    @endif
</section>
@endsection
