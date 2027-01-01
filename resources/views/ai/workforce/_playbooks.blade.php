{{-- اختيارُ كتيّب العمل لطلب. المتغيّرات: $p (Plans::show)، $books --}}
<section class="ai-form" aria-labelledby="wp-h1"><h3 id="wp-h1">{{ $p['playbook'] ? 'كتيّب آخر' : 'أي عمل هذا؟' }}</h3>
    @unless ($p['playbook'])<p>{{ $p['among'] ? 'يشبه أكثر من عمل. اختر واحداً.' : 'لم يُعرف من كلماته. اختر الأقرب إليه.' }}</p>@endunless
    @if ($p['among'])<div class="wf-wide">@foreach ($p['among'] as $a)<form method="POST" action="{{ route('ai.workforce.plans.choose', $p['id']) }}">@csrf<input type="hidden" name="playbook" value="{{ $a['key'] }}"><button class="btn">{{ $a['title'] }}</button></form>@endforeach</div>@endif
    <div class="wf-wide"><form class="wf-set" method="POST" action="{{ route('ai.workforce.plans.choose', $p['id']) }}">@csrf<select class="inp" name="playbook" required aria-label="كتيّب العمل"><option value="">كل الكتيّبات</option>@foreach ($books as $k => $t)<option value="{{ $k }}" @selected($k === ($p['playbook']['key'] ?? null))>{{ $t }}</option>@endforeach</select> <button class="btn ghost">استعمله</button></form>
        @if ($p['can']['ask_model'])<form method="POST" action="{{ route('ai.workforce.plans.model', $p['id']) }}">@csrf<button class="btn ghost">اسأل نموذجاً (بكلفة)</button></form>@endif</div>
</section>
