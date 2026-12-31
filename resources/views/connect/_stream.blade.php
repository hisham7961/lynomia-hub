{{-- نوعٌ يقوله المصدر: إلى أين بلغت قراءتُه وما ينقصه، وما يُطلب منها. المتغيّرات: $one، $door --}}
@php
    use App\Support\Connect\Shown\Clock;
    use App\Support\Platform\Counted;
    $c = $one['covered'];
    $may = array_fill_keys($one['may'], true);
    $isOld = old('dataset') === $one['dataset'];
@endphp
<div class="sq" id="s-{{ $one['dataset'] }}"><div class="tc-spec">
    <div><h3>{{ $one['name'] }}</h3><span class="bdg {{ $c['tone'] ?? '' }}">{{ $c['said'] ?? 'لا يُقرأ' }}</span></div>
    <dl><div><dt>مكتمل حتى</dt><dd>{{ $c === null ? 'لم يُختر' : Clock::there($c['to'], 'لم يكتمل بعد') }}@if ($c && $c['to'])<small>{{ $c['is_from_the_beginning'] ? 'من أول ما عنده' : '' }}@if (! $c['is_from_the_beginning'])من {{ Clock::day($c['from']) }}@endif</small>@endif</dd></div>
        <div><dt>كم مرة</dt><dd>{{ $one['is_on'] ? $one['every'] : 'لا يُقرأ' }}@if ($one['next_at'])<small>القادمة {{ Clock::at($one['next_at']) }}</small>@endif</dd></div>
        <div><dt>آخر قراءة</dt><dd>{{ $c === null ? 'لا شيء' : Clock::at($c['asked_at']) }}@if ($one['last'] && $c && $c['asked_at'])<small>{{ $one['last'] }}</small>@endif</dd></div></dl></div>
    @if ($one['why'] || ($c['holes'] ?? []) || ($c['kept_aside'] ?? 0) || $one['no_longer'] || ($one['offers']['untold'] ?? []))
    <ul class="sl-notes">
        @if ($one['why'])<li>{{ $one['why'] }}</li>@endif
        @foreach (array_slice($c['holes'] ?? [], 0, 5) as $hole)<li>لم تُقرأ كاملة: @if ($hole['from'] === $hole['to'])<bdi dir="ltr">{{ $hole['from'] }}</bdi>@else من <bdi dir="ltr">{{ $hole['from'] }}</bdi> إلى <bdi dir="ltr">{{ $hole['to'] }}</bdi>@endif</li>@endforeach
        @if (count($c['holes'] ?? []) > 5)<li>وغيرها {{ Counted::of(count($c['holes']) - 5, 'span') }}.</li>@endif
        @if ($c['kept_aside'] ?? 0)<li><a href="#refused">لم يُدخل منه: {{ Counted::of($c['kept_aside'], 'row') }}</a></li>@endif
        @if ($one['no_longer'])<li>كان المزود يرسله ولم يأتِ في آخر قراءة: {{ implode('، ', $one['no_longer']) }}</li>@endif
        @if ($one['offers']['untold'] ?? [])<li>لا يقول المزود: {{ implode('، ', $one['offers']['untold']) }}</li>@endif
    </ul>@endif
    @if ($may)
    <div class="wq-do">
        @if (isset($may['read_now']))<form method="POST" action="{{ $door('read') }}">@csrf<input type="hidden" name="dataset" value="{{ $one['dataset'] }}"><button class="btn ghost sm" name="do" value="news">اقرأ الجديد الآن</button></form>@endif
        @if (isset($may['read_days']))<details class="wq-more" @if ($isOld && old('do')) open @endif><summary>اقرأ أياماً محددة</summary>
            <form method="POST" action="{{ $door('read') }}" class="wq-invite">@csrf<input type="hidden" name="dataset" value="{{ $one['dataset'] }}">
                <label>من يوم <input class="inp" type="date" name="from" value="{{ $isOld ? old('from') : '' }}" min="{{ $one['offers']['oldest'] }}" max="{{ now()->toDateString() }}" required></label>
                <label>إلى يوم <input class="inp" type="date" name="to" value="{{ $isOld ? old('to') : '' }}" max="{{ now()->toDateString() }}" required></label>
                <button class="btn p sm" name="do" value="days">اقرأ هذه الأيام</button>
                @if (isset($may['compare']))<button class="btn ghost sm" name="do" value="compare">قارنها بما عند المزود</button>
                <p class="wq-nil wide">المقارنة تعلّم ما لم يعد عند المزود على أنه زال. وإن نقص الكثير لم يُصدَّق ذلك وقيل لك.</p>
                @if ($one['doubts'])<label class="chk wide"><input type="checkbox" name="is_believed" value="1"> راجعت المزود: ما ينقص زال فعلاً</label>@endif @endif
            </form></details>@endif
        @if (isset($may['choose']) && $one['offers'])<details class="wq-more"><summary>{{ $one['is_on'] ? 'غيّر الموعد أو أوقفه' : 'ابدأ بقراءته' }}</summary>
            <form method="POST" action="{{ $door('choose') }}" class="wq-invite">@csrf<input type="hidden" name="dataset" value="{{ $one['dataset'] }}">
                <label>كم مرة <select class="inp" name="every">@foreach ($one['offers']['every'] as $minutes => $said)<option value="{{ $minutes }}" @selected($minutes === ($one['every_minutes'] ?? $one['offers']['usual']))>{{ $said }}</option>@endforeach</select></label>
                @if ($one['offers']['is_by_days'])<label>من يوم <input class="inp" type="date" name="from" value="{{ $one['from_day']?->toDateString() }}" min="{{ $one['offers']['oldest'] }}" max="{{ now()->toDateString() }}"><small>أقدم يوم يعطيه المزود <bdi dir="ltr">{{ $one['offers']['oldest'] }}</bdi></small></label>@endif
                <button class="btn p sm" name="is_on" value="1">{{ $one['is_on'] ? 'احفظ الموعد' : 'اقرأه' }}</button>
                @if ($one['is_on'])<button class="btn ghost sm danger" name="is_on" value="0">لا تقرأه بعد الآن</button>@endif
            </form></details>
        @elseif (isset($may['choose']))<form method="POST" action="{{ $door('choose') }}">@csrf<input type="hidden" name="dataset" value="{{ $one['dataset'] }}"><button class="btn ghost sm danger" name="is_on" value="0">لا تقرأه بعد الآن</button></form>@endif
    </div>@endif
</div>
