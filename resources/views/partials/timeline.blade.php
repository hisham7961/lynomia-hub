{{--
    الخط الزمني الموحَّد لسجل — مخرجات hub_timeline().
    مصدره أربعة جداول تتشارك (module, record_id): التدقيق والتعليقات والمرفقات والإصدارات.
    $timeline  مصفوفة الأحداث (مطلوب)
--}}
@if (count($timeline))
    <section class="wq-log"><h3>ما جرى على هذا السجل</h3>
        @foreach (collect($timeline)->groupBy(fn ($e) => \Illuminate\Support\Carbon::parse($e['at'])->format('Y-m-d')) as $day => $evs)
        <div><time class="mono">{{ $day }}</time><ol>@foreach ($evs as $e)
            <li><b>{{ $e['label'] }}</b>@if ($e['title'] !== '') @if ($e['url'])<a href="{{ hub_safe_url($e['url']) }}">{{ $e['title'] }}</a>@else<span>{{ $e['title'] }}</span>@endif @endif
                <small>@if ($e['who']){{ $e['who'] }}، @endif<bdi class="mono">{{ \Illuminate\Support\Carbon::parse($e['at'])->format('H:i') }}</bdi></small></li>
        @endforeach</ol></div>
        @endforeach
    </section>
@endif
