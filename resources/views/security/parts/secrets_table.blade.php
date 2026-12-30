{{-- (WP-4.5) أعمارُ الأسرار — يتوقع: $rows (مُرقَّماً، وفي كل صفٍّ usage/rotatedRef/stale) و$staleDays.
     **لا قيمةَ ولا بصمة**: المتحكّمُ لا يقرأ secret_cipher من القاعدة أصلاً،
     والاستعمالُ من قيود «عرض حساس» في التدقيق (audits module/record_id). --}}
@include('security.parts.sortbar', ['cols' => ['title' => 'السرّ', 'type' => 'النوع'], 'default' => ''])
<ul class="se-ages">
    @forelse ($rows as $sec)
        @php $age = (int) abs(\Illuminate\Support\Carbon::parse($sec->rotatedRef)->diffInDays(now())); @endphp
        <li class="{{ $sec->stale ? 'wn' : 'ok' }}">
            <div class="se-id"><a href="{{ route('m.show', ['vault', $sec->id]) }}">{{ \Illuminate\Support\Str::limit($sec->title, 40) }}</a>@if ($sec->archived)<em>مؤرشف</em>@endif
                <span>{{ $sec->type ?: '—' }}، أنشأه {{ $sec->uname ?? '—' }}</span></div>
            {{-- العلامةُ عند منتصف المسار هي العتبة: ما تجاوزها بائت --}}
            <div class="se-age" title="من آخر تدويرٍ فعليّ — أو من الإنشاء لمن لم يُدوَّر"><i aria-hidden="true"><s style="width:{{ min(100, round($age / max(1, 2 * ($staleDays ?? 90)) * 100)) }}%"></s></i>
                <b>{{ \Illuminate\Support\Carbon::parse($sec->rotatedRef)->diffForHumans(null, true) }}</b>
                <span>{{ $sec->stale ? 'بائت' : 'سليم' }}</span></div>
            <p class="se-when">@if ($sec->rotated_at)دُوِّر {{ \Illuminate\Support\Carbon::parse($sec->rotated_at)->diffForHumans() }}@else<span title="أُنشئ قبل عمود الختم أو لم تتغيّر قيمتُه منذ الإنشاء">لم يُدوَّر قط</span>@endif<br>{{ $sec->usage }} كشفة</p>
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => 'لا أسرار في الخزنة بعد'])</li>
    @endforelse
</ul>
