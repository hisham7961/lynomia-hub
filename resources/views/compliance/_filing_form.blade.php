{{-- ما يُكتب في تقديم: $do، و$of ما كُتب من قبل أو null، و$f سطرُه أو null، و$applying القواعدُ التي تنطبق، و$back أعاد النموذجُ نفسُه، و$veiled ما كُتب لا يظهر له --}}
@php
    $veiled ??= false;
    $o = fn (string $k, $was = null) => $back ? old($k) : ($veiled && in_array($k, ['said_by', 'said_where', 'summary'], true) ? null : $was);
@endphp
<form method="POST" action="{{ $post }}" enctype="multipart/form-data" class="wq-invite">@csrf<input type="hidden" name="do" value="{{ $do }}">@if ($f)<input type="hidden" name="filing" value="{{ $f['id'] }}">@endif
    @if ($do === 'open')<label>أوّلُ الفترة<input class="inp mono" type="date" name="from" value="{{ $o('from') }}" required></label><label>آخرُها<input class="inp mono" type="date" name="to" value="{{ $o('to') }}" required></label>@endif
    <label>بقول من يُقدَّم<select class="inp" name="basis" required><option value="">اختر</option>@if ($applying)<option value="rule" @selected($o('basis', $of?->basis) === 'rule')>قاعدةٌ معتمدةٌ تنطبق على الكيان</option>@endif<option value="person" @selected($o('basis', $of?->basis) === 'person')>شخصٌ مسمّى</option></select></label>
    @if ($applying)<label>القاعدة<select class="inp" name="version"><option value="">لا قاعدة</option>@foreach ($applying as $k => $n)<option value="{{ $k }}" @selected($o('version', $of?->rule_version_id) === $k)>{{ $n }}</option>@endforeach</select></label>@endif
    <label>اسمُ الشخص وصفتُه<input class="inp" name="said_by" maxlength="200" value="{{ $o('said_by', $of?->said_by) }}" @if (! $applying && ! $veiled) required @endif></label><label>أين قاله ومتى<input class="inp" name="said_where" maxlength="300" value="{{ $o('said_where', $of?->said_where) }}" @if (! $applying && ! $veiled) required @endif></label>
    <label class="wide">ما الذي يُقدَّم<textarea class="inp" name="summary" rows="3" maxlength="4000">{{ $o('summary', $of?->summary) }}</textarea></label>
    <label>الورقةُ التي ستُقدَّم<input class="inp" type="file" name="file"></label>
    @if ($veiled)<p class="wq-nil wide">ما كُتب هنا لا يظهر لحسابك. اتركه فارغاً ليبقى كما هو.</p>@endif
    @if ($p['private'])<label class="wide"><span><input type="checkbox" name="nothing_private" value="1" @checked($back ? old('nothing_private') : $of && ! $of->said_private)> ليس فيما كتبتُه ولا في ورقته بيانٌ خاصٌّ من ملفّ الكيان (الملاك، رأس المال، الحسابات). بلا هذا لا يقرؤهما إلا من يرى الخاصّ.</span></label>@endif
    <button class="btn p">{{ $do === 'write' ? 'احفظ' : 'افتحه' }}</button></form>
