{{-- حقولُ صفحةٍ مراقَبة. يتوقع $was و$p (أو null) و$rivals --}}
<label>اسمها<input class="inp" name="name" maxlength="160" required value="{{ $was('name', $p['name'] ?? '') }}" placeholder="أسعار باقاتهم"></label>
<label>ما يهمّك فيها<input class="inp" name="words" maxlength="160" value="{{ $was('words', $p['words'] ?? '') }}" placeholder="باقة النمو، شهرياً"></label>
<label>تُقرأ<select class="inp" name="every">@foreach (['day' => 'كلَّ يوم', 'week' => 'كلَّ أسبوع'] as $k => $n)<option value="{{ $k }}" @selected($was('every', $p['every'] ?? 'day') === $k)>{{ $n }}</option>@endforeach</select></label>
<label>المنافس<select class="inp" name="rival"><option value="">ليست لمنافس</option>@foreach ($rivals as $id => $n)<option value="{{ $id }}" @selected($was('rival', $p['rival_id'] ?? '') === $id)>{{ $n }}</option>@endforeach</select></label>
@if ($reads ?? false)
<label>الأسعار التي فيها<select class="inp" name="facts">@foreach (['0' => 'لا تُستخرج', '1' => 'تُستخرج وتُعرض عليك'] as $k => $n)<option value="{{ $k }}" @selected((string) $was('facts', ($p['facts'] ?? false) ? '1' : '0') === (string) $k)>{{ $n }}</option>@endforeach</select></label>
<label>ومعها من الموقع نفسه<select class="inp" name="within">@for ($i = 0; $i <= \App\Support\Insights\Strategy\Market\PageFinds::WITHIN; $i++)<option value="{{ $i }}" @selected((int) $was('within', $p['within'] ?? 0) === $i)>{{ $i ? \App\Support\Platform\Counted::of($i, 'page') : 'هذه الصفحة وحدها' }}</option>@endfor</select></label>
@endif
<p class="wq-nil wide">اترك «ما يهمّك فيها» فارغاً لتُراقَب كلُّها، أو اكتب كلماتٍ بفواصل ليصلك ما تغيّر في سطورها وحدَها.</p>
