{{-- $p من `EntityPage::panel` --}}
@php
    use App\Models\LegalEntity;
    use App\Support\Law\{Countries, EntityDesk, EntityScope, Gaps};
    use App\Support\Platform\Counted;
    $e = $p['e'];
@endphp
<section class="sl-src" id="law" aria-labelledby="lw-law"><h3 id="lw-law">الكيان القانوني</h3>
@if ($e)
    <p><a href="{{ route('law.entity', $e->id) }}"><b>{{ EntityScope::name(auth()->user(), $e) }}</b></a>، {{ $e->kind === 'planned' ? LegalEntity::KINDS['planned'] : LegalEntity::STATUSES[$e->status] }}{{ in_array('country', $p['hidden'], true) ? '' : '، ' . Countries::name($e->country) }}</p>
    @if ($p['near'])@include('law._near', ['near' => array_slice($p['near'], 0, 3)])@else<p class="wq-nil">لا موعدَ فات ولا يقترب ممّا يظهر لك.</p>@endif
    @if ($p['differences'])<p class="wq-say wn"><b>يختلف عمّا في هذه الصفحة:</b> {{ implode('، ', array_map(fn ($f) => EntityDesk::SAYS[$f], array_keys($p['differences']))) }}. <a href="{{ route('law.entity', $e->id) }}">قارن بينهما</a></p>@endif
    @if ($n = $p['counts']['unknown'] + $p['counts']['short'])<p class="wq-nil">في ملفِّه {{ Counted::of($n, 'thing') }} لا نعرفها أو لا تستقيم. <a href="{{ route('law.entity', $e->id) }}#gaps">ما هي؟</a></p>@endif
@elseif ($p['waiting'])
    <p class="wq-nil">اقتُرح ربطُها بكيانٍ وينتظر من يتحقّق منه.@if ($p['waiting']['reaches']) <a href="{{ route('law.entity', $p['waiting']['id']) }}">افتح الملفّ</a>@endif</p>
@else
    <p class="wq-nil">لم يُكتب الشخصُ القانونيّ خلف هذه الشركة بعد.</p>
    @if ($p['mayStart'])<div class="wq-do"><a class="btn p" href="{{ route('law.create', ['company' => $p['company']]) }}">ابدأ ملفَّ الكيان القانوني</a></div>@endif
@endif
@if ($p['reads'])<p class="wq-nil"><a href="{{ route('law.company', $p['company']) }}">كيف تربح الشركة، وأين تبيع، وما حدودُها</a></p>@endif
</section>
