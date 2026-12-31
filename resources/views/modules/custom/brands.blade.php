@use('App\Support\Platform\Modules\FieldMask')
@php
    $tmNoSt = FieldMask::hidden('brands', 'tmStatus'); $tmNoExp = FieldMask::hidden('brands', 'tmExpiry');
    $tmSt = (string) ($row->tm_status ?? '');
    $tmExp = $row->tm_expiry ? \Illuminate\Support\Carbon::parse($row->tm_expiry) : null;
    $tmDays = $tmExp ? (int) now()->startOfDay()->diffInDays($tmExp->copy()->startOfDay(), false) : null;
    $tmTone = match (true) {
        $tmNoSt => '',
        $tmSt === 'مسجّلة' && $tmDays !== null && $tmDays < 0 => 'bad',
        $tmSt === 'مسجّلة' && $tmDays !== null && $tmDays <= 90 => 'wn',
        $tmSt === 'مسجّلة' => 'ok',
        in_array($tmSt, ['مرفوضة', 'منتهية'], true) => 'bad',
        in_array($tmSt, ['مُودعة (قيد الفحص)', 'منشورة للاعتراض', 'قيد الإعداد'], true) => 'wn',
        default => 'bad',
    };
@endphp
<section class="wq-deed {{ $tmTone }}"><div class="wq-crest" aria-hidden="true">®</div>
    <div><small>الملكية الفكرية</small><h3>{{ $tmNoSt ? 'حالة التسجيل ' . FieldMask::TEXT : ($tmSt ?: 'غير محدَّدة') }}</h3>@if ($row->tm_no)<bdi class="mono">{{ $row->tm_no }}</bdi>@endif
    <dl class="wq-facts">
        @if ($tmExp)<div class="{{ $tmDays < 0 ? 'late' : ($tmDays <= 90 ? 'soon' : '') }}"><dt>{{ $tmDays < 0 ? 'انتهت منذ ' . abs($tmDays) . ' يوماً' : 'التجديد بعد ' . $tmDays . ' يوماً' }}</dt><dd class="mono">{{ $tmExp->toDateString() }}</dd></div>@endif
        @foreach (['الفئات المسجَّلة' => $row->tm_classes, 'البلدان المحمية' => $row->tm_countries, 'جهة التسجيل' => $row->tm_office, 'وكيل الملكية الفكرية' => $row->tm_agent, 'تاريخ الإيداع' => $row->tm_filed_at ? substr((string) $row->tm_filed_at, 0, 10) : null, 'تاريخ التسجيل' => $row->tm_reg_at ? substr((string) $row->tm_reg_at, 0, 10) : null] as $k => $v)@if ($v)<div><dt>{{ $k }}</dt><dd>{{ $v }}</dd></div>@endif @endforeach
    </dl>
    @if (! $tmNoSt && (! $tmSt || $tmSt === 'غير مسجّلة'))
        <div class="wq-say bad">
            <b>علامةٌ غير مسجّلة ملكٌ لمن يسجّلها أولاً.</b> استخدامك لها سنواتٍ لا يمنع غيرك
            من تسجيلها ثم منعك منها. ابدأ بالإيداع، وارفع إيصاله في
            <a href="#dossier">ملف العلامة</a> أدناه.
        </div>
    @elseif ($tmSt === 'مسجّلة' && ! $tmExp && ! $tmNoExp)
        <div class="wq-say wn">
            مسجّلة بلا تاريخ تجديد — والتسجيل يسقط بانقضاء مدته صمتاً. سجّل تاريخ التجديد
            ليصل <a href="{{ route('alerts') }}">رادار «ينتهي قريباً»</a>.
        </div>
    @elseif ($tmDays !== null && $tmDays < 0)
        <div class="wq-say bad">
            مدة التسجيل انتهت منذ {{ abs($tmDays) }} يوماً — الحماية ساقطة حتى التجديد.
        </div>
    @endif

    </div></section>
{{-- أصول العلامة الرقمية: نطاقاتها وحساباتها وتطبيقاتها --}}
@php
    $bAssets = [];
    foreach ([['domain_ids', 'domains', '🌐 النطاقات'], ['social_ids', 'social', '📣 حسابات التواصل'],
              ['app_ids', 'apps', '📱 التطبيقات']] as [$col, $mk, $label]) {
        $ids = array_values(array_filter((array) ($row->{$col} ?? [])));
        if ($ids && hub_can(auth()->user(), $mk, 'v')) {
            $bAssets[] = ['label' => $label, 'module' => $mk, 'items' => hub_ref_labels($mk, $ids)];
        }
    }
@endphp
@if ($bAssets)
<section class="wq-facets">@foreach ($bAssets as $g)<div><h3>{{ trim(preg_replace('/^[^\p{L}]+/u', '', $g['label'])) }}</h3><ul>@foreach ($g['items'] as $id => $name)<li><a href="{{ route('m.show', [$g['module'], $id]) }}">{{ $name }}</a></li>@endforeach</ul></div>@endforeach</section>
@endif
