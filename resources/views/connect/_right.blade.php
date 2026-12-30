{{-- المفتاح: من أين يأتي، وحقولُه حين تكون الهويّةُ مؤكَّدة. لا تعود قيمةٌ إلى حقل. المتغيّرات: $p، $a، $may --}}
<div class="sl-src">@include('connect._asks', ['asks' => $p['asks']])</div>
@if (! hub_stepup_ok())
<p class="sub">يُكتب المفتاح بعد أن تؤكد هويتك.</p>
<a class="btn p" href="{{ route('stepup.show', ['next' => route('connect.account', $a->id, false)]) }}">أكّد هويتك لتكتب المفتاح</a>
@else
@if (isset($may['give_right']))
<form method="POST" action="{{ route('connect.account.right', $a->id) }}" autocomplete="off">@csrf<input type="hidden" name="seen" value="{{ $a->lock_version }}">
    @foreach ($p['asks']['secrets'] as $s)
        @continue($s['by_itself'])
        <label>{{ $s['name'] }}@if ($s['is_optional']) (اختياري)@endif
            @if ($s['key'] === 'private_key')<textarea class="inp" id="f-secrets.{{ $s['key'] }}" name="secrets[{{ $s['key'] }}]" rows="4" dir="ltr" autocomplete="off" spellcheck="false" placeholder="-----BEGIN PRIVATE KEY-----"></textarea>
            @else<input class="inp" type="password" id="f-secrets.{{ $s['key'] }}" name="secrets[{{ $s['key'] }}]" dir="ltr" autocomplete="new-password" spellcheck="false" maxlength="8000">@endif
            @if ($s['says'])<small>{{ $s['says'] }}</small>@endif</label>
    @endforeach
    <label>ينتهي في <input class="inp" type="date" name="ends_on" value="{{ old('ends_on') }}" min="{{ now()->toDateString() }}"><small>إن ذكر المزود يوماً. تُنبَّه قبله</small></label>
    <button class="btn p">احفظ المفتاح مشفراً</button>
</form>
@endif
@if (isset($may['consent']))
<form method="POST" action="{{ route('connect.account.consent', $a->id) }}">@csrf
    <p class="sub">احفظ حقول التطبيق أولاً، ثم اذهب إلى صفحة المزود لتوافق على القراءة هناك. تعود منها إلى هنا.</p>
    <button class="btn p">اذهب إلى صفحة المزود</button></form>
@endif
@endif
