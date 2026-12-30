@use('App\Support\Platform\Modules\FieldMask')
{{-- أمرُ التغيير: مسارُه (اعتماد ← تطبيق) ومستندُه — يُعرَض فوق تفاصيل الوحدة --}}
@php
    $coNoSt = FieldMask::hidden('changeorders', 'status');
    $coStatus = $coNoSt ? '' : ($row->status ?? 'مسودة');
    $coCanE = hub_can(auth()->user(), 'changeorders', 'e');
    $coApplied = ! empty($row->applied_at);
@endphp
@php $coAt = $coApplied ? 3 : (int) array_search($coStatus, ['مسودة', 'قيد الاعتماد', 'معتمد'], true); $coOff = ! $coApplied && ! in_array($coStatus, ['مسودة', 'قيد الاعتماد', 'معتمد'], true); @endphp
<section class="wq-box"><h4>مسارُ أمر التغيير @if ($coNoSt)<small>المرحلة {{ FieldMask::TEXT }}</small>@elseif ($coOff)<span class="bdg {{ hub_tone($coStatus) }}">{{ $coStatus }}</span>@endif</h4>
    @unless ($coNoSt)<ol class="wq-way flat">@foreach (['مسودة', 'قيد الاعتماد', 'معتمد', 'مطبَّق'] as $i => $st)<li class="{{ $coOff ? '' : ($i < $coAt || $coApplied ? 'done' : ($i === $coAt ? 'now' : '')) }}"><b>{{ $st }}</b></li>@endforeach</ol>@endunless
    <div class="wq-do">
        @php $xNight = hub_export_blocked_now('changeorders'); @endphp
        <a class="btn p sm" href="{{ route('changeorders.pdf', $row->id) }}" target="_blank" rel="noopener"
           @if ($xNight) title="{{ 'نقل الملفات ممنوع خارج وقت العمل — يعود متاحاً مع بداية الدوام' }}" @endif>مستند التغيير PDF</a>
        @if (! empty($row->project_id))
            <a class="btn ghost sm" href="{{ route('m.show', ['projects', $row->project_id]) }}">مشروعه</a>
        @endif
        @if (! empty($row->quote_id))
            <a class="btn ghost sm" href="{{ route('m.show', ['quotes', $row->quote_id]) }}">عرضه المصدر</a>
        @endif
        @if ($coCanE && ! $row->trashed())
            {{-- Permissions 360 · 05.4: الخادمُ يشترط projects:e أيضاً — فلا زرٌّ يظهر ثم يُصَدّ --}}
            @if ($coStatus === 'معتمد' && ! $coApplied && hub_can(auth()->user(), 'projects', 'e'))
                <form method="POST" action="{{ route('changeorders.apply', $row->id) }}"
                      data-confirm="تطبيقُ أمر التغيير على المشروع؟ تتطوّر قيمتُه التعاقدية — والعرضُ المقبول لا يُمَسّ.">
                    @csrf<button class="btn p sm">تطبيقٌ على المشروع</button>
                </form>
            @elseif ($coApplied && ! $coNoSt)
                <span class="chip">✓ طُبِّق {{ \Illuminate\Support\Str::limit(str_replace('T', ' ', optional($row->applied_at)->toIso8601String()), 16, '') }}</span>
            @endif
        @endif
    </div>
    <p class="wq-nil">التطبيقُ يمدّد خطَّ أساس المشروع، ولا يُعدّل العرضَ المقبول.</p></section>
