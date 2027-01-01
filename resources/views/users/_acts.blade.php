{{-- أفعالٌ في شركةٍ بعينها: ما زِيد لهذا الحساب فوق دوره، ونموذجٌ من خطوتين لا يعرض إلا ما يُقبل. الحكمُ في CompanyGrantDesk — يتوقع: $u و$acts --}}
@php
    $aSay = ['open' => 'ok', 'ended' => '', 'revoked' => 'no', 'idle_module' => 'wn', 'idle_company' => 'wn'];
    $aIdle = ['idle_module' => 'لا يعمل الآن: دورُه لا يعرض هذه الوحدة.', 'idle_company' => 'لا يعمل الآن: هذه الشركة ليست في نطاقه.'];
    $aBag = $errors->getBag('acts');
    $aNow = $acts['now'];
@endphp
<h2 class="us-gh" id="acts">أفعالٌ في شركةٍ بعينها</h2>
<p class="us-gn">تزيد فعلاً في شركةٍ واحدة فوق دوره: يعدّل فيها ويقرأ غيرَها. ولا تفتح له شركةً ولا وحدة.</p>
@foreach (['grant', 'co', 'mod', 'company_ids'] as $aKey)
    @if ($aBag->has($aKey))<p class="us-gn wn">{{ $aBag->first($aKey) }}</p>@endif
@endforeach
@if ($acts['rows'])
    <dl class="us-locks">
        @foreach ($acts['rows'] as $g)
            @php $gx = $g['grant']; $aOn = $gx->stands(); @endphp
            <div class="{{ $aSay[$g['state']] }}"><dt>{{ $g['company'] }} · {{ $g['module'] }}</dt>
                <dd>{{ $g['ops'] }}
                    <small>@if ($g['state'] === 'revoked')سُحب يوم <bdi class="ltr">{{ $gx->revoked_at->format('Y-m-d') }}</bdi>: {{ $gx->revoked_reason }}@elseif ($gx->ends_at){{ $aOn ? 'حتى' : 'انتهى' }} <bdi class="ltr">{{ $gx->ends_at->format('Y-m-d') }}</bdi>@else إلى أن يُسحب@endif</small>
                    <small>منحه {{ $g['by'] }} يوم <bdi class="ltr">{{ $gx->starts_at->format('Y-m-d') }}</bdi>: {{ $gx->reason }}</small>
                    @isset($aIdle[$g['state']])<small>{{ $aIdle[$g['state']] }}</small>@endisset
                    @if ($aOn)
                        <form method="POST" action="{{ route('users.grants.disallow', [$u, $gx->id]) }}" class="us-take" data-confirm="سحبُ «{{ $g['ops'] }}» في «{{ $g['company'] }}» من «{{ $u->name }}» الآن؟">
                            @csrf<label class="vh" for="da-{{ $gx->id }}">سببُ السحب</label>
                            <input class="inp" id="da-{{ $gx->id }}" name="take_back_reason" placeholder="سببُ السحب" maxlength="500" required>
                            <button class="btn sm">اسحبه</button>
                        </form>
                    @endif
                </dd></div>
        @endforeach
    </dl>
    @if ($aBag->has('take_back_reason'))<p class="us-gn wn">{{ $aBag->first('take_back_reason') }}</p>@endif
@endif

@if ($u->status === \App\Models\User::STATUS_ACTIVE && $acts['companies'] && $acts['modules'])
    @if ($acts['ops'] === null)
        <form class="us-form" method="GET" action="{{ route('users.edit', $u) }}#acts">
            <fieldset><legend>زِد له فعلاً في شركة</legend>
                <label><span>الشركة <b class="req">*</b></span><select class="inp" name="co" required><option value="">اختر</option>
                    @foreach ($acts['companies'] as $cid => $cn)<option value="{{ $cid }}">{{ $cn }}</option>@endforeach</select></label>
                <label><span>الوحدة <b class="req">*</b></span><select class="inp" name="mod" required><option value="">اختر</option>
                    @foreach ($acts['modules'] as $mk => $mn)<option value="{{ $mk }}">{{ $mn }}</option>@endforeach</select>
                    <small>ما يعرضه دورُه ولا يفعل فيه كلَّ شيء.</small></label>
            </fieldset>
            <div class="formfoot"><button class="btn">اختر الأفعال</button></div>
        </form>
    @else
        <form class="us-form" method="POST" action="{{ route('users.grants.allow', $u) }}">
            @csrf<input type="hidden" name="co" value="{{ $acts['co'] }}"><input type="hidden" name="mod" value="{{ $acts['mod'] }}">
            <fieldset><legend>{{ $acts['modules'][$acts['mod']] }} في «{{ $acts['companies'][$acts['co']] }}»</legend>
                @if ($acts['ops'])
                    <div class="us-wide"><span>يُزاد له <b class="req">*</b></span>
                        <div class="us-cos">
                            @foreach ($acts['ops'] as $op => $on)
                                <label><input type="checkbox" name="ops[]" value="{{ $op }}" @checked(in_array($op, (array) old('ops', $aNow?->ops ?? []), true))><span>{{ $on }}</span></label>
                            @endforeach
                        </div>
                        <small>وله من دوره في كلِّ شركاته: {{ $acts['role'] }}.</small>
                        @if ($aBag->has('ops'))<span class="ferr">{{ $aBag->first('ops') }}</span>@endif
                    </div>
                    <label><span>إلى نهاية يوم</span><input class="inp ltr" type="date" name="ends_on" value="{{ old('ends_on', $aNow?->ends_at?->format('Y-m-d')) }}">
                        <small>فارغ = إلى أن يُسحب.</small>@if ($aBag->has('ends_on'))<span class="ferr">{{ $aBag->first('ends_on') }}</span>@endif</label>
                    <label class="us-wide"><span>السبب <b class="req">*</b></span><input class="inp" name="reason" value="{{ old('reason') }}" minlength="{{ \App\Support\Access\CompanyGrantDesk::LEAST_REASON }}" maxlength="500" required>
                        @if ($aNow)<small>له الآن هنا: {{ implode('، ', array_map([\App\Support\Security\Escalation::class, 'opLabel'], $aNow->ops)) }}. وما تحفظه يحلّ محلَّه.</small>@endif
                        @if ($aBag->has('reason'))<span class="ferr">{{ $aBag->first('reason') }}</span>@endif</label>
                @else
                    <p class="us-gn us-wide">لا فعلَ تزيده هنا: ما ينقصه في هذه الوحدة لا تملكه أنت في هذه الشركة.</p>
                @endif
            </fieldset>
            <div class="formfoot">@if ($acts['ops'])<button class="btn p">زِده له</button>@endif<a class="btn ghost" href="{{ route('users.edit', $u) }}#acts">اختر شركةً أو وحدةً أخرى</a></div>
        </form>
    @endif
@endif
