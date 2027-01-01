{{-- من أين يأتي المفتاح، وما الذي يقرؤه، وماذا لو كان أوسع. المتغيّرات: $asks، $isBefore (قبل أن يُربط: يُقال ما يُجهَّز) --}}
<dl>
    @if ($asks['how'])<div><dt>كيف تحصل عليه</dt><dd>{{ $asks['how'] }}</dd></div>@endif
    @if ($isBefore ?? false)<div><dt>جهّز منه</dt><dd>{{ implode('، ', array_map(static fn (array $one): string => $one['name'].($one['is_optional'] ? ' (اختياري)' : ''), array_filter($asks['secrets'], static fn (array $one): bool => ! $one['by_itself']))) ?: 'لا مفتاح له' }}</dd></div>@endif
    @if ($asks['way_back'])<div><dt>عنوان العودة</dt><dd><code dir="ltr">{{ $asks['way_back'] }}</code><small> يُكتب عند المزود كما هو</small></dd></div>@endif
    @if ($asks['reads'])<div><dt>الصلاحيات المطلوبة</dt><dd>@foreach ($asks['reads'] as $right)<code dir="ltr">{{ $right }}</code>@if (! $loop->last)، @endif @endforeach</dd></div>@endif
    <div><dt>أبعد من القراءة</dt><dd>@if ($asks['wide']){{ $asks['wide'] }}@else امنحه القراءة وحدها. @endif @if ($asks['reach_can_be_told']) يُسأل المزود عن مدى الصلاحية، وما يستطيع الكتابة يُرفض.@else المزود لا يقول من هنا إلى أين تبلغ الصلاحية، فراجعها عنده قبل أن تكتبها.@endif</dd></div>
</dl>
