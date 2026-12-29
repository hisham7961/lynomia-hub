{{-- خريطةُ الطلبات: كلُّ طلبٍ خطٌّ يقف حيث يقف الطلب. $apMap من ModuleController::approvalLines --}}
@if (count($apMap['items']) > 1)
<ux-piece class="lead uxmap">
    <h3 class="uxh">خريطة الطلبات <small>اضغط خطاً لتفتح الطلب</small></h3>
    <ux-lines style="height:{{ 70 + 46 * count($apMap['items']) }}px" data-pick-url="{{ route('m.show', ['approvals', '~']) }}" data="{{ json_encode($apMap, JSON_UNESCAPED_UNICODE) }}"></ux-lines>
</ux-piece>
@endif
