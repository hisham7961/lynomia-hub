{{-- خريطةُ الانكشاف: من يطاله اختراقُ حسابٍ واحد — قطرُ الدائرة درجتُه، والعواملُ تفسّرها --}}
<section class="se-sec">
    <header><h3>لو سُرق حسابٌ واحد، ماذا يطال؟</h3>
        <p><b class="{{ $exposureSummary['high'] ? 'bad' : '' }}">{{ $exposureSummary['exposed'] }}</b> حسابٌ منكشف، <b>{{ $exposureSummary['owners'] }}</b> مالك، <b class="{{ $exposureSummary['no2fa'] ? 'bad' : '' }}">{{ $exposureSummary['no2fa'] }}</b> بلا تحقّقٍ ثنائي، <b>{{ $exposureSummary['live'] }}</b> حيٌّ الآن</p></header>
    @if (empty($exposure))
        <p class="se-calm">لا حساباتٍ عالية الامتياز خارج المالك — انكشافٌ ضيّق.</p>
    @else
        <ul class="se-blast">
            @foreach ($exposure as $x)
                <li class="{{ $x['band'] }}" style="--s:{{ min(100, max(18, (int) $x['score'])) }}">
                    <span class="se-ring"><b>{{ $x['score'] }}</b><span class="vh"> درجة الانكشاف</span></span>
                    <div><b>{{ $x['name'] }}</b>@if ($x['is_owner'])<em>مالك</em>@endif @if (! $x['twofa'])<em class="wn" title="بلا تحقّقٍ بخطوتين">بلا 2FA</em>@endif @if ($x['locked'])<em>مقفل</em>@endif
                        <bdi class="mono ltr">{{ $x['email'] }}</bdi>
                        <p>{{ $x['role'] }}، {{ $x['scope_label'] }}. حيّ على {{ $x['live'] }} من {{ $x['devices'] }} جهاز</p>
                        @if ($x['flag_labels'])<p class="se-fl">{{ implode('، ', $x['flag_labels']) }}</p>@endif
                        <details><summary>لماذا هذه الدرجة</summary><p>{{ implode(' · ', $x['factors']) }}</p></details></div>
                </li>
            @endforeach
        </ul>
    @endif
</section>
