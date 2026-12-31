{{-- حقولُ صفحةٍ مراقَبة. يتوقع $was و$p (أو null) و$rivals --}}
<label>اسمها<input class="inp" name="name" maxlength="160" required value="{{ $was('name', $p['name'] ?? '') }}" placeholder="أسعار باقاتهم"></label>
<label>ما يهمّك فيها<input class="inp" name="words" maxlength="160" value="{{ $was('words', $p['words'] ?? '') }}" placeholder="باقة النمو، شهرياً"></label>
<label>تُقرأ<select class="inp" name="every">@foreach (['day' => 'كلَّ يوم', 'week' => 'كلَّ أسبوع'] as $k => $n)<option value="{{ $k }}" @selected($was('every', $p['every'] ?? 'day') === $k)>{{ $n }}</option>@endforeach</select></label>
<label>المنافس<select class="inp" name="rival"><option value="">ليست لمنافس</option>@foreach ($rivals as $id => $n)<option value="{{ $id }}" @selected($was('rival', $p['rival_id'] ?? '') === $id)>{{ $n }}</option>@endforeach</select></label>
<p class="wq-nil wide">اترك «ما يهمّك فيها» فارغاً لتُراقَب كلُّها، أو اكتب كلماتٍ بفواصل ليصلك ما تغيّر في سطورها وحدَها.</p>
