@use('App\Support\Platform\Modules\FieldMask')
{{-- الإقرار الموثَّق على السجل — يتوقع: $module $row. لا يظهر لوحدةٍ غير مسجَّلة.
     ومن يُطلَب إقرارُه مقروءٌ من حقلٍ في السجل (حائز، قائد، حاضرون): من حُجب عنه الحقلُ يرى إقرارَه هو وحدَه --}}
@php
    $ack = \App\Support\Collaboration\Acks::state($module, $row);
    $ackBlind = $ack && in_array($ack['def']['who']['col'], FieldMask::columns($module), true);
@endphp
@if ($ack && ($ackBlind || $ack['total'] || $ack['extra']))
    @php
        $me = collect($ack['people'])->firstWhere('id', (string) auth()->id());
        if ($ackBlind) $ack = ['people' => $me ? [$me] : [], 'extra' => 0] + $ack;
        $late = $ackBlind ? collect() : collect($ack['people'])->where('acked', false);
    @endphp
    <section class="wq-names solo"><h3>{{ $ack['def']['label'] }}</h3>
        @if ($ackBlind)<p class="wq-count">المطلوبُ إقرارُهم {{ FieldMask::TEXT }}. {{ $ack['def']['why'] }}</p>
        @else<p class="wq-count"><b>{{ $ack['done'] }}/{{ $ack['total'] }}</b> {{ $ack['def']['why'] }}</p>@endif
        {{-- الزرّ لمن طُلب منه هو وحده — والإقرار عن الغير ممنوع في الخادم أيضاً --}}
        @if ($me && ! $me['acked'])
            <form method="POST" action="{{ route('acks.store', [$module, $row->id]) }}" class="wq-swear">
                @csrf
                <label for="ack-note"><b>{{ $ack['def']['verb'] }}</b></label>
                @if ($me['stale'])
                    <div>
                        أقررتَ بالنسخة {{ $me['ver'] }} وقد صار السجل بالنسخة {{ $ack['ver'] }} —
                        النصّ تغيّر بعد إقرارك فيلزم إقرارٌ جديد.
                    </div>
                @endif
                <div class="wq-do">
                    <input class="inp" id="ack-note" name="note" maxlength="1000"
                           placeholder="تحفّظ أو ملاحظة (اختياري) — تُحفظ مع إقرارك">
                    <button class="btn p sm" type="submit">أُقرّ</button>
                </div>
            </form>
        @elseif ($me)
            <p class="wq-say ok">أقررتَ {{ $me['at'] ? \Illuminate\Support\Carbon::parse($me['at'])->diffForHumans() : '' }}@if ($me['note']) — تحفّظك: «{{ $me['note'] }}»@endif</p>
        @endif
        <ul>@foreach ($ack['people'] as $p)<li class="{{ $p['acked'] ? 'ok' : '' }}"><b>{{ $p['name'] }}</b>
            {{-- الدليل: من أقرّ ومتى ومن أي جهاز — كشهادة التوقيع --}}
            <i>@if ($p['acked'])أقرّ <bdi class="mono">{{ \Illuminate\Support\Carbon::parse($p['at'])->format('Y-m-d H:i') }}</bdi>@if ($p['ip'])، <bdi class="mono">{{ $p['ip'] }}</bdi>@endif @if ($p['note'])، «{{ \Illuminate\Support\Str::limit($p['note'], 40) }}»@endif @elseif ($p['stale'])إقرار قديم بنسخةٍ سابقة@else لم يُقرّ@endif</i></li>@endforeach</ul>
        @if ($late->count() && hub_can(auth()->user(), $module, 'e'))
            <form method="POST" action="{{ route('acks.remind', [$module, $row->id]) }}" class="wq-do">
                @csrf<button class="btn ghost sm">ذكّر من لم يُقرّ ({{ $late->count() }})</button>
            </form>
        @endif
        @if ($ack['extra'])<p class="wq-nil">{{ $ack['extra'] }} إقرار محفوظ لأشخاصٍ لم يعودوا في القائمة — الأثر لا يُمحى بتغيير القائمة.</p>@endif
    </section>
@endif
