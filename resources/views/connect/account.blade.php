@extends('layouts.app')
@section('title', $p['account']->name.' · الموصلات')
@section('content')
@php
    use App\Support\Connect\Said;
    use App\Support\Connect\Shown\Clock;
    use App\Support\Platform\Counted;
    $a = $p['account'];
    $may = array_fill_keys($p['may'], true);
    $now = $p['now'];
    $does = $p['health'];
    $door = static fn (string $its): string => route("connect.account.{$its}", $a->id);
    $isRead = in_array($a->state, ['active', 'paused', 'needs_authority'], true) && $does !== null;
@endphp
<div class="lx-head" style="--mh:var(--petrol)">
    <span class="lx-ico" aria-hidden="true">🔌</span><div><h2>{{ $a->name }}</h2><p>{{ $p['provider'] }}، {{ $p['company'] }}</p></div>
    <span class="bdg {{ $p['tone'] }}">{{ $p['state'] }}</span>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('connect.index') }}">كل الموصلات</a>
</div>
<div class="wq-case">
@php $isNext = $isRead && $does->next !== null && $does->next !== 'wait'; @endphp
@if ($p['state_why'] && ! $isNext)<p class="wq-say bad">{{ $p['state_why'] }}</p>@endif
@if ($p['retired'])<p class="wq-say wn">{{ $p['retired']['why'] ?? 'لم يعد هذا الموصل مدعوماً.' }} @if ($p['retired']['to'])<a href="{{ route('connect.provider', $p['retired']['to']) }}">افتح الموصل الذي يحل محله</a>@endif</p>@endif

@if ($isNext && $p['may_manage'])<div class="wq-next"><p>{{ $p['state_why'] ?? Said::why($does->why) }} {{ Said::of('next', $does->next) }}</p></div>
@elseif ($isNext)<p class="wq-say wn">{{ $p['state_why'] ?? Said::why($does->why) }} الخطوة التالية على من يدير الموصلات في {{ $p['company'] }}.</p>@endif

@if ($now !== null || ! in_array($a->state, ['active', 'paused', 'disconnected', 'retired'], true))
<div class="tc-pair" id="steps">
    <section class="tc-form" aria-labelledby="h-steps"><h3 id="h-steps">الطريق إلى أن يُقرأ</h3>
        <ol class="wq-way">@foreach ($p['steps'] as $key => $step)
            <li @class(['done' => $step['state'] === 'done', 'now' => in_array($step['state'], ['now', 'waits'], true)]) @if ($key === $now) aria-current="step" @endif><b>{{ $step['title'] }}@if ($step['state'] === 'waits') <span class="bdg wn">ينتظر شخصاً ثانياً</span>@endif</b><small>{{ $step['says'] }}</small></li>
        @endforeach</ol></section>
    <section class="tc-form" id="now" aria-labelledby="h-now">
        <h3 id="h-now">{{ $now === null ? 'لا خطوة عليك الآن' : $p['steps'][$now]['title'] }}</h3>
        @if (! $p['may_manage'])<p class="tc-none">يكمل الربط من يدير الموصلات في {{ $p['company'] }}.</p>
        @elseif ($now === 'described')@include('connect._change')
        @elseif ($now === 'server')
            @foreach ($p['unasked'] as $host)
            <form method="POST" action="{{ route('connect.host.ask') }}">@csrf<input type="hidden" name="company" value="{{ $a->company_id }}"><input type="hidden" name="host" value="{{ $host }}">
                <p class="sub">لم يُسمح بالخادم <bdi dir="ltr">{{ $host }}</bdi>. اطلبه من جديد، أو غيّر العنوان في إعدادات الحساب.</p>
                <label>لماذا يُسمح به <input class="inp" name="why" required maxlength="300"></label><button class="btn p">اطلب السماح</button></form>
            @endforeach
        @elseif ($now === 'right')@include('connect._right')
        @elseif ($now === 'looked')
            <p class="sub">يُسأل المزود الآن عما في الحساب وعن مدى الصلاحية حيث يقوله. إن كانت تستطيع أكثر من القراءة أُوقف الحساب.</p>
            <form method="POST" action="{{ $door('look') }}">@csrf<button class="btn p">انظر ما في الحساب</button></form>
        @elseif ($now === 'whose')
            <p class="sub">كل مصدر لشركة واحدة، وهي من يرى ما قيل عنه. ولا يُقرأ منه شيء قبل ذلك.</p>
            @foreach (array_filter($p['sources'], static fn ($s) => $s['may_give'] && (! $s['is_given'] || $s['held_back'])) as $s)
            <div class="sq"><h3>{{ $s['source']->name }} <small>{{ $s['kind'] }}</small></h3>@if ($s['held_back'])<p class="wq-say wn">{{ $s['held_back'] }}</p>@endif
                @include('connect._give', ['s' => $s['source'], 'to' => (string) $a->company_id])</div>
            @endforeach
        @elseif ($now === 'tried')@include('connect._try')
        @elseif ($now === 'chosen')
            <p class="sub">يُختار ما يُقرأ من كل مصدر في صفحته.</p>
            @foreach (array_filter($p['sources'], static fn ($s) => $s['is_given'] && $s['is_seen']) as $s)<p class="sq"><b>{{ $s['source']->name }}</b> <a class="btn p sm" href="{{ route('connect.source', $s['source']->id) }}#streams">اختر ما يُقرأ</a></p>@endforeach
        @elseif ($now === 'on')
            <p class="sub">تبدأ القراءة خلال دقيقة، ثم تعود وحدها في مواعيدها. ولا يتغير شيء عند المزود.</p>
            <form method="POST" action="{{ $door('act') }}">@csrf<input type="hidden" name="seen" value="{{ $a->lock_version }}"><button class="btn p" name="do" value="activate">شغّل القراءة</button></form>
        @else<p class="tc-none">ينتظر الحساب غيرك. يمكنك العودة إليه من صفحة الموصلات في أي وقت.</p>@endif
    </section>
</div>
@endif

@if ($isRead)
@php $e = $does->evidence; @endphp
<section class="sl-src" id="health" aria-labelledby="h-health"><h3 id="h-health">كيف يُقرأ <span class="bdg {{ \App\Support\Connect\Shown\Tone::ofHealth($does->state) }}">{{ $p['said']['state'] }}</span></h3><dl>
    @if ($p['said']['why'])<div><dt>لماذا</dt><dd>{{ $p['said']['why'] }}</dd></div>@endif
    <div><dt>آخر جواب</dt><dd>{{ Clock::at($e['answered_at']) }}@if ($e['failing_since'])<small> ويتعثر منذ {{ Clock::at($e['failing_since']) }}</small>@endif</dd></div>
    <div><dt>آخر قراءة مكتملة</dt><dd>{{ Clock::at($e['whole_at'], 'لم تكتمل قراءة بعد') }}</dd></div>
    @if ($e['resting_until'])<div><dt>يُترك ليستريح</dt><dd>حتى {{ Clock::at($e['resting_until']) }}</dd></div>@endif
    <div><dt>أنواع تُقرأ</dt><dd>{{ $e['streams'] ? Counted::of($e['streams'], 'kind').'، السليم '.number_format($e['well']) : 'لم يُختر شيء بعد' }}</dd></div>
    @if ($e['asked_today'] !== null)<div><dt>أسئلة اليوم</dt><dd>{{ number_format($e['asked_today']) }}@if ($e['a_day']) من {{ number_format($e['a_day']) }}@endif</dd></div>@endif
</dl></section>
@endif

@if ($p['sources'])
<section class="tc-form" id="sources" aria-labelledby="h-sources"><h3 id="h-sources">ما في الحساب ولمن هو</h3>
    @foreach ($p['sources'] as $s)
    <div class="sq"><div class="tc-spec">
        <div><h3>@if ($s['is_given'] && $s['is_seen'])<a href="{{ route('connect.source', $s['source']->id) }}">{{ $s['source']->name }}</a>@else{{ $s['source']->name }}@endif</h3><span>{{ $s['kind'] }}</span></div>
        <dl><div><dt>لمن</dt><dd>{{ $s['company'] ?? 'لم يُسنَد بعد' }}</dd></div>
            <div><dt>عملته</dt><dd>{{ $s['source']->currency ? \App\Support\Money\CurrencyCode::label(trim($s['source']->currency)) : 'لم تُذكر' }}</dd></div>
            <div><dt>منطقته الزمنية</dt><dd>@if ($s['source']->zone)<bdi dir="ltr">{{ $s['source']->zone }}</bdi>@else لم تُذكر @endif</dd></div></dl></div>
        @if ($s['held_back'])<p class="wq-say wn">{{ $s['held_back'] }}</p>@endif
        @if ($s['may_give'] && $now !== 'whose')<details class="wq-more" @if (old('of') === (string) $s['source']->id) open @endif><summary>{{ $s['is_given'] ? 'أسنده من جديد' : 'أسنده إلى شركة' }}</summary>@include('connect._give', ['s' => $s['source'], 'to' => (string) $a->company_id])</details>@endif
    </div>
    @endforeach
    @if (isset($may['look']) && $now !== 'looked')<div class="sq"><form method="POST" action="{{ $door('look') }}">@csrf<button class="btn ghost sm">ابحث من جديد عما في الحساب</button></form></div>@endif
</section>
@endif

@if ($p['aside'])
<section class="tc-form" id="aside" aria-labelledby="h-aside"><h3 id="h-aside">ما لم يُدخل ولماذا</h3>
    <ul class="wf-runs">@foreach ($p['aside'] as $one)<li><b>{{ Counted::of($one['count'], 'row') }}</b><span>{{ $one['why'] }}<small>{{ $one['dataset'] }}، {{ $one['name'] }}</small></span><a class="btn ghost xs" href="{{ route('connect.source', $one['source']) }}#refused">انظر فيها</a></li>@endforeach</ul>
</section>
@endif

@if ($p['asks'] && $a->state !== 'draft' && $now !== 'right')
<section class="tc-form" id="right" aria-labelledby="h-right"><h3 id="h-right">صلاحية القراءة <small>يُقال إنها موجودة ومتى تنتهي، ولا تُعرض</small></h3>
    @if ($p['beyond'])
    <p class="wq-say bad">الصلاحية تبلغ أبعد مما وُوفق عليه: <bdi dir="ltr">{{ implode(', ', $p['beyond']) }}</bdi>. وافق عليها إن كانت مقصودة، أو ضيّقها لدى المزود ثم امنحها من جديد.</p>
    @if (isset($may['allow']))<form method="POST" action="{{ $door('act') }}" data-confirm="توافق على هذا المدى باسمك">@csrf<input type="hidden" name="seen" value="{{ $a->lock_version }}">@foreach ($p['beyond'] as $right)<input type="hidden" name="rights[]" value="{{ $right }}">@endforeach<button class="btn" name="do" value="allow">أوافق على هذا المدى</button></form>@endif
    @endif
    @foreach ($p['secrets'] as $s)
    <div class="sq"><div class="tc-spec"><div><h3>{{ $s['name'] }}</h3><span class="bdg {{ $s['is_over'] ? 'bad' : ($s['ends_soon'] ? 'wn' : ($s['is_there'] ? 'ok' : '')) }}">{{ $s['is_over'] ? 'انتهى' : ($s['ends_soon'] ? 'ينتهي قريباً' : ($s['is_there'] ? 'محفوظ' : ($s['is_optional'] ? 'لم يُعطَ، وهو اختياري' : 'ليس هنا'))) }}</span></div>
        @if ($s['is_there'])<dl><div><dt>أعطاه</dt><dd>{{ $s['by'] ?? 'غير معروف' }}</dd></div><div><dt>منذ</dt><dd>{{ Clock::at($s['since']) }}</dd></div><div><dt>ينتهي</dt><dd>{{ Clock::on($s['until'], 'لم يُذكر') }}</dd></div></dl>@endif</div>
        @if ($s['scopes'])<p class="sl-notes">يقول المزود إنها تبلغ: <bdi dir="ltr">{{ implode(', ', $s['scopes']) }}</bdi></p>@endif</div>
    @endforeach
    @if (isset($may['give_right']) || isset($may['consent']))<details class="wq-more" @if (collect($errors->keys())->contains(static fn ($k) => str_starts_with($k, 'secrets.'))) open @endif><summary>{{ $a->state === 'needs_authority' ? 'جدّد الصلاحية' : 'استبدل الصلاحية' }}</summary>@include('connect._right')</details>@endif
    @if (isset($may['take_back_right']))<div class="sq"><form method="POST" action="{{ $door('right.end') }}" data-confirm="تقف القراءة حتى تُمنح من جديد">@csrf<button class="btn ghost sm danger">اسحب الصلاحية من هنا</button></form></div>@endif
</section>
@endif

@if ($p['gaps'] || $p['untold'])
<section class="sl-src" aria-labelledby="h-gaps"><h3 id="h-gaps">ما لا يقوله المزود</h3>
    @if ($p['gaps'])<ul class="sl-notes">@foreach ($p['gaps'] as $gap)<li>{{ $gap }}</li>@endforeach</ul>@endif
    <p class="tc-none">يبقى مجهولاً في الأرقام ولا يُحسب صفراً.</p>
    @if ($p['untold'])<details class="wq-more"><summary>حقول تبقى مجهولة</summary><dl>@foreach ($p['untold'] as $dataset => $fields)<div><dt>{{ $dataset }}</dt><dd>{{ implode('، ', $fields) }}</dd></div>@endforeach</dl></details>@endif</section>
@endif

@if ($a->state !== 'draft')
<section class="sl-src" id="proof" aria-labelledby="h-proof"><h3 id="h-proof">من أكد أن ما يُقرأ صحيح</h3>
    @if ($p['proofs'])<dl>@foreach ($p['proofs'] as $one)<div><dt>{{ $one['dataset'] }}</dt><dd>{{ $one['by'] ?? 'غير معروف' }}، {{ Clock::at($one['at']) }}<small> {{ $one['kind'] }}، {{ Counted::of((int) $one['rows'], 'row') }}@unless ($one['is_of_this']). كان ذلك بنسخة سابقة من الموصل@endunless</small></dd></div>@endforeach</dl>
    @else<p class="tc-none">لم يؤكد أحد شيئاً بعد.@if (isset($may['test'])) اقرأ صفحة وقارنها بما عند المزود ثم أكدها.@endif</p>@endif
    @if ($p['tested'])<p class="sl-note">آخر صفحة جُرّبت: {{ $p['tested']['dataset'] }}، {{ Counted::of($p['tested']['rows'], 'row') }}، {{ Clock::at($p['tested']['at']) }}. لا تُحفظ الصفحة، فاطلب غيرها لتراها.</p>@endif
    @if (isset($may['test']) && $now !== 'tried')<details class="wq-more"><summary>اقرأ صفحة واحدة</summary>@include('connect._try')</details>@endif
</section>
@endif

@if ($p['budget'])@include('connect._budget', ['b' => $p['budget']])@endif

@if ($p['storages'])
<section class="tc-form" id="storages" aria-labelledby="h-storages"><h3 id="h-storages">مخازن التقارير <small>أماكن وضع فيها المزود تقاريره ولا تذكرها وثائقه. لا يُجلب منها شيء قبل موافقتك</small></h3>
    @foreach ($p['storages'] as $one)
    <div class="sq"><div class="tc-spec"><div><b><bdi dir="ltr">{{ $one['host'] }}</bdi></b><span class="bdg {{ ['asked' => 'wn', 'approved' => 'ok'][$one['state']] ?? '' }}">{{ $one['said'] }}</span></div><dl><div><dt>ظهر في</dt><dd>{{ Clock::at($one['seen_at']) }}</dd></div><div><dt>قرّره</dt><dd>{{ $one['by'] ?? 'لا أحد بعد' }}</dd></div></dl></div>
        @if (! $a->isOver())<div class="wq-do">
            @if ($one['state'] !== 'approved')<form method="POST" action="{{ $door('storage') }}" data-confirm="تُجلب تقارير الحساب منه">@csrf<input type="hidden" name="storage" value="{{ $one['id'] }}"><input type="hidden" name="host" value="{{ $one['host'] }}"><button class="btn p sm" name="do" value="approve">اسمح به</button></form>@endif
            @if (in_array($one['state'], ['asked', 'approved'], true))<form method="POST" action="{{ $door('storage') }}">@csrf<input type="hidden" name="storage" value="{{ $one['id'] }}"><input type="hidden" name="host" value="{{ $one['host'] }}"><button class="btn ghost sm" name="do" value="refuse">{{ $one['state'] === 'approved' ? 'اسحب السماح' : 'ارفضه' }}</button></form>@endif
        </div>@endif</div>
    @endforeach
</section>
@endif

@if ($p['hosts'])
<section class="tc-form" id="hosts" aria-labelledby="h-hosts"><h3 id="h-hosts">خادم الحساب <small>كتبه شخص باليد، فلا يُرسل إليه شيء قبل أن يعتمده غيره</small></h3>
    @foreach ($p['hosts'] as $h)@include('connect._host')@endforeach
</section>
@endif

<section class="tc-form" aria-labelledby="h-changes"><h3 id="h-changes">ما تغيّر في الحساب</h3>
    <ul class="wf-runs">@foreach (array_slice($p['changes'], 0, 5) as $one)@include('connect._line')@endforeach</ul>
    @if (count($p['changes']) > 5)<details class="wq-more"><summary>وما قبلها</summary><ul class="wf-runs">@foreach (array_slice($p['changes'], 5) as $one)@include('connect._line')@endforeach</ul></details>@endif
</section>

@if (array_intersect_key($may, ['change' => 1, 'pause' => 1, 'resume' => 1, 'disconnect' => 1, 'retire' => 1]))
<section class="ai-form" id="manage" aria-labelledby="h-manage"><h3 id="h-manage">إدارة الحساب</h3>
    @if (isset($may['change']) && $now !== 'described')
    <details class="wq-more" @if (collect($errors->keys())->contains(static fn ($k) => str_starts_with($k, 'settings.'))) open @endif><summary>غيّر الاسم أو الإعدادات</summary>@include('connect._change')</details>
    @endif
    @if (isset($may['resume']))<form method="POST" action="{{ $door('act') }}">@csrf<input type="hidden" name="seen" value="{{ $a->lock_version }}"><button class="btn p" name="do" value="resume">استأنف القراءة</button></form>@endif
    @if (isset($may['pause']))
    <details class="wq-more"><summary>أوقفه مؤقتاً</summary><form method="POST" action="{{ $door('act') }}" class="wq-invite">@csrf<input type="hidden" name="seen" value="{{ $a->lock_version }}">
        <label>السبب <input class="inp" name="why" required maxlength="300"></label><button class="btn" name="do" value="pause">أوقفه مؤقتاً</button></form><p class="wq-nil">ما قُرئ يبقى، ويستمر من حيث توقف حين تستأنفه.</p></details>
    @endif
    @if (isset($may['disconnect']))
    <details class="wq-more"><summary>افصله نهائياً</summary><form method="POST" action="{{ $door('act') }}" class="wq-invite" data-confirm="لا يعود هذا الحساب بعد الفصل">@csrf<input type="hidden" name="seen" value="{{ $a->lock_version }}">
        <label>السبب <input class="inp" name="why" required maxlength="300"></label><button class="btn danger" name="do" value="disconnect">افصل الحساب</button></form>
        <p class="wq-nil">تُمحى الصلاحية من هنا وتبقى الأرقام التي قُرئت. أما لدى {{ $p['provider'] }} فتبقى حتى يلغيها شخص هناك.@if ($p['asks']['how'] ?? null) وقد مُنحت هكذا: {{ $p['asks']['how'] }}@endif</p></details>
    @endif
    @if (isset($may['retire']))
    <details class="wq-more"><summary>أنهِه مع موصله</summary><form method="POST" action="{{ $door('act') }}" class="wq-invite" data-confirm="لا يعود هذا الحساب بعد ذلك">@csrf<input type="hidden" name="seen" value="{{ $a->lock_version }}">
        <button class="btn danger" name="do" value="retire">أنهِ الحساب</button></form></details>
    @endif
</section>
@endif
</div>
@endsection
