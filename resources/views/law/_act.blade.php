{{-- $p من `ActPage::of`، و$a المحضر --}}
@php
    $post = route('law.minute', $a->id); $w = $p['waits'];
    $who = fn (?array $x, string $did) => $x === null ? '' : new \Illuminate\Support\HtmlString(e($x['by'] ? "{$did} {$x['by']} في " : 'كان ذلك في ') . '<bdi>' . e($x['on']) . '</bdi>.');
@endphp
<section class="{{ $w ? 'sl-next' : 'sl-why' }}" id="state" aria-labelledby="lw-state">
@if ($w)
    <h3 id="lw-state">{{ $w['cancels'] ? 'طُلب إلغاؤه، وينتظر من يحسمه' : 'ينتظر من يعتمده' }}</h3>
    <p>{{ $who($w, 'طلبه') }}@if ($w['why']) السبب: {{ $w['why'] }}@endif</p>
    @if ($w['stale'])<p class="wq-say wn">تغيّر المحضرُ أو ورقتُه بعد الطلب، فلا يُحسم على ما لم يكن فيه.</p>
        @if ($p['mayAsk'])@include('law._act_ask', ['cancels' => $w['cancels'], 'again' => true])@endif
    @else
        @if ($p['paper'] && $p['paper']['url'])<p>اقرأ ورقتَه الموقعة قبل أن تحسم: <a href="{{ $p['paper']['url'] }}">{{ $p['paper']['label'] }}</a></p>@endif
        <div class="wq-do">@if ($w['noApprove'] === null)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="approve"><input type="hidden" name="asked" value="{{ $w['asked'] }}"><input type="hidden" name="seen" value="{{ $w['seen'] }}"><button class="btn p" data-confirm="{{ $w['cancels'] ? 'يُلغى المحضرُ ويبقى في السجل بسببه. متابعة؟' : 'لا يُعدّل المحضرُ بعد اعتماده ولا يُحذف. متابعة؟' }}">{{ $w['cancels'] ? 'وافق على إلغائه' : 'اعتمده' }}</button></form>@endif
            @if ($w['noReject'] === null)<details class="wq-more" @if (old('do') === 'reject') open @endif><summary>رُدَّ الطلب</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="reject"><input type="hidden" name="asked" value="{{ $w['asked'] }}"><label>لماذا؟ يصل السببُ إلى من طلب<input class="inp" name="note" id="f-note" maxlength="300" value="{{ old('do') === 'reject' ? old('note') : '' }}" required></label><button class="btn">رُدَّه</button></form></details>@endif</div>
        @if ($w['noApprove'] !== null)<p class="wq-nil">{{ $w['noApprove'] }}.</p>@endif
    @endif
@elseif ($p['draft'] && $p['blind'])
    <h3 id="lw-state">مسودة</h3>
    <p class="wq-nil">في المحضر ما لا يظهر لحسابك، فلا يُقال هنا ما ينقصه. يطلب اعتمادَه من يقرؤه كاملاً.</p>
@elseif ($p['draft'] && $p['lacks'])
    <h3 id="lw-state">ينقصه ليُعتمد</h3>
    @include('law._act_refused')
    <ul class="lw-g">@foreach ($p['lacks'] as $k => $x)<li><b>{{ $x }}</b>@if ($p['mayAsk'])<span><a href="{{ route('m.edit', ['acts', $a->id]) }}#f-{{ $k }}">اكتبه</a></span>@endif</li>@endforeach</ul>
@elseif ($p['draft'])
    <h3 id="lw-state">{{ $p['refused'] ? 'رُدّ طلبُ اعتماده' : 'اكتمل، ولم يُطلب اعتمادُه' }}</h3>
    @include('law._act_refused')
    @if ($p['mayAsk'])@include('law._act_ask', ['cancels' => false, 'again' => false])
    @else<p class="wq-nil">يطلب اعتمادَه من يكتب المحاضر.</p>@endif
@elseif ($p['cancelled'])
    <h3 id="lw-state">أُلغي</h3>
    <p>{{ $who($p['cancelled'], 'وافق على إلغائه') }}@if ($p['cancelled']['why']) السبب: {{ $p['cancelled']['why'] }}@endif</p>
    <p class="wq-nil">{{ $who($p['approved'], 'وكان قد اعتمده') }}</p>
@else
    <h3 id="lw-state">معتمد</h3>
    <p>{{ $who($p['approved'], 'اعتمده') }}</p>
    @include('law._act_refused')
    @if ($p['moved'])<p class="wq-say wn">ورقتُه الموقعة ليست كما كانت حين اعتُمد: {{ $p['moved'] }}.</p>@endif
    @if ($p['writes'])<p>المحضرُ لا يكتب «{{ $p['writes']['label'] }}» في ملفِّ الكيان من نفسه. <a href="{{ $p['writes']['url'] }}">اكتبه هناك، ومصدرُه هذا المحضر</a></p>@endif
    @if ($p['rests'])<p class="wq-nil">لا يُلغى المحضرُ وعليه ما يستند إليه: {{ implode('، و', $p['rests']) }}.</p>
    @elseif ($p['mayAsk'])<div class="wq-do">@include('law._act_ask', ['cancels' => true, 'again' => false])</div>@endif
@endif</section>
@includeWhen($p['dividend'], 'law._dividend')
