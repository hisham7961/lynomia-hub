{{-- من قرأ هذا السجل: لوحدةٍ تُسجَّل قراءتُها ولمن له صلاحيةُ سجل التدقيق. الحكمُ في RecordReads::of — يتوقع: $reads --}}
@if ($reads)
    <div class="card" id="reads">
        <h3 class="cardtitle">من قرأ هذا السجل</h3>
        <p class="sub">{{ $reads['until'] ? 'سُجّلت القراءة من' : 'تُسجَّل القراءة منذ' }} <bdi class="ltr">{{ substr($reads['since'], 0, 10) }}</bdi>@if ($reads['until']) إلى <bdi class="ltr">{{ substr($reads['until'], 0, 10) }}</bdi>@endif، ويبقى القيدُ {{ \App\Support\Platform\Counted::of($reads['keep_days'], 'day') }}.</p>
        @forelse ($reads['rows'] as $r)
            <div class="vrow"><div>
                <b>{{ $r['name'] }}</b>
                <div class="sub">{{ implode('، ', $r['doors']) }} · <bdi class="ltr" style="white-space:nowrap">{{ substr($r['at'], 0, 16) }}</bdi></div>
                @if ($r['fields'])<details class="sub"><summary>{{ \App\Support\Platform\Counted::of(count($r['fields']), 'field') }}</summary>{{ implode('، ', $r['fields']) }}</details>@endif
            </div></div>
        @empty
            <p class="sub">لم تُسجَّل له قراءةٌ قبل قراءتك هذه.</p>
        @endforelse
        @if ($reads['more'])<p class="sub">المعروضُ أحدثُ {{ count($reads['rows']) }} قيداً.</p>@endif
        <p class="sub">ولا يُسجَّل {{ \App\Support\Access\RecordReads::GAPS }}.</p>
    </div>
@endif
