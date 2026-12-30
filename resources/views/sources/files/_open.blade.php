{{-- مصدر جديد للملفات: حساب بنكي، أو شركة شحن، أو مورّد --}}
<form method="POST" action="{{ route('sources.files.sources.open') }}" class="sl-task">@csrf<input type="hidden" name="company" value="{{ $company }}">
    <label>الاسم <input class="inp" id="f-name" name="name" value="{{ old('name') }}" maxlength="160" required aria-describedby="sf-name-h"></label>
    <label for="f-kind">النوع <select class="inp" id="f-kind" name="kind" required><option value="">اختر النوع</option>@foreach ($sourceKinds as $k => $n)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ $n }}</option>@endforeach</select></label>
    <label>العملة <input class="inp" id="f-currency" name="currency" value="{{ old('currency') }}" maxlength="3" dir="ltr" autocomplete="off" autocapitalize="characters" placeholder="KWD" aria-describedby="sf-name-h"></label>
    <label>المنطقة الزمنية <input class="inp" id="f-zone" name="zone" value="{{ old('zone', config('app.timezone')) }}" maxlength="64" list="sf-zones" dir="ltr" autocomplete="off" required></label>
    <datalist id="sf-zones">@foreach (timezone_identifiers_list() as $z)<option value="{{ $z }}">@endforeach</datalist>
    <button class="btn">أضف المصدر</button>
    <p class="wide sub" id="sf-name-h">سمِّه كما تعرفه، مثل اسم البنك والغرض من الحساب، ولا تكتب رقم الحساب كاملاً. واترك العملة فارغة إن كانت الملفات تذكرها.</p>
    @include('sources.files._errors', ['of' => ['name', 'kind', 'currency', 'zone']])
</form>
