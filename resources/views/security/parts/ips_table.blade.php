{{-- (WP-4.4) سجلُّ بوابة العناوين — يتوقع: $rows (مُرقَّماً)، $ipMasked، $isOwner.
     العنوانُ لغير المالك مطموسٌ (critic #9) وبلا رابطِ تفصيلٍ يحمل العنوانَ نفسَه.
     وفاصلُ التعادل في الفرز العنوانُ الفريد — ترتيبٌ حتميّ. --}}
@include('security.parts.sortbar', ['cols' => ['last' => 'آخر ظهور', 'success' => 'دخول ناجح', 'fails' => 'دخول فاشل', 'denials' => 'مرفوض'], 'default' => 'last'])
<ul class="se-gate">
    @forelse ($rows as $ipr)
        <li class="{{ $ipr->label['tone'] }}">
            <div class="se-ip">@if ($ipMasked)<b>‹عنوان محجوب›</b>@else<a href="{{ route('security.ip', $ipr->ip) }}"><bdi class="mono ltr">{{ $ipr->ip }}</bdi></a>@endif
                <span>{{ $ipr->label['label'] }}</span></div>
            <div class="se-flow"><i aria-hidden="true"><s class="ok" style="flex:{{ (int) $ipr->success }}"></s><s class="wn" style="flex:{{ (int) $ipr->fails }}"></s><s class="bad" style="flex:{{ (int) $ipr->denials }}"></s></i>
                <p><span class="ok"><b>{{ (int) $ipr->success }}</b> دخل</span><span class="wn"><b>{{ (int) $ipr->fails }}</b> فشل@if ((int) $ipr->fail_targets) على {{ (int) $ipr->fail_targets }} حساباً@endif</span><span class="bad"><b>{{ (int) $ipr->denials }}</b> رُدّ</span></p></div>
            <p class="se-when">@if ((int) $ipr->users){{ (int) $ipr->users }} مستخدم<br>@endif آخر ظهور {{ $ipr->last_seen ? \Illuminate\Support\Carbon::parse($ipr->last_seen)->diffForHumans() : '—' }}<br><small>أول ظهور {{ $ipr->first_seen ? \Illuminate\Support\Carbon::parse($ipr->first_seen)->diffForHumans() : '—' }} تقريباً</small></p>
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => 'لا أثرَ لعناوينَ في هذا المدى — جرّب مدىً أوسع'])</li>
    @endforelse
</ul>
