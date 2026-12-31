{{-- شركاتٌ بموعد: ما مُنح لهذا الحساب، ونموذجُ منحٍ وسحب. الحكمُ في CompanyGrantDesk — يتوقع: $u و$grants --}}
@php
    $gBag = $errors->getBag('grants');
    $gSay = ['open' => ['ok', 'حتى'], 'later' => ['wn', 'تبدأ'], 'ended' => ['', 'انتهت'], 'revoked' => ['no', 'سُحبت']];
@endphp
<section id="grants" aria-labelledby="grants-h">
    <h2 class="us-gh" id="grants-h">شركاتٌ بموعد</h2>
    @if ($grants['shut'])
        <p class="us-gn wn">لا يرى هذا الحساب أيَّ شركة الآن، ولا قائمةَ دائمةً له{!! $grants['opens'] ? '. تبدأ منحتُه القادمة يوم <bdi class="ltr">' . e($grants['opens']) . '</bdi>' : ': انتهت منحُه أو سُحبت' !!}.</p>
    @elseif ($grants['narrows'])
        <p class="us-gn wn">يرى هذا الحساب كلَّ الشركات إلى أن تبدأ منحتُه يوم <bdi class="ltr">{{ $grants['narrows'] }}</bdi>. ومن ذلك اليوم لا يرى إلا ما مُنح له، ولا شيءَ بعد نهايته.</p>
    @endif
    @error('grant', 'grants')<p class="us-gn wn">{{ $message }}</p>@enderror
    @if ($grants['rows'])
        <dl class="us-locks">
            @foreach ($grants['rows'] as $g)
                @php [$gTone, $gWord] = $gSay[$g['state']]; $gx = $g['grant']; @endphp
                <div class="{{ $gTone }}"><dt>{{ $g['name'] }}</dt>
                    <dd>{{ $gWord }} @if ($g['state'] === 'later')<bdi class="ltr">{{ $gx->starts_at->format('Y-m-d') }}</bdi> وتنتهي @endif<bdi class="ltr">{{ ($g['state'] === 'revoked' ? $gx->revoked_at : $gx->ends_at)->format('Y-m-d') }}</bdi>
                        <small>منحها {{ $g['by'] }} يوم <bdi class="ltr">{{ $gx->created_at?->format('Y-m-d') }}</bdi>: {{ $gx->reason }}</small>
                        @if ($g['state'] === 'revoked')<small>سببُ السحب: {{ $gx->revoked_reason }}</small>@endif
                        @if ($gx->isOpen())
                            <form method="POST" action="{{ route('users.grants.takeback', [$u, $gx->id]) }}" class="us-take" data-confirm="سحبُ «{{ $g['name'] }}» من «{{ $u->name }}» الآن؟">
                                @csrf<label class="vh" for="tb-{{ $gx->id }}">سببُ السحب</label>
                                <input class="inp" id="tb-{{ $gx->id }}" name="take_back_reason" placeholder="سببُ السحب" maxlength="500" required>
                                <button class="btn sm">اسحبها</button>
                            </form>
                        @endif
                    </dd></div>
            @endforeach
        </dl>
        @error('take_back_reason', 'grants')<p class="us-gn wn">{{ $message }}</p>@enderror
    @endif
    @if (! $grants['rows'] && ! $grants['others'] && ! $grants['companies'])<p class="us-gn">يرى كلَّ شركةٍ تملك فتحها له، فلا شيءَ يُفتح بموعد.</p>@endif
    @if ($grants['others'])<p class="us-gn">وله منحٌ أخرى لشركاتٍ خارج نطاقك: {{ $grants['others'] }}.</p>@endif

    @if ($u->status === \App\Models\User::STATUS_ACTIVE && $grants['companies'])
        <form class="us-form" method="POST" action="{{ route('users.grants.store', $u) }}">
            @csrf
            <fieldset><legend>افتح له شركةً إلى موعد</legend>
                <div class="us-wide"><span>الشركة</span>
                    <div class="us-cos">
                        @foreach ($grants['companies'] as $cid => $cn)
                            <label><input type="checkbox" name="company_ids[]" value="{{ $cid }}" @checked(in_array((string) $cid, (array) old('company_ids', []), true))><span>{{ $cn }}</span></label>
                        @endforeach
                    </div>
                    @error('company_ids', 'grants')<span class="ferr">{{ $message }}</span>@enderror
                </div>
                <label><span>من يوم</span><input class="inp ltr" type="date" name="starts_on" value="{{ old('starts_on') }}">
                    <small>فارغ = من الآن.</small>@error('starts_on', 'grants')<span class="ferr">{{ $message }}</span>@enderror</label>
                <label><span>إلى نهاية يوم <b class="req">*</b></span><input class="inp ltr" type="date" name="ends_on" value="{{ old('ends_on') }}" required>
                    <small>بعده تُغلق عنه وحدها.</small>@error('ends_on', 'grants')<span class="ferr">{{ $message }}</span>@enderror</label>
                <label class="us-wide"><span>السبب <b class="req">*</b></span><input class="inp" name="reason" value="{{ old('reason') }}" minlength="{{ \App\Support\Access\CompanyGrantDesk::LEAST_REASON }}" maxlength="500" required>
                    @error('reason', 'grants')<span class="ferr">{{ $message }}</span>@enderror</label>
                @if ($grants['unlimited'])
                    <label class="us-wide us-nar"><input type="checkbox" name="narrow" value="1" @checked(old('narrow')) required>
                        <span>هذا الحساب يرى كلَّ الشركات. من بداية المنحة (اليومُ المكتوب في «من يوم»، أو الآن إن تُرك فارغاً) لا يرى إلا ما مُنح له، وبعد نهايتها لا يرى أيَّ شركة حتى يُمنح غيرَها أو يُرفع عنه القيد.</span></label>
                    @error('narrow', 'grants')<span class="ferr">{{ $message }}</span>@enderror
                @endif
            </fieldset>
            <div class="formfoot"><button class="btn p">افتحها له</button></div>
        </form>
    @endif

    @if ($grants['shut'] && hub_company_ids() === null)
        <details class="us-lift"><summary>أعِد الحسابَ بلا قيد</summary>
            <form method="POST" action="{{ route('users.grants.lift', $u) }}" class="us-take" data-confirm="يرى «{{ $u->name }}» كلَّ الشركات من الآن. متأكد؟">
                @csrf<label class="vh" for="lift-r">السبب</label>
                <input class="inp" id="lift-r" name="reason" placeholder="السبب" minlength="{{ \App\Support\Access\CompanyGrantDesk::LEAST_REASON }}" maxlength="500" required>
                <button class="btn sm">ارفع القيد</button>
            </form>
        </details>
    @endif

    @if ($grants['acts'])@include('users._acts', ['acts' => $grants['acts']])@endif
</section>
