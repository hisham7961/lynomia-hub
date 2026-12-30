{{-- رسائلُ المصدر: عنوانُها وحالُه، وما رُدّ عند بابه، وما صار من آخرها. المتغيّرات: $m، $s، $door --}}
@php
    use App\Support\Connect\Shown\Clock;
    use App\Support\Connect\Shown\MessagesPart;
    use App\Support\Platform\Counted;
    $d = $m['door'];
    $may = array_fill_keys($d['may'] ?? [], true);
@endphp
<section class="tc-form" id="messages" aria-labelledby="h-messages"><h3 id="h-messages">رسائل المزود @if ($d)<span class="bdg {{ $d['tone'] }}">{{ $d['state'] }}</span>@endif <small>يخبر بما تغيّر عنده، فيُقرأ خلال دقيقة دون انتظار موعده</small></h3>
@if (! $d)
    <p class="sub">{{ $m['may_make'] ? 'يستطيع هذا المصدر أن يرسل رسالة عند كل جديد في: '.implode('، ', $m['tells']).'. أنشئ له عنواناً ثم أضفه عند المزود.' : 'لا عنوان لرسائل هذا المصدر. القراءة في مواعيدها تجد كل جديد.' }}</p>
    @if ($m['may_make'])<form method="POST" action="{{ $door('door') }}">@csrf<button class="btn p">أنشئ عنوان الرسائل</button></form>@endif
@else
    @if ($d['quiet'])<p class="wq-say wn">ظهر جديد في {{ $d['quiet']['dataset'] }} في موعد القراءة ولم تصل عنه رسالة منذ {{ Clock::at($d['quiet']['since']) }}. تأكد أن العنوان ما زال مضافاً عند المزود.</p>@endif
    <div class="sq"><div class="tc-spec"><div><h3>آخر رسالة</h3><b>{{ Clock::at($d['last_at'], 'لم تصل رسالة بعد') }}</b>@if ($m['waiting'])<span>تنتظر الآن: {{ Counted::of($m['waiting'], 'message') }}</span>@endif</div>
        <dl><div><dt>العنوان</dt><dd>ينتهي بـ <bdi dir="ltr">{{ $d['ends_with'] }}</bdi><small>@if ($d['made_by'])أنشأه {{ $d['made_by'] }}، @endif{{ Clock::at($d['made_at']) }}</small></dd></div>
            <div><dt>السر</dt><dd>{{ $d['secret_at'] ? 'محفوظ مشفراً' : 'لم يُدخل بعد' }}@if ($d['secret_at'])<small>{{ Clock::at($d['secret_at']) }}@if ($d['before_until'])، والسابق مقبول حتى {{ Clock::at($d['before_until']) }}@endif</small>@endif</dd></div>
            <div><dt>عمّا يخبر</dt><dd>{{ $m['tells'] ? implode('، ', $m['tells']) : 'لم يعد الموصل يقرأ رسائله' }}</dd></div></dl></div>
    @if ($d['refused'])<ul class="sl-notes">@foreach ($d['refused'] as $one)
        <li>رُدّت عند الباب {{ Counted::of($one['times'], 'time') }} في آخر {{ Counted::of(MessagesPart::REFUSED_DAYS, 'day') }}: {{ $one['why'] }} @if ($one['off_by'])آخرها يبعد {{ $one['off_by'] }}. @endif<small>آخر مرة {{ Clock::at($one['last_at']) }}</small></li>
    @endforeach</ul>@endif
    @if ($may)<div class="wq-do">
        @if (isset($may['secret']))<details class="wq-more" @if ($d['code'] === 'waits') open @endif><summary>{{ $d['code'] === 'waits' ? 'أدخل سر المزود' : 'غيّر السر' }}</summary>@if ($m['how'])<p class="wq-nil">{{ $m['how'] }}</p>@endif
            @include('connect._secret', ['isOurs' => $m['is_ours']])</details>@endif
        <form method="POST" action="{{ $door('door.act') }}">@csrf<input type="hidden" name="door" value="{{ $d['id'] }}"><input type="hidden" name="seen" value="{{ $d['seen'] }}">
            @if (isset($may['pause']))<button class="btn ghost sm" name="do" value="pause">أوقف الرسائل مؤقتاً</button>@endif
            @if (isset($may['open']))<button class="btn p sm" name="do" value="open">استقبل الرسائل من جديد</button>@endif</form>
        <form method="POST" action="{{ $door('door.act') }}" data-confirm="يُغلق العنوان نهائياً ولا تُقبل منه رسالة">@csrf<input type="hidden" name="door" value="{{ $d['id'] }}"><input type="hidden" name="seen" value="{{ $d['seen'] }}"><button class="btn ghost sm danger" name="do" value="close">أغلق العنوان</button></form>
    </div>@endif
    </div>
@endif
@if ($m['last'])
    <ul class="wf-runs">@foreach ($m['last'] as $one)
        <li><span>{{ Clock::at($one['at']) }}<small><bdi dir="ltr">{{ $one['kind'] }}</bdi>@if ($one['times'] > 1)، وصلت {{ Counted::of($one['times'], 'time') }}@endif</small></span>
            <span>@if ($one['dataset'])<b>{{ $one['dataset'] }}</b> @endif @if ($one['key'])<bdi dir="ltr">{{ $one['key'] }}</bdi> @endif<span class="bdg {{ $one['tone'] }}">{{ $one['state'] }}</span>
                @if ($one['came'])<small>{{ implode('، ', $one['came']) }}</small>@endif
                @if ($one['why'])<small>{{ $one['why'] }}</small>@endif
                @if ($one['due_at'])<small>يُنظر فيها {{ Clock::at($one['due_at']) }}</small>@endif
                @if ($one['again_by'])<small>أعادها {{ $one['again_by'] }}</small>@endif</span>
            @if ($one['may_again'])<form method="POST" action="{{ route('connect.source.message.again', [$s->id, $one['id']]) }}" class="wq-invite">@csrf<label>السبب <input class="inp" name="why" maxlength="300" required></label><button class="btn ghost xs">أعد العمل بها</button></form>@endif</li>
    @endforeach</ul>
@endif
</section>
