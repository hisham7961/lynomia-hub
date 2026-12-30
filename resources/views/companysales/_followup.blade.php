{{-- مهمّةُ المتابعة بقرار إنسان: لشاشات المبيعات والمخزون والعملاء. $next من `state()` في صنف المتابعة --}}
@if ($next['task'] || $next['draft'] || $next['taken'])
<section class="sl-next" id="followup{{ ($fuNo ?? 0) ?: '' }}" aria-labelledby="sl-h4{{ ($fuNo ?? 0) ?: '' }}">
    @if ($next['task'] && $next['task']['open'])
        <h3 id="sl-h4{{ ($fuNo ?? 0) ?: '' }}">المتابعةُ جارية</h3>
        <p><a href="{{ route('m.show', ['tasks', $next['task']['id']]) }}">{{ $next['task']['title'] }}</a> <span class="bdg {{ hub_tone($next['task']['status']) }}">{{ $next['task']['status'] }}</span></p>
    @elseif ($next['taken'])
        <h3 id="sl-h4{{ ($fuNo ?? 0) ?: '' }}">المتابعةُ جارية</h3><p class="sub">لهذه الشركة مهمّةُ متابعةٍ مفتوحةٌ عند زميلٍ لك، خارج ما يظهر لحسابك من المهام.</p>
    @elseif ($next['draft'])
        @php $d = $next['draft']; $p = $next['proposal']; @endphp
        <h3 id="sl-h4{{ ($fuNo ?? 0) ?: '' }}">{{ $p ? 'مهمّةٌ مقترحةٌ تنتظر قرارك' : $fresh }}</h3>
        <p class="sub">{{ $p ? $why : 'تُنشأ مهمّةٌ واحدةٌ لهذه الشركة، ورابطُها يعود إلى هذه الأرقام.' }}
            @if ($next['task'])السابقة: <a href="{{ route('m.show', ['tasks', $next['task']['id']]) }}">{{ $next['task']['title'] }}</a> ({{ $next['task']['status'] }}).@endif</p>
        <form method="POST" action="{{ $action }}" class="sl-task">@csrf
            <input type="hidden" name="company" value="{{ $company }}">@isset($fuWhat)<input type="hidden" name="what" value="{{ $fuWhat }}">@endisset
            @isset($extra)<input type="hidden" name="metric" value="{{ $d['metric'] }}">
            <input type="hidden" name="from" value="{{ $d['from'] }}"><input type="hidden" name="to" value="{{ $d['to'] }}"><input type="hidden" name="compare" value="{{ $d['comparison'] }}"><input type="hidden" name="span" value="{{ $d['span'] ?? '' }}">@endisset
            <label class="wide">عنوان المهمّة <input class="inp" name="title" maxlength="200" required value="{{ old('title', $d['title']) }}"></label>
            <label>المسؤول <select class="inp" name="assignee_id"><option value="">بلا مسؤولٍ بعد</option>@foreach ($people as $id => $n)<option value="{{ $id }}" @selected(old('assignee_id') === $id)>{{ $n }}</option>@endforeach</select></label>
            <label>الموعد <input class="inp" type="date" name="due" min="{{ now()->toDateString() }}" value="{{ old('due', $d['due']) }}"></label>
            @foreach (['title', 'assignee_id', 'due'] as $k)@error($k)<p class="sl-note bad" role="alert">{{ $message }}</p>@enderror @endforeach
            <details class="wide"><summary>نصُّ المهمّة</summary><p class="body">{!! nl2br(e($d['body'])) !!}</p><p class="sub">{{ $fuAbout ?? 'بلا مبالغ ولا أسماءِ عملاء، لأن المسؤول قد لا يملك رؤيتَها.' }}</p></details>
            <button class="btn p">{{ $p ? 'اعتمد وأنشئ المهمّة' : 'أنشئ المهمّة' }}</button>
        </form>
        @if ($p)
        <details class="sl-no"><summary class="btn ghost">ارفض الاقتراح</summary>
            <form method="POST" action="{{ $reject }}">@csrf<input type="hidden" name="company" value="{{ $company }}">@isset($fuWhat)<input type="hidden" name="what" value="{{ $fuWhat }}">@endisset
                <label>سبب الرفض <input class="inp" name="reason" maxlength="290" required value="{{ old('reason') }}"></label><button class="btn">أكّد الرفض</button></form></details>
        @error('reason')<p class="sl-note bad" role="alert">{{ $message }}</p>@enderror
        @endif
    @endif
</section>
@endif
