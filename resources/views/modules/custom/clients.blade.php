@use('App\Support\Platform\Modules\FieldMask')
{{-- **عميل ٣٦٠°**: صحتُه بأسبابها، وأرقامُ علاقته كلِّها (ارتباطات، مشاريع،
     عقود، تذاكر، فواتير، أصولٌ نديرها له)، ودخولُ مساحته بضغطة. --}}
@include('partials._company_ambiguous')

@php
    // كلُّ رقمٍ لمن يملك وحدتَه وفي نطاقه؛ والعددُ المبنيُّ على حالةٍ محجوبةٍ أو رابطٍ محجوبٍ لا يُطبع
    $cU = auth()->user();
    $cCount = function (string $m, string|array $by, \Closure $only) use ($cU, $row): int|string|null {
        if (! hub_can($cU, $m, 'v')) return null;
        if (FieldMask::hidden($m, ['clientId', ...(array) $by])) return FieldMask::TEXT;
        $q = hub_scope(\Illuminate\Support\Facades\DB::table(hub_mod($m)['table'])->whereNull('deleted_at'), $m)->where('client_id', $row->id);

        return $only($q)->count();
    };
    $c360 = [
        'engagements' => $cCount('engagements', 'status', fn ($q) => $q->whereNotIn('status', ['منتهٍ', 'ملغى'])),
        'projects' => $cCount('projects', 'status', fn ($q) => $q->whereNotIn('status', ['مكتمل', 'ملغى'])),
        'contracts' => $cCount('contracts', 'status', fn ($q) => $q->where('status', 'ساري')),
        'tickets' => $cCount('tickets', 'status', fn ($q) => $q->whereNotIn('status', ['تم الحل', 'مغلقة'])),
        'unpaid' => $cCount('fin', ['kind', 'state'], fn ($q) => $q->whereIn('kind', config('hub.fin.income', []))->whereNotIn('state', ['مدفوعة', 'ملغاة', 'مسودة'])),
        'assets' => $cCount('assets', [], fn ($q) => $q),
    ];
    $cHealth = \App\Support\Finance\Engagements::health($row);
@endphp
<section class="wq-c360 {{ $cHealth['hidden'] ? '' : ($cHealth['tone'] === 'أخضر' ? 'ok' : ($cHealth['tone'] === 'أصفر' ? 'wn' : 'bad')) }}">
    <div class="wq-pulse"><small>العميل ٣٦٠° — صحة العلاقة</small><b>{{ $cHealth['hidden'] ? FieldMask::TEXT : $cHealth['tone'] }}</b>
        @if ($cHealth['why'])<ul>@foreach ($cHealth['why'] as $w)<li>{{ $w }}</li>@endforeach</ul>@endif
        <form method="POST" action="{{ route('client.switch') }}">@csrf<input type="hidden" name="client" value="{{ $row->id }}"><button class="btn sm" title="كل القوائم تتصفى على هذا العميل حتى تعود">دخول مساحة العمل</button></form></div>
    <ul class="wq-orbit">
        @foreach (['engagements' => 'ارتباطاً نشطاً', 'projects' => 'مشروعاً جارياً', 'contracts' => 'عقداً سارياً', 'tickets' => 'تذكرة مفتوحة', 'unpaid' => 'فاتورة غير مسددة', 'assets' => 'أصلاً نديره له'] as $k => $t)
            @continue($c360[$k] === null)
            <li class="{{ is_string($c360[$k]) ? 'nil' : ($c360[$k] ? (in_array($k, ['tickets', 'unpaid'], true) ? 'soon' : 'on') : 'nil') }}"><b>{{ $c360[$k] }}</b><span>{{ $t }}</span></li>
        @endforeach
    </ul>
    @if (hub_can(auth()->user(), 'engagements', 'a'))<a class="btn ghost sm" href="{{ route('m.create', 'engagements') }}">＋ ارتباط جديد لهذا العميل</a>@endif
</section>

{{-- **أعضاءُ مساحة العميل** (Work OS · الطور B · WP-B.3 · §13/§98): لوحةٌ داخليّةٌ
     لمديرِ الحساب — تُعدّد الأعضاءَ بأدوارهم وحالاتهم، وتدعو زميلاً للتفعيل، وتمنح
     دوراً، وتسحب وصولاً. الحرسُ في المتحكّم (`hub_can('clients','e')` + تصعيدٌ
     لمنح Owner/سحب الوصول)؛ هنا نُخفي أزرارَ الكتابة عمّن لا يملكها فحسب. --}}
@php
    $cmRoles = ['owner' => 'مالك (العميل)', 'lead' => 'قائد', 'technical' => 'تقنيّ', 'finance' => 'ماليّة', 'viewer' => 'مشاهد'];
    $cmStatus = ['active' => ['فعّال', 'ok'], 'invited' => ['مدعوّ', 'wn'], 'suspended' => ['معلّق', 'bad']];
    $cmCanManage = \App\Support\Access\CompanyAuthority::byRole(auth()->user(), 'clients', 'e');     // حساباتُ دخولٍ لا بياناتُ عميل: بالدور وحدَه
    // العضويّاتُ + حسابُ كلٍّ (لعرض حالة التفعيل الحقيقية) — ترتيبٌ حتميّ (status ثم id)
    $cmMembers = \App\Models\ClientMembership::where('client_id', $row->id)
        ->with('user:id,name,email,password_changed_at,account_type')
        ->orderBy('status')->orderBy('id')->get();
@endphp
<section class="wq-mem"><h3>أعضاءُ مساحة العميل <small>{{ $cmMembers->count() }} عضواً</small></h3>
    @if ($cmMembers->isEmpty())<p class="wq-nil">لا أعضاءَ بعد — ادعُ أوّلَ زميلٍ لمساحة هذا العميل.</p>@else
    <ul class="wq-pass">@foreach ($cmMembers as $mb)
        @php [$stLabel, $stTone] = $cmStatus[$mb->status] ?? [$mb->status, 'wn']; @endphp
        <li class="{{ $stTone }}"><b>{{ $mb->user?->name ?? '—' }}</b>@if (FieldMask::hidden('users', 'email'))<small>البريد محجوب عن دورك</small>@else<bdi class="mono">{{ $mb->user?->email }}</bdi>@endif

            <span>{{ $stLabel }}، @if ($mb->user && $mb->user->password_changed_at === null)<i title="أُرسلت دعوةُ تفعيلٍ ولم يضع كلمتَه بعد">لم يُفعّل بعد</i>@else مُفعَّل@endif</span>
            <div class="wq-do">
                            @if ($cmCanManage)
                                <form method="POST" action="{{ route('clients.members.role', [$row->id, $mb->id]) }}" class="inline">
                                    @csrf
                                    <select name="role" class="inp xs" data-submit-on-change aria-label="دورُ العضو">
                                        @foreach ($cmRoles as $rk => $rl)
                                            <option value="{{ $rk }}" @selected($mb->role === $rk)>{{ $rl }}</option>
                                        @endforeach
                                    </select>
                                    <noscript><button class="btn xs">حفظ</button></noscript>
                                </form>
                            @else
                                <span>{{ $cmRoles[$mb->role] ?? $mb->role }}</span>
                            @endif
                            @if ($cmCanManage && $mb->status !== 'suspended')
                                    <form method="POST" action="{{ route('clients.members.revoke', [$row->id, $mb->id]) }}" class="inline"
                                          data-confirm-native="سحبُ وصولِ هذا العضو؟ يسقط عن مساحة العميل فوراً.">
                                        @csrf
                                        <button class="btn ghost dn xs" title="يتطلّب تأكيدَ الهوية">سحبُ الوصول</button>
                                    </form>
                            @endif
            </div></li>
    @endforeach</ul>@endif
    @if ($cmCanManage)
        <details class="wq-more"><summary>＋ دعوةُ زميل</summary>
        <form method="POST" action="{{ route('clients.members.invite', $row->id) }}" class="wq-invite">
            @csrf
            <label class="fld"><span class="sub">بريدُ الزميل</span>
                <input type="email" name="email" required class="inp" placeholder="name@company.com"></label>
            <label class="fld"><span class="sub">الاسم (اختياري)</span>
                <input type="text" name="name" maxlength="120" class="inp" placeholder="اسمُ الزميل"></label>
            <label class="fld"><span class="sub">الدور</span>
                <select name="role" class="inp">
                    @foreach ($cmRoles as $rk => $rl)<option value="{{ $rk }}" @selected($rk === 'viewer')>{{ $rl }}</option>@endforeach
                </select></label>
            <button class="btn p">＋ دعوةُ زميل</button>
        </form>
        <p class="wq-nil">الدعوةُ تُنشئ الحسابَ ويضع هو كلمتَه بنفسه. ومنحُ «مالك (العميل)» أو سحبُ الوصول يتطلّب تأكيدَ الهوية.</p></details>
    @endif
</section>

{{-- تشريح الخسارة على صفحة العميل الخاسر — يتوقع $row --}}
@if ((string) $row->stage === 'خسارة')
    @php
        $lsComp = $row->competitor_id
            ? FieldMask::rows('competitors', \App\Models\Competitor::whereNull('deleted_at')->find($row->competitor_id)) : null;
    @endphp
<section class="wq-red"><h3>تشريح الخسارة</h3>
        <dl class="wq-facts"><div><dt>السبب</dt><dd>@if ($row->lost_reason){{ $row->lost_reason }}@elseif (FieldMask::hidden('clients', 'lostReason')){{ FieldMask::TEXT }}@else غير مسجَّل — سجّله ليُحتسب في تقرير «لماذا نخسر»@endif</dd></div>
            @if ($lsComp)<div><dt>خسرناه لصالح</dt><dd><a href="{{ route('m.show', ['competitors', $lsComp->id]) }}">{{ $lsComp->name }}</a>@if ($lsComp->threat) <span class="bdg {{ hub_tone($lsComp->threat) }}">{{ $lsComp->threat }}</span>@endif</dd></div>@endif
            @if ($row->value)<div><dt>القيمة الضائعة</dt><dd class="mono">{{ number_format((float) $row->value, 2) }} {{ setting('app.currency', 'د.ك') }}</dd></div>@endif</dl></section>
@endif
