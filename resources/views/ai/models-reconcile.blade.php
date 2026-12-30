@extends('layouts.app')
@section('title', 'مطابقةُ النماذج')
@section('content')

{{-- ═══ أين يفترق Hub عن البوّابة؟ ═══

     **قراءةٌ محضةٌ لا تُصلِح شيئاً.** الإصلاحُ قرارُ إنسانٍ يراه قبل أن يتّخذه،
     ومصالحةٌ تلقائيّةٌ تحذف صفّاً أو تُعيد نشرَ نموذجٍ **بلا أن يعلم أحد** أسوأُ
     من الافتراقِ نفسِه. --}}

<div class="tk-top"><h2>مطابقةُ نماذجِ {{ $provider->label }}</h2><p>ما في Hub مقابلَ ما هو منشورٌ عند البوّابة</p>
    <a class="btn ghost sm" href="{{ route('ai.models.index', $provider) }}">🧠 النماذج</a>
    <a class="btn ghost sm" href="{{ route('ai.models.browse', $provider) }}">🔍 اكتشاف</a>
</div>

@include('ai._sections')

@if (! $report['ok'])
    <div class="tk-note wn"><b>تعذّرت القراءة</b> {{ $report['error'] }} — <b>ولا يُقرَأ هذا افتراقاً</b>: البوّابةُ لم تُسأل.</div>
@else

{{-- كفّتان والمتّفقُ بينهما --}}
<div class="rq">
    <section class="{{ $report['hub_only'] !== [] ? 'gap' : '' }}">
        <h3>في Hub بلا نشر <b>{{ count($report['hub_only']) }}</b></h3>
        @if ($report['hub_only'] !== [])
        <ul>@foreach ($report['hub_only'] as $r)<li><b class="mono ltr">{{ $r['litellm_model_name'] }}</b><span class="mono ltr">{{ $r['upstream_model'] }}</span><small>{{ $r['enabled'] ? 'مُفعَّل' : 'مُعطَّل' }}</small></li>@endforeach</ul>
        <p class="tk-hint">يبدو متاحاً في الشاشاتِ و<b>يسقط عند أوّلِ طلبٍ حقيقيّ</b> — فالبوّابةُ لا تعرفه. أزِله من Hub، أو أعِد تبنّيَه من الاكتشافِ لينشُر من جديد.</p>
        @endif
    </section>
    <div class="rq-mid"><b>{{ $report['matched'] }}</b><span>مُتطابقٌ في الطرفَين</span></div>
    <section class="{{ $report['gateway_only'] !== [] ? 'gap' : '' }}">
        <h3>منشورٌ عند البوّابةِ بلا صفٍّ في Hub <b>{{ count($report['gateway_only']) }}</b></h3>
        @if ($report['gateway_only'] !== [])
        <ul>@foreach ($report['gateway_only'] as $r)<li><b class="mono ltr">{{ $r['litellm_model_name'] }}</b><span class="mono ltr">{{ $r['upstream_model'] }}</span><small class="mono ltr">{{ $r['deployment_id'] }}</small></li>@endforeach</ul>
        <p class="tk-hint">تهيئةٌ حيّةٌ <b>لا يحكمها Hub</b>: تُنفق ولا تُعرَض ولا تُطفأ من مركزِ الذكاء. تبنَّها من <a href="{{ route('ai.models.browse', $provider) }}">شاشةِ الاكتشاف</a> لتصير مرئيّةً ومحكومة.</p>
        @endif
    </section>
</div>

@if ($report['hub_only'] === [] && $report['gateway_only'] === [])
    <p class="tk-hint"><b>الطرفانِ متّفقان.</b> كلُّ ما في Hub منشورٌ عند البوّابة، ولا نشرَ عندها خارجَ علمِنا.</p>
@endif

@endif

@endsection
