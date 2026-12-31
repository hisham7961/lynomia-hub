@if ($rows->isEmpty())
    @include('partials.empty', ['text' => 'لم يقرّر أحد شيئاً هنا بعد.'])
@else
@foreach ($rows as $x)
<article class="rv-ask {{ $x['is_undone'] ? 'past' : '' }}" aria-label="{{ $x['act_label'] }}">
    <header><h3>{{ $x['act_label'] }}</h3><span class="bdg">{{ $x['kind_label'] }}</span>@if ($x['is_undone'])<span class="bdg wn">رُجع عنه</span>@endif
        <small>{{ $x['by'] }}، <bdi dir="ltr">{{ $x['at']->format('Y-m-d H:i') }}</bdi></small></header>
    <p class="why">{{ $x['why'] }}</p>
    <div class="rv-parts">@foreach ([...$x['parts'], ...$x['with']] as $p)<div>@include('sourcereview._part')</div>@endforeach</div>
    @if ($x['may_undo'])
    <details class="rv-more"><summary class="btn ghost sm">ارجع عن هذا القرار</summary>
        <form method="POST" action="{{ route('sourcereview.undo') }}" class="rv-do">@csrf
            <input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="change" value="{{ $x['id'] }}"><input type="hidden" name="lock" value="{{ $x['lock'] }}">
            <label>السبب، ويبقى مع القرار <input class="inp" name="why" maxlength="500" required></label><button class="btn">ارجع عنه</button>
        </form></details>
    @endif
</article>
@endforeach
@include('partials.pagination', ['paginator' => $rows])
@endif
