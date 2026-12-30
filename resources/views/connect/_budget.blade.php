{{-- ما يكلّفه السؤال وما سُمح به: يقترحه شخصٌ ويعتمده غيرُه. المتغيّرات: $b، $a، $may --}}
@php use App\Support\Connect\Shown\Clock; use App\Support\Platform\Counted; $post = route('connect.account.budget', $a->id); @endphp
<section class="tc-form" id="budget" aria-labelledby="h-budget"><h3 id="h-budget">كلفة الأسئلة @if ($b['says'])<small>{{ $b['says'] }}</small>@endif</h3>
    <div class="tc-spec"><div><h3>المسموح في الشهر</h3><b>@if ($b['in_force'])<bdi dir="ltr">{{ $b['in_force']['amount'] }} {{ $b['in_force']['currency'] }}</bdi>@else لا شيء بعد @endif</b></div>
        <dl><div><dt>أسئلة هذا الشهر</dt><dd>{{ Counted::of($b['questions'], 'question') }}</dd></div><div><dt>كلفتها محسوبة هنا</dt><dd><bdi dir="ltr">{{ $b['spent'] }} {{ $b['currency'] }}</bdi></dd></div><div><dt>الباقي</dt><dd>@if ($b['left'] !== null)<bdi dir="ltr">{{ $b['left'] }} {{ $b['currency'] }}</bdi>@else لا مبلغ معتمد @endif</dd></div></dl></div>
    <p class="tc-none">الكلفة من سعر السؤال كما يذكره الموصل، لا من فاتورة المزود.</p>
    @foreach (array_filter($b['all'], static fn ($one) => $one['state'] === 'proposed') as $one)
    <div class="sq"><p><b><bdi dir="ltr">{{ $one['amount'] }} {{ $one['currency'] }}</bdi></b> اقترحه {{ $one['by'] ?? 'غير معروف' }}، {{ Clock::at($one['at']) }}. {{ $one['why'] }}</p>
        @if (isset($may['set_budget']))<div class="wq-do">
            @if ($one['is_yours'])<span class="wq-nil">يعتمده شخص غيرك.</span>
            @else<form method="POST" action="{{ $post }}" data-confirm="يُسأل المزود بكلفة حتى هذا المبلغ كل شهر">@csrf<input type="hidden" name="budget" value="{{ $one['id'] }}"><button class="btn p sm" name="do" value="approve">اعتمد المبلغ</button></form>@endif
            <form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="budget" value="{{ $one['id'] }}"><button class="btn ghost sm" name="do" value="refuse">ارفضه</button></form></div>@endif</div>
    @endforeach
    @if (isset($may['set_budget']))
    <details class="wq-more"><summary>{{ $b['in_force'] ? 'غيّر المبلغ' : 'حدّد مبلغاً' }}</summary>
        <form method="POST" action="{{ $post }}">@csrf
            <label>في الشهر@if ($b['currency']) ({{ $b['currency'] }})@endif <input class="inp" name="amount" inputmode="decimal" dir="ltr" value="{{ old('amount') }}" required maxlength="20"></label>
            <label>لماذا <input class="inp" name="why" value="{{ old('why') }}" required maxlength="300"></label>
            <button class="btn p" name="do" value="propose">اقترح المبلغ</button></form>
        @if ($b['in_force'])<form method="POST" action="{{ $post }}" data-confirm="لا يُسأل سؤال له كلفة بعدها">@csrf<button class="btn ghost sm" name="do" value="end">أنهِ المبلغ الحالي</button></form>@endif
    </details>@endif
</section>
