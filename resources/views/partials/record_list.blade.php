{{--
    بطاقة «السجلات المرتبطة» — الشكل الموحَّد لمخرجات hub_related().

    كانت مُعاد بناؤها في تسعة قوالب بجداول متقاربة لا متطابقة، فكان تغيير الشكل
    يتطلب تسع تعديلات ويُنسى بعضها. المتغيرات:
      $children  مخرجات hub_related()      (مطلوب)
      $ownerId   معرّف السجل الأب — لرابط «عرض الكل» المفلتر (مطلوب)
      $heading   عنوان القسم، أو null لإخفائه
--}}
@php $heading = $heading ?? '🔗 السجلات المرتبطة'; @endphp

@if (count($children))
    @if ($heading)<h3 style="margin:4px 0 10px">{{ $heading }}</h3>@endif
    {{-- جذعٌ واحدٌ هو هذا السجل، وكلُّ وحدةٍ تشير إليه غصنٌ بلونها وعددها --}}
    <div class="rel">
        @foreach ($children as $ch)
            @php $rlk = hub_mod_look($ch['module']); @endphp
            <section style="--mh:{{ $rlk['color'] }}">
                <a class="rel-n" href="{{ route('m.index', [$ch['module'], 'f' => [$ch['field']['key'] => $ownerId]]) }}" title="عرض الكل"><i aria-hidden="true">{{ $rlk['icon'] }}</i><b>{{ number_format($ch['count']) }}</b><span>{{ $ch['label'] }}</span></a>
                <ul>
                    @foreach ($ch['rows'] as $cr)<li><a href="{{ route('m.show', [$ch['module'], $cr->id]) }}">{{ \Illuminate\Support\Str::limit(\App\Support\Platform\Modules\FieldMask::title($ch['module'], $cr) ?: $cr->id, 44) }}</a><time>{{ optional($cr->created_at)->format('m-d') }}</time></li>@endforeach
                    @if ($ch['count'] > count($ch['rows']))<li class="more"><a href="{{ route('m.index', [$ch['module'], 'f' => [$ch['field']['key'] => $ownerId]]) }}">عرض الكل ←</a></li>@endif
                </ul>
            </section>
        @endforeach
    </div>
@endif
