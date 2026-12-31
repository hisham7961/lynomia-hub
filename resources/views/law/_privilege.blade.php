{{-- السريةُ المهنية على ورقة: $paper، و$of نوعُها، و$p من `Privilege::panel` --}}
@php $n = $p['notes'][$paper->id] ?? null; $mine = old('paper') === (string) $paper->id; $f = $mine ? 'f-' : 'p' . $paper->id . '-'; @endphp
@if ($n)
    <p>{{ $n['why'] }}</p>
    <p class="wq-nil">وسمها {{ $n['by'] }} في <bdi>{{ $n['on'] }}</bdi>@if ($n['case'] && $paper->privileged_for_case_id)، وهي عن قضية <a href="{{ route('m.show', ['cases', $paper->privileged_for_case_id]) }}">{{ $n['case'] }}</a>@endif. لا يعرف بها إلا حاملُ إذنها، ولا تخرج برابطٍ ولا حزمةٍ ولا تصدير، ولا يقرؤها نموذج.</p>
    @if ($n['same']['at'] || $n['same']['unseen'])<p>والملفُّ نفسُه غيرُ موسومٍ @if ($n['same']['at'])على @foreach ($n['same']['at'] as $x)<a href="{{ $x['url'] }}">{{ \Illuminate\Support\Str::limit($x['name'], 70) }}</a>@if (! $loop->last)، @endif @endforeach @endif
        @if ($n['same']['unseen']){{ $n['same']['at'] ? '، ومنه' : 'في مكانٍ آخر: ' }} {{ \App\Support\Platform\Counted::of($n['same']['unseen'], 'file') }} حيث لا تقرأ أنت@endif. من يقرأ ذلك السجلَّ يقرؤه، فاجعله سرياً هناك أيضاً أو احذفه.</p>@endif
    @if ($p['lift'])<form method="POST" action="{{ route('law.paper', [$of, $paper->id]) }}" class="wq-invite">@csrf<input type="hidden" name="do" value="lift"><input type="hidden" name="paper" value="{{ $paper->id }}">
        <label for="{{ $f }}reason">لماذا تُرفع السرية؟<input class="inp" id="{{ $f }}reason" name="reason" maxlength="300" value="{{ $mine ? old('reason') : '' }}" required></label>
        <button class="btn" data-confirm="من بعدها يرى الورقةَ كلُّ من يرى سجلَّها. متابعة؟">ارفع السرية</button></form>@endif
@elseif ($p['mark'])
    <p class="wq-nil">لما بينكم وبين محاميكم. من بعدها لا يعرف بالورقة إلا حاملُ إذن «{{ hub_fine_perms()[\App\Support\Documents\DocumentPolicy::PRIVILEGED]['label'] ?? 'الأوراق السرية مهنياً' }}»، ولا تخرج برابطٍ ولا حزمةٍ ولا تصدير، ولا يقرؤها نموذج.</p>
    <form method="POST" action="{{ route('law.paper', [$of, $paper->id]) }}" class="wq-invite">@csrf<input type="hidden" name="do" value="mark"><input type="hidden" name="paper" value="{{ $paper->id }}">
        <label for="{{ $f }}reason">عمَّ هي، ومع أيِّ محامٍ؟<input class="inp" id="{{ $f }}reason" name="reason" maxlength="500" value="{{ $mine ? old('reason') : '' }}" required></label>
        @if ($p['cases'])<label for="{{ $f }}case">القضية <small>اختياري</small><select class="inp" id="{{ $f }}case" name="case"><option value="">بلا قضية</option>@foreach ($p['cases'] as $id => $t)<option value="{{ $id }}" @selected($mine && old('case') === (string) $id)>{{ $t }}</option>@endforeach</select></label>@endif
        <button class="btn">اجعلها سريةً مهنياً</button></form>
@endif
@if ($mine)@foreach (['reason', 'case'] as $k)@error($k)<span class="ferr">{{ $message }}</span>@enderror @endforeach @endif
