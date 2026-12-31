@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'جودة البرمجيات')
@section('content')
<div class="hero">
    <div>
        <h2>🧪 جودة البرمجيات</h2>
        <div class="sub">
            لكل تطبيقٍ منصّةُ فحصه: ما يراه الناسُ في المتجر، وما تقوله الاختباراتُ والأعطالُ في الداخل
        </div>
    </div>
</div>

@include('partials.lens', ['lensModules' => ['apps', 'issues', 'incidents', 'deploys']])

{{-- منصّةُ فحصٍ لكلّ تطبيق: قرصُ الاختبارات، والداخلُ (أخطاء · أعطال · نشر)، والخارجُ (المتجر) --}}
<div class="tc-bays">
    @forelse ($apps as $a)
        @php
            $s = $a['store'];
            $pr = $a['passRate'];
            $prT = $pr === null ? 't-g' : ($pr >= 90 ? 't-ok' : ($pr >= 70 ? 't-wn' : 't-bad'));
            // المقياسُ المحجوبُ أصلُه يُكتب «محجوب» لا «—»، ولونُ البطاقة لا يقوله
            $no = fn (string ...$k) => (bool) array_intersect($k, $a['hidden']);
            $qv = fn (string $k, $shown) => $no($k) ? 'محجوب' : $shown;
            $lampNo = $no('openBugs', 'critBugs', 'incidents');
        @endphp
        <article class="{{ $lampNo ? 't-g' : ($a['critBugs'] || $a['incidents'] ? 't-bad' : ($a['openBugs'] ? 't-wn' : 't-ok')) }}">
            <header>
                <h3><a href="{{ route('apps.center', $a['id']) }}">{{ $a['name'] }}</a></h3>
                <span>{{ FieldMask::text('apps', 'status', $a['status'] ?: '—') }}</span><span class="mono">{{ FieldMask::text('apps', 'ver', $a['ver'] ?: 'بلا نسخة') }}</span>
                <span class="tc-lamp">{{ $lampNo ? 'حال الأخطاء والأعطال ' . FieldMask::TEXT : ($a['critBugs'] ? $a['critBugs'] . ' حرجة مفتوحة' : ($a['incidents'] ? $a['incidents'] . ' أعطال في ٩٠ يوماً' : ($a['openBugs'] ? 'أخطاء مفتوحة' : 'لا أخطاء مفتوحة'))) }}</span>
            </header>
            <div class="dial {{ $prT }}" style="--v:{{ (int) $pr }}">
                <b>{{ $pr === null ? '—' : $pr . '٪' }}</b><span>نجاح الاختبارات</span><small>{{ $qv('passRate', $pr === null ? 'لا اختبارات مسجَّلة' : 'من ' . $a['tested']) }}</small>
            </div>
            <dl class="in">
                <div class="{{ $no('openBugs') ? 't-g' : ($a['openBugs'] > 10 ? 't-bad' : ($a['openBugs'] ? 't-wn' : 't-ok')) }}"><dt>أخطاء مفتوحة</dt><dd>{{ $qv('openBugs', $a['openBugs']) }}</dd></div>
                <div class="{{ $a['critBugs'] ? 't-bad' : 't-g' }}"><dt>حرجة</dt><dd>{{ $qv('critBugs', $a['critBugs'] ?: '—') }}</dd></div>
                <div><dt>متوسط زمن الحل</dt><dd>{{ $qv('fixDays', $a['fixDays'] !== null ? $a['fixDays'] . ' يوم' : '—') }}</dd></div>
                <div class="{{ $a['incidents'] ? 't-bad' : 't-g' }}"><dt>أعطال ٩٠ يوماً</dt><dd>{{ $qv('incidents', $a['incidents'] ?: '—') }}</dd></div>
                <div><dt>متوسط التعافي</dt><dd>{{ $qv('mttr', $a['mttr'] !== null ? $a['mttr'] . ' د' : '—') }}</dd></div>
                <div><dt>عمليات نشر</dt><dd>{{ $qv('deploys', $a['deploys'] ?: '—') }}</dd></div>
                <div class="{{ $a['rollback'] === null ? 't-g' : ($a['rollback'] > 20 ? 't-bad' : ($a['rollback'] ? 't-wn' : 't-ok')) }}"><dt>معدل التراجع</dt><dd>{{ $qv('rollback', $a['rollback'] === null ? '—' : $a['rollback'] . '٪') }}</dd></div>
                <div><dt>آخر نشر</dt><dd class="mono">{{ $qv('lastDeploy', $a['lastDeploy'] ? substr((string) $a['lastDeploy'], 0, 10) : 'لم يُسجَّل') }}</dd></div>
            </dl>
            <div class="out">
                <h4>أرقام المتاجر</h4>
                <p><b>{{ $s['hidden']['rating'] ? 'محجوب' : ($s['rating'] === null ? '—' : number_format($s['rating'], 1)) }}</b> التقييم @if ($s['rating'] !== null)<span class="bdg {{ $s['ratingTone'] }}">من ٥</span>@endif <small>{{ $s['hidden']['reviews'] ? 'المراجعات محجوبة' : ($s['reviews'] === null ? 'بلا مراجعات مسجَّلة' : number_format($s['reviews']) . ' مراجعة') }}</small></p>
                <p><b>{{ $s['hidden']['downloads'] ? 'محجوب' : ($s['downloads'] === null ? '—' : number_format($s['downloads'])) }}</b> تحميلاً
                    @if ($s['hidden']['downloads'])@elseif ($s['growth']['delta'] === null)<small>لا سلسلة</small>@else<span class="bdg {{ $s['growth']['tone'] ?: 'g' }}">{{ $s['growth']['delta'] >= 0 ? '+' : '' }}{{ number_format($s['growth']['delta']) }}</span>@endif</p>
                @if (count($s['spark']) > 1)
                    <div class="spark t-ok" role="img" aria-label="منحنى التحميلات">@foreach ($s['spark'] as $sp)<i class="on" title="{{ $sp['at']->format('Y-m-d') }} — {{ number_format($sp['value']) }}" style="--v:{{ max(8, $sp['pct']) }}%"></i>@endforeach</div>
                @endif
                @unless ($s['hidden']['downloads'] && $s['hidden']['rating'])<span class="bdg {{ $s['feed']['tone'] }}">{{ $s['feed']['label'] }}</span>@endunless
            </div>
        </article>
    @empty
        @include('partials.empty', ['icon' => '🧪', 'text' => 'لا تطبيقات مسجَّلة'])
    @endforelse
</div>

<details class="tc-note"><summary>من أين تأتي هذه الأرقام؟</summary>
    <p>
        <b>الأخطاء</b> من وحدة «المشاكل والمخاطر» المرتبطة بالتطبيق، و<b>زمن الحل</b> من تاريخَي الاكتشاف والإغلاق.<br>
        <b>نجاح الاختبارات</b> من حقل الاختبار في بنود «خطة العمل والمزايا» لمشروع التطبيق.<br>
        <b>الأعطال</b> من وحدة «إدارة الحوادث التقنية» خلال ٩٠ يوماً، و<b>معدل التراجع</b> من «سجل النشر» (فشل أو متراجع عنه ÷ الإجمالي).<br>
        <b>المتاجر</b> من السلسلة الزمنية — تصل آلياً عبر <span class="mono ltr">POST /api/v1/metrics</span>، ويسجّلها كل حفظٍ للحقول أيضاً.<br>
        «—» يعني أن المصدر لم يُسجَّل بعد لا أن النتيجة صفر.
    </p>
</details>
@endsection
