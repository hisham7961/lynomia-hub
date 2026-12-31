{{-- من يصل إلى الكيان: بشركته، أو بمنحةٍ باسمه. لحامل إذن المنح --}}
@php
    use App\Models\LegalEntityGrant;
    $post = route('law.act', $e->id); $now = $grants->filter(fn ($g) => $g->revoked_at === null && ! $g->ends_on?->lt(today())); $old = $grants->diff($now);
@endphp
<section class="sl-src"><h3>وصولٌ باسم الشخص</h3>
    @if ($now->isEmpty())<p class="wq-nil">لم يُعطَ أحدٌ وصولاً باسمه. المالكُ يصل دائماً.</p>
    @else<ul class="lw-l">@foreach ($now as $g)<li class="lw-f"><div><b><bdi>{{ $g->user?->name }}</bdi></b><small>{{ implode('، ', ['يقرأ', ...array_map(fn ($a) => LegalEntityGrant::AREAS[$a] ?? $a, (array) $g->areas)]) }}</small><small>{{ $g->purpose }}</small></div>
        <small>من <bdi>{{ $g->starts_on?->toDateString() }}</bdi> {{ $g->ends_on ? 'إلى ' : 'بلا نهاية' }}<bdi>{{ $g->ends_on?->toDateString() }}</bdi>@if ($g->granted_by)، أعطاه {{ $who[$g->granted_by] ?? '—' }}@endif
            <details class="wq-more" @if (old('grant') === $g->id) open @endif><summary>اسحبه</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="take"><input type="hidden" name="grant" value="{{ $g->id }}"><label>لماذا؟<input class="inp" name="reason" maxlength="300" value="{{ old('grant') === $g->id ? old('reason') : '' }}" required></label><button class="btn">اسحب الوصول</button></form></details></small></li>@endforeach</ul>@endif
    <details class="wq-more" @if (old('do') === 'give') open @endif><summary>أعطِ وصولاً</summary>
        @if ($receivers->isEmpty())<p class="wq-nil">لا حسابَ نشطٌ لا يصل إليه من شركته.</p>
        @else<form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="give">
            <label>الشخص<select class="inp" name="user" id="f-user" required><option value="">اختر</option>@foreach ($receivers as $x)<option value="{{ $x->id }}" @selected(old('user') === $x->id)>{{ $x->name }}</option>@endforeach</select></label>
            <label>من<input class="inp mono" type="date" name="from" id="f-from" min="{{ today()->toDateString() }}" value="{{ old('from', today()->toDateString()) }}" required></label>
            <label>إلى<input class="inp mono" type="date" name="until" id="f-until" min="{{ today()->toDateString() }}" value="{{ old('until') }}"></label>
            <label class="wide">لماذا يحتاجه؟<input class="inp" name="purpose" id="f-purpose" maxlength="500" value="{{ old('purpose') }}" required></label>
            @if ($mayPrivate || $mayWrite)<fieldset id="f-areas"><legend>فوق القراءة، إن كان دورُه يحمل الإذن</legend>@if ($mayPrivate)<label class="chk"><input type="checkbox" name="areas[]" value="private" @checked(in_array('private', (array) old('areas', []), true))> {{ LegalEntityGrant::AREAS['private'] }}</label>@endif @if ($mayWrite)<label class="chk"><input type="checkbox" name="areas[]" value="write" @checked(in_array('write', (array) old('areas', []), true))> {{ LegalEntityGrant::AREAS['write'] }}</label>@endif</fieldset>@endif
            <button class="btn p">أعطه الوصول</button></form>@endif</details></section>
<section class="sl-src"><h3>يصلون إليه من شركته</h3>
    @if ($through->isEmpty())<p class="wq-nil">لا أحد. الدورُ يحتاج «قراءة الملف القانوني» على الشركات.</p>
    @else<ul class="wq-acted">@foreach ($through as $x)<li><span>{{ $x->name }}</span><small>{{ $x->role?->name }}</small></li>@endforeach</ul>@endif</section>
@if ($old->isNotEmpty())<section class="sl-src"><h3>وصولٌ انتهى</h3><ul class="lw-l">@foreach ($old as $g)<li class="lw-f"><div><b><bdi>{{ $g->user?->name }}</bdi></b><small>{{ $g->purpose }}</small></div><small>@if ($g->revoked_at)سُحب <bdi>{{ $g->revoked_at->toDateString() }}</bdi>@if ($g->revoked_by)، {{ $who[$g->revoked_by] ?? '—' }}@endif: {{ $g->revoked_reason }}@else انتهى <bdi>{{ $g->ends_on?->toDateString() }}</bdi>@endif</small></li>@endforeach</ul></section>@endif
