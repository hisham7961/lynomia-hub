{{-- خادمٌ كتبه شخص: من طلبه ولماذا، وما يجوز فيه. المتغيّرات: $h --}}
@php use App\Support\Connect\Shown\Clock; @endphp
<div class="sq"><div class="tc-spec">
    <div><b><bdi dir="ltr">{{ $h['host'] }}</bdi></b><span class="bdg {{ $h['state'] === 'approved' ? 'ok' : 'wn' }}">{{ $h['said'] }}</span></div>
    <dl><div><dt>لماذا</dt><dd>{{ $h['why'] }}</dd></div><div><dt>طلبه</dt><dd>{{ $h['by'] ?? 'غير معروف' }}<small>{{ Clock::at($h['asked_at']) }}</small></dd></div>
        <div>@if (isset($h['company']))<dt>الشركة</dt><dd>{{ $h['company'] }}</dd>@endif</div></dl></div>
    @if ($h['may_refuse'] || $h['may_take_back'])
    <div class="wq-do">
        @if ($h['may_approve'])<form method="POST" action="{{ route('connect.host', $h['id']) }}" data-confirm="يُرسل إليه مفتاح القراءة">@csrf<button class="btn p sm" name="do" value="approve">اعتمد الخادم</button></form>
        @elseif ($h['may_refuse'])<span class="wq-nil">يعتمده شخص غير من طلبه.</span>@endif
        @if ($h['may_refuse'])<form method="POST" action="{{ route('connect.host', $h['id']) }}">@csrf<button class="btn ghost sm" name="do" value="refuse">ارفضه</button></form>@endif
        @if ($h['may_take_back'])<form method="POST" action="{{ route('connect.host', $h['id']) }}" data-confirm="لا يُرسل إليه شيء بعدها">@csrf<button class="btn ghost sm" name="do" value="take_back">اسحب السماح</button></form>@endif
    </div>@endif
</div>
